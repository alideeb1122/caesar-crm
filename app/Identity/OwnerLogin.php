<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Password-only Owner login (D-245). A full device cap yields a choice proof, never a session or eviction. */
final class OwnerLogin
{
    private const PROOF_KEY = 'owner_login';

    private const CHOICE_SECONDS = 300;

    public function __construct(private readonly FirstOwnerCredentials $credentials, private readonly OwnerSessions $sessions) {}

    /** @return 'authenticated'|'choice' */
    public function start(Session $session, string $accountCode, #[SensitiveParameter] string $password, #[SensitiveParameter] LoginDevice $device): string
    {
        $this->sessions->assertServerSide($session);
        $this->forget($session);
        $owners = $this->unlockedOwners();
        $before = (clone $owners)->where('account_code', $accountCode)->first();
        $ownerId = $this->credentials->verifyActive($accountCode, $password);
        $deadline = Date::now()->getTimestamp() + self::CHOICE_SECONDS;
        [$owner, $issued] = DB::connection('mariadb')->transaction(function () use ($session, $owners, $before, $ownerId, $device, $deadline): array {
            $owner = (clone $owners)->where('users.id', $ownerId)->lockForUpdate()->first();
            if ($before === null || $owner === null || (int) $before->id !== $ownerId
                || ! hash_equals($this->sessions->fingerprint($before), $this->sessions->fingerprint($owner))
                || $deadline <= Date::now()->getTimestamp()) {
                $this->reject($session);
            }

            return [$owner, $this->sessions->issue($owner, $device)];
        }, 3);
        if ($issued !== null) {
            $this->sessions->bind($session, $issued);

            return 'authenticated';
        }
        $session->regenerate(true);
        $session->put(self::PROOF_KEY, ['user_id' => (int) $owner->id, 'expires_at' => $deadline,
            'stamp' => $this->stamp($session, $owner, $deadline)]);

        return 'choice';
    }

    public function choices(Session $session): array
    {
        return $this->withChoiceProof($session, fn (object $owner): array => $this->sessions->choices((int) $owner->id));
    }

    public function revokeForChoice(Session $session, int $sessionId): void
    {
        $this->withChoiceProof($session, fn (object $owner) => $this->sessions->revoke($owner, $sessionId));
        $this->forget($session);
    }

    /** The proof is rechecked after the user lock is held, so a lock wait cannot outlive its deadline. */
    private function withChoiceProof(Session $session, callable $action): mixed
    {
        $this->sessions->assertServerSide($session);
        $proof = $session->get(self::PROOF_KEY);
        if (! is_array($proof) || ! is_int($proof['user_id'] ?? null) || ! is_int($proof['expires_at'] ?? null)
            || ! is_string($proof['stamp'] ?? null)) {
            $this->reject($session);
        }
        $owners = $this->unlockedOwners()->where('users.id', $proof['user_id']);

        return DB::connection('mariadb')->transaction(function () use ($session, $owners, $proof, $action): mixed {
            $owner = (clone $owners)->lockForUpdate()->first();
            if ($owner === null || $proof['expires_at'] <= Date::now()->getTimestamp()
                || ! hash_equals($proof['stamp'], $this->stamp($session, $owner, $proof['expires_at']))) {
                $this->reject($session);
            }

            return $action($owner);
        }, 3);
    }

    private function unlockedOwners(): Builder
    {
        return $this->sessions->owners()
            ->where(fn (Builder $query) => $query->whereNull('locked_until')->orWhereRaw('locked_until <= UTC_TIMESTAMP(6)'));
    }

    /** v2 (D-245): proofs from the retired TOTP stage cannot validate. */
    private function stamp(Session $session, object $owner, int $expiresAt): string
    {
        return hash_hmac('sha256', json_encode([
            $session->getId(), (int) $owner->id, $expiresAt, $this->sessions->fingerprint($owner),
        ], JSON_THROW_ON_ERROR), hash_hmac('sha256', 'caesar:owner-login:v2', app('encrypter')->getKey(), true));
    }

    private function forget(Session $session): void
    {
        $session->invalidate();
        $session->regenerateToken();
    }

    private function reject(Session $session): never
    {
        $this->forget($session);
        throw ValidationException::withMessages(['login' => __('login.reauthenticate')]);
    }
}
