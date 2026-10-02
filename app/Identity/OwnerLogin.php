<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class OwnerLogin
{
    public function __construct(
        private readonly FirstOwnerCredentials $credentials,
        private readonly TotpVerification $verification,
        private readonly OwnerSessions $sessions,
    ) {}

    public function start(Session $session, string $accountCode, #[SensitiveParameter] string $password, bool $remember = false): void
    {
        $this->sessions->assertServerSide($session);
        $this->forget($session);
        $before = $this->snapshot($accountCode);
        $ownerId = $this->credentials->verifyActive($accountCode, $password);
        $after = $this->snapshot($accountCode);
        if ($before === null || $after === null || $after['user_id'] !== $ownerId
            || ! hash_equals($before['fingerprint'], $after['fingerprint'])) {
            $this->reject($session);
        }
        $this->putProof($session, $after, 'totp', Date::now()->getTimestamp() + 300, $remember);
    }

    /** Password-stage proof never becomes a full session before a fresh accepted TOTP. */
    public function complete(Session $session, #[SensitiveParameter] string $code, #[SensitiveParameter] LoginDevice $device): string
    {
        return $this->finish($session, $code, $device, false);
    }

    public function recover(Session $session, #[SensitiveParameter] string $code, #[SensitiveParameter] LoginDevice $device): string
    {
        return $this->finish($session, $code, $device, true);
    }

    /** Read-only second-factor page validation; the returned intent is covered by the proof stamp. */
    public function challenge(Session $session): bool
    {
        $owners = $this->ownersForProof($session, 'totp');

        return DB::connection('mariadb')->transaction(function () use ($session, $owners): bool {
            $this->lockedIdentity($session, clone $owners, 'totp');

            return $this->proof($session, 'totp')['remember'];
        }, 3);
    }

    private function finish(Session $session, #[SensitiveParameter] string $code, #[SensitiveParameter] LoginDevice $device, bool $recovery): string
    {
        $owners = $this->ownersForProof($session, 'totp');
        $issued = DB::connection('mariadb')->transaction(function () use ($session, $owners, $code, $device, $recovery): ?array {
            [$owner, $credential] = $this->lockedIdentity($session, clone $owners, 'totp');
            if ($recovery) {
                $accepted = $this->consumeRecovery($credential, $code);
            } else {
                $clock = DB::connection('mariadb')->selectOne('SELECT UNIX_TIMESTAMP() AS seconds');
                $step = $this->verification->matchedStep($credential, $code, intdiv((int) $clock->seconds, 30));
                $accepted = $step !== false;
                if ($accepted) {
                    $this->verification->consume($credential, $step);
                }
            }
            if (! $accepted) {
                $this->verification->recordFailure($credential);

                return null;
            }
            $issued = $this->sessions->issue($owner, $credential, $device);

            return $issued ?? ['choice' => true, 'user_id' => (int) $owner->id,
                'fingerprint' => $this->sessions->fingerprint($owner, $credential), 'expires_at' => Date::now()->getTimestamp() + 300];
        }, 3);
        if ($issued === null) {
            throw ValidationException::withMessages(['totp' => __('totp.rejected')]);
        }
        if (isset($issued['choice'])) {
            $this->putProof($session, $issued, 'choice', $issued['expires_at']);

            return 'choice';
        }
        $this->sessions->bind($session, $issued);

        return 'authenticated';
    }

    public function choices(Session $session): array
    {
        $owners = $this->ownersForProof($session, 'choice');

        return DB::connection('mariadb')->transaction(function () use ($session, $owners): array {
            [$owner] = $this->lockedIdentity($session, clone $owners, 'choice');

            return $this->sessions->choices((int) $owner->id);
        }, 3);
    }

    public function revokeForChoice(Session $session, int $sessionId): void
    {
        $owners = $this->ownersForProof($session, 'choice');
        DB::connection('mariadb')->transaction(function () use ($session, $owners, $sessionId): void {
            [$owner] = $this->lockedIdentity($session, clone $owners, 'choice');
            $this->sessions->revoke($owner, $sessionId);
        }, 3);
        $this->forget($session);
    }

    private function snapshot(string $accountCode): ?array
    {
        $owner = $this->sessions->owners()->where('account_code', $accountCode)->first();
        $credential = $owner === null ? null : $this->sessions->credential((int) $owner->id)->first();
        if ($owner === null || $credential === null) {
            return null;
        }
        $this->sessions->assertReady($credential);

        return ['user_id' => (int) $owner->id, 'fingerprint' => $this->sessions->fingerprint($owner, $credential)];
    }

    private function consumeRecovery(object $credential, #[SensitiveParameter] string $code): bool
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $code) !== 1) {
            return false;
        }
        $database = DB::connection('mariadb');
        $row = $database->table('recovery_codes')->where('user_id', $credential->user_id)
            ->where('set_version', $credential->recovery_set_version)->where('code_hash', hash('sha256', $code))
            ->whereNull('used_at')->whereNull('revoked_at')->lockForUpdate()->first();
        if ($row === null) {
            return false;
        }
        $database->table('recovery_codes')->where('id', $row->id)->update(['used_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $database->table('user_totp_credentials')->where('id', $credential->id)->update([
            'failed_attempts' => 0, 'locked_until' => null, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);

        return true;
    }

    private function ownersForProof(Session $session, string $stage): Builder
    {
        $this->sessions->assertServerSide($session);
        $proof = $this->proof($session, $stage);

        return $this->sessions->owners()->where('users.id', $proof['user_id']);
    }

    private function lockedIdentity(Session $session, Builder $owners, string $stage): array
    {
        $owner = $owners->lockForUpdate()->first();
        $credential = $owner === null ? null : $this->sessions->credential((int) $owner->id)->lockForUpdate()->first();
        if ($owner === null || $credential === null) {
            $this->reject($session);
        }
        $this->sessions->assertReady($credential);
        $proof = $this->proof($session, $stage);
        if (! hash_equals($proof['stamp'], $this->stamp($session, [
            'user_id' => (int) $owner->id, 'fingerprint' => $this->sessions->fingerprint($owner, $credential),
            'stage' => $stage, 'expires_at' => $proof['expires_at'],
            'remember' => $proof['remember'],
        ]))) {
            $this->reject($session);
        }
        $clock = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now');
        if (($owner->locked_until !== null && $owner->locked_until > $clock->now)
            || ($credential->locked_until !== null && $credential->locked_until > $clock->now)) {
            $this->reject($session);
        }

        return [$owner, $credential];
    }

    private function putProof(Session $session, #[SensitiveParameter] array $snapshot, string $stage, int $expiry, bool $remember = false): void
    {
        $this->forget($session);
        $proof = ['user_id' => $snapshot['user_id'], 'stage' => $stage, 'expires_at' => $expiry, 'remember' => $remember];
        $session->put('owner_login', $proof + ['stamp' => $this->stamp($session, $proof + ['fingerprint' => $snapshot['fingerprint']])]);
    }

    private function proof(Session $session, string $stage): array
    {
        $proof = $session->get('owner_login');
        if (! is_array($proof) || ! is_int($proof['user_id'] ?? null) || ! is_int($proof['expires_at'] ?? null)
            || ! is_bool($proof['remember'] ?? null)
            || ! is_string($proof['stamp'] ?? null) || ($proof['stage'] ?? null) !== $stage
            || $proof['expires_at'] <= Date::now()->getTimestamp()) {
            $this->reject($session);
        }

        return $proof;
    }

    private function stamp(Session $session, #[SensitiveParameter] array $proof): string
    {
        return hash_hmac('sha256', json_encode([
            $session->getId(), $proof['user_id'], $proof['stage'], $proof['expires_at'], $proof['remember'], $proof['fingerprint'],
        ], JSON_THROW_ON_ERROR), hash_hmac('sha256', 'caesar:owner-login:v1', app('encrypter')->getKey(), true));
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
