<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Session\CookieSessionHandler;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

final class FirstOwnerOnboarding
{
    private const SESSION_KEY = 'first_owner_onboarding';

    private const LIFETIME_SECONDS = 900;

    public function __construct(private readonly FirstOwnerCredentials $credentials, private readonly FirstOwnerPassword $passwords) {}

    public function start(Session $session, string $accountCode, #[SensitiveParameter] string $password): void
    {
        $this->assertServerSide($session);
        $this->forget($session);
        $this->issue($session, $accountCode, $password, Date::now()->getTimestamp() + self::LIFETIME_SECONDS);
    }

    /** A restricted identity is never a full login or an authorization for departments. */
    public function ownerId(Session $session): int
    {
        $this->assertServerSide($session);
        $payload = $session->get(self::SESSION_KEY);
        if (! is_array($payload) || ! is_int($payload['user_id'] ?? null)
            || ! is_int($payload['expires_at'] ?? null) || ! is_string($payload['stamp'] ?? null)
            || $payload['expires_at'] <= Date::now()->getTimestamp()) {
            $this->reject($session);
        }
        $owner = $this->pendingOwner()->where('users.id', $payload['user_id'])->first();
        if ($owner === null) {
            $this->reject($session);
        }
        $this->assertProof($session, $owner);

        return $payload['user_id'];
    }

    /** Internal write guard: the caller must supply the current eligible row under its user lock. */
    public function assertProof(Session $session, object $owner): void
    {
        $this->assertServerSide($session);
        $payload = $session->get(self::SESSION_KEY);
        if (! is_array($payload) || ! is_int($payload['user_id'] ?? null)
            || ! is_int($payload['expires_at'] ?? null) || ! is_string($payload['stamp'] ?? null)
            || $payload['expires_at'] <= Date::now()->getTimestamp()
            || $payload['user_id'] !== (int) $owner->id
            || ! hash_equals($payload['stamp'], $this->stamp($session, $owner, $payload['expires_at']))) {
            $this->reject($session);
        }
    }

    public function refreshAfterEmailVerification(Session $session, object $before): void
    {
        $this->assertProof($session, $before);
        $expiresAt = $session->get(self::SESSION_KEY)['expires_at'];
        $after = $this->pendingOwner()->where('users.id', $before->id)->first();
        if ($after === null || $before->recovery_email_verified_at !== null
            || $after->recovery_email_verified_at === null || $expiresAt <= Date::now()->getTimestamp()) {
            $this->reject($session);
        }
        $expected = clone $before;
        $expected->recovery_email_verified_at = $after->recovery_email_verified_at;
        if ($this->fingerprint($expected) !== $this->fingerprint($after)) {
            $this->reject($session);
        }
        $session->regenerate(true);
        $session->put(self::SESSION_KEY, ['user_id' => (int) $after->id, 'expires_at' => $expiresAt, 'stamp' => $this->stamp($session, $after, $expiresAt)]);
    }

    /** Return the original deadline only after validating the locked owner's current proof. */
    public function expiresAt(Session $session, object $owner): int
    {
        $this->assertProof($session, $owner);

        return $session->get(self::SESSION_KEY)['expires_at'];
    }

    public function changePassword(Session $session, #[SensitiveParameter] string $temporaryPassword, #[SensitiveParameter] string $newPassword): void
    {
        $ownerId = $this->ownerId($session);
        $expiresAt = $session->get(self::SESSION_KEY)['expires_at'];
        $accountCode = $this->pendingOwner()->where('users.id', $ownerId)->first()?->account_code;
        if ($accountCode === null || $this->credentials->verify($accountCode, $temporaryPassword) !== $ownerId) {
            $this->reject($session);
        }
        $this->passwords->replace($accountCode, $temporaryPassword, $newPassword, fn () => $this->ownerId($session));
        // Reverify the new credential rather than binding an old proof to a racing password change.
        $this->forget($session);
        $this->issue($session, $accountCode, $newPassword, $expiresAt);
    }

    public function forget(Session $session): void
    {
        $session->invalidate();
        $session->regenerateToken();
    }

    private function issue(Session $session, string $accountCode, #[SensitiveParameter] string $password, int $expiresAt): void
    {
        $before = $this->pendingOwner()->where('account_code', $accountCode)->first();
        $ownerId = $this->credentials->verify($accountCode, $password);
        $after = $this->pendingOwner()->where('users.id', $ownerId)->first();
        if ($before === null || $after === null || (int) $before->id !== $ownerId
            || $this->fingerprint($before) !== $this->fingerprint($after) || $expiresAt <= Date::now()->getTimestamp()) {
            $this->reject($session);
        }
        $session->regenerate(true);
        $session->put(self::SESSION_KEY, [
            'user_id' => $ownerId, 'expires_at' => $expiresAt, 'stamp' => $this->stamp($session, $after, $expiresAt),
        ]);
    }

    /** Eligibility query only; obtaining it grants neither identity nor department access. */
    public function pendingOwner(): Builder
    {
        $database = $this->database();

        return $this->credentials->eligibleOwner($database)->select('users.*')
            ->selectSub(fn (Builder $query) => $query->from('owner_bootstrap')->select('completed_at')->where('id', 1), 'bootstrap_completed_at')
            ->where(fn (Builder $query) => $query->whereNull('locked_until')->orWhereRaw('locked_until <= UTC_TIMESTAMP(6)'));
    }

    private function database(): ConnectionInterface
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('Owner onboarding requires MariaDB without a surrounding transaction.');
        }

        return $database;
    }

    private function fingerprint(object $owner): string
    {
        // Counters and updated_at are not credentials: verification itself legitimately changes them.
        return json_encode([
            $owner->id, $owner->account_code, $owner->status, $owner->password_hash, $owner->must_change_password,
            $owner->temporary_password_expires_at, $owner->password_changed_at, $owner->current_role_id,
            $owner->current_department_id, $owner->recovery_email, $owner->recovery_email_verified_at, $owner->bootstrap_completed_at,
        ], JSON_THROW_ON_ERROR);
    }

    private function stamp(Session $session, object $owner, int $expiresAt): string
    {
        $purposeKey = hash_hmac('sha256', 'caesar:first-owner-onboarding:v1', app('encrypter')->getKey(), true);

        return hash_hmac('sha256', json_encode([$session->getId(), (int) $owner->id, $expiresAt, $this->fingerprint($owner)], JSON_THROW_ON_ERROR), $purposeKey);
    }

    private function assertServerSide(Session $session): void
    {
        if (config('session.driver') === 'cookie' || $session->getHandler() instanceof CookieSessionHandler) {
            throw new RuntimeException('Owner onboarding requires server-side session storage.');
        }
    }

    private function reject(Session $session): never
    {
        $this->forget($session);
        throw ValidationException::withMessages(['onboarding' => __('onboarding.reauthenticate')]);
    }
}
