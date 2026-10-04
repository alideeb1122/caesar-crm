<?php

namespace App\Identity;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Session\CookieSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

final class OwnerSessions
{
    public function __construct(private readonly FirstOwnerCredentials $credentials) {}

    public function owners(): Builder
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('Owner login requires MariaDB without a surrounding transaction.');
        }

        return $this->credentials->activeOwner($database)->select('users.*')
            ->selectSub(fn (Builder $query) => $query->from('owner_bootstrap')->select('completed_at')->where('id', 1), 'bootstrap_completed_at');
    }

    public function credential(int $ownerId): Builder
    {
        return DB::connection('mariadb')->table('user_totp_credentials')->where('user_id', $ownerId);
    }

    public function assertServerSide(Session $session): void
    {
        if (config('session.driver') === 'cookie' || $session->getHandler() instanceof CookieSessionHandler) {
            throw new RuntimeException('Owner login requires server-side session storage.');
        }
    }

    public function assertReady(?object $credential): void
    {
        if ($credential === null || $credential->confirmed_at === null || $credential->disabled_at !== null
            || $credential->recovery_codes_acknowledged_at === null || (int) $credential->recovery_set_version < 1) {
            throw ValidationException::withMessages(['login' => __('login.reauthenticate')]);
        }
    }

    public function fingerprint(object $owner, object $credential): string
    {
        return json_encode([
            $owner->id, $owner->account_code, $owner->status, $owner->password_hash, $owner->must_change_password,
            $owner->password_changed_at, $owner->current_role_id, $owner->current_department_id,
            $owner->recovery_email, $owner->recovery_email_verified_at, $owner->bootstrap_completed_at,
            $credential->id, $credential->secret_ciphertext, $credential->confirmed_at, $credential->disabled_at,
            $credential->recovery_set_version, $credential->recovery_codes_acknowledged_at,
        ], JSON_THROW_ON_ERROR);
    }

    /** User then TOTP locks are held by the caller; null means explicit device choice, not login. */
    public function issue(object $owner, object $credential, #[SensitiveParameter] LoginDevice $device): ?array
    {
        $this->assertTransaction();
        // A current locking read is required even if eligibility subqueries already opened a read snapshot.
        if ($this->activeRows((int) $owner->id)->lockForUpdate()->get(['id'])->count() >= 2) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $absolute = CarbonImmutable::parse($now, 'UTC')->addSeconds(43200)->format('Y-m-d H:i:s.u');
        $id = DB::connection('mariadb')->table('user_sessions')->insertGetId([
            'user_id' => $owner->id, 'session_hash' => $this->digest('caesar:user-session:v1', $token),
            'device_key_hash' => $this->digest('caesar:user-device:v1', $device->deviceKey),
            'device_name' => $device->deviceName, 'user_agent_summary' => $device->userAgentSummary, 'ip_address' => $device->ipAddress,
            'created_at' => $now, 'last_activity_at' => $now, 'absolute_expires_at' => $absolute,
            'idle_expires_at' => CarbonImmutable::parse($now, 'UTC')->addSeconds(3600)->format('Y-m-d H:i:s.u'),
        ]);
        $this->audit($owner, 'user.logged_in', (int) $id);

        return ['user_session_id' => (int) $id, 'user_id' => (int) $owner->id, 'token' => $token,
            'absolute_expires_at' => $absolute, 'fingerprint' => $this->fingerprint($owner, $credential)];
    }

    public function bind(Session $session, #[SensitiveParameter] array $issued): void
    {
        $this->assertServerSide($session);
        $session->invalidate();
        $session->regenerateToken();
        $session->put('owner_session', [
            'user_session_id' => $issued['user_session_id'], 'token' => $issued['token'],
            'absolute_expires_at' => $issued['absolute_expires_at'],
            'stamp' => $this->stamp($session, $issued),
        ]);
    }

    public function current(Session $session): object
    {
        $this->assertServerSide($session);
        $payload = $this->payload($session);
        $row = DB::connection('mariadb')->table('user_sessions')->where('id', $payload['user_session_id'])->first();
        $owner = $row === null ? null : $this->owners()->where('users.id', $row->user_id)->first();
        $credential = $owner === null ? null : $this->credential((int) $owner->id)->first();
        if ($owner === null || $credential === null) {
            $this->reject($session);
        }
        $this->assertCurrent($session, $owner, $credential);

        return $owner;
    }

    /** Use an eligible owners() row (query built before the transaction); caller holds user/TOTP locks for writes. */
    public function assertCurrent(Session $session, object $owner, object $credential): object
    {
        $this->assertServerSide($session);
        $payload = $this->payload($session);
        $query = $this->activeRows((int) $owner->id)->where('id', $payload['user_session_id']);
        if (DB::connection('mariadb')->transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null || $owner->status !== 'active' || (int) $owner->must_change_password !== 0
            || $credential->disabled_at !== null || $credential->confirmed_at === null
            || $credential->recovery_codes_acknowledged_at === null
            || $row->absolute_expires_at !== $payload['absolute_expires_at']
            || ! hash_equals($row->session_hash, $this->digest('caesar:user-session:v1', $payload['token']))) {
            $this->reject($session);
        }
        $issued = ['user_session_id' => (int) $row->id, 'user_id' => (int) $owner->id,
            'absolute_expires_at' => $row->absolute_expires_at, 'fingerprint' => $this->fingerprint($owner, $credential)];
        if (! hash_equals($payload['stamp'], $this->stamp($session, $issued))) {
            $this->reject($session);
        }

        return $row;
    }

    public function choices(int $ownerId): array
    {
        $this->assertTransaction();

        return $this->activeRows($ownerId)->orderBy('id')->lockForUpdate()
            ->get(['id', 'device_name', 'user_agent_summary', 'last_activity_at'])
            ->map(fn (object $row): array => (array) $row)->all();
    }

    public function revoke(object $owner, int $sessionId, string $reason = 'user_revoked'): void
    {
        $this->assertTransaction();
        $row = $this->activeRows((int) $owner->id)->where('id', $sessionId)->lockForUpdate()->first();
        if ($row === null) {
            throw ValidationException::withMessages(['login' => __('login.reauthenticate')]);
        }
        DB::connection('mariadb')->table('user_sessions')->where('id', $row->id)->update([
            'revoked_at' => DB::raw('UTC_TIMESTAMP(6)'), 'revoked_by_user_id' => $owner->id, 'revocation_reason' => $reason,
        ]);
        $this->audit($owner, $reason === 'logout' ? 'user.logged_out' : 'session.revoked', (int) $row->id);
    }

    public function listOwn(Session $session): array
    {
        return $this->withCurrent($session, function (object $owner, object $current): array {
            return $this->activeRows((int) $owner->id)->orderBy('id')->lockForUpdate()
                ->get(['id', 'device_name', 'user_agent_summary', 'ip_address', 'created_at', 'last_activity_at'])
                ->map(fn (object $row): array => (array) $row + ['current' => (int) $row->id === (int) $current->id])->all();
        });
    }

    public function status(Session $session): array
    {
        return $this->withCurrent($session, function (object $owner, object $current): array {
            $now = CarbonImmutable::parse(DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now, 'UTC');
            $idle = max(0, (int) $now->diffInSeconds(CarbonImmutable::parse($current->idle_expires_at, 'UTC'), false));
            $absolute = max(0, (int) $now->diffInSeconds(CarbonImmutable::parse($current->absolute_expires_at, 'UTC'), false));

            return ['idle_seconds' => $idle, 'absolute_seconds' => $absolute, 'warning' => $idle <= 300];
        });
    }

    public function touch(Session $session): void
    {
        $this->withCurrent($session, function (object $owner, object $current) use ($session): void {
            $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if ($current->idle_expires_at <= $now || $current->absolute_expires_at <= $now) {
                $this->reject($session);
            }
            $idle = CarbonImmutable::parse($now, 'UTC')->addSeconds(3600)->format('Y-m-d H:i:s.u');
            DB::connection('mariadb')->table('user_sessions')->where('id', $current->id)->update([
                'last_activity_at' => $now, 'idle_expires_at' => min($idle, $current->absolute_expires_at),
            ]);
        });
    }

    public function revokeOwn(Session $session, int $id): void
    {
        $this->withCurrent($session, function (object $owner, object $current) use ($id): void {
            if ((int) $current->id === $id) {
                throw ValidationException::withMessages(['session' => __('login.use_logout')]);
            }
            $this->revoke($owner, $id);
        });
    }

    public function revokeAll(Session $session): void
    {
        $this->withCurrent($session, function (object $owner): void {
            foreach ($this->activeRows((int) $owner->id)->orderBy('id')->lockForUpdate()->get(['id']) as $row) {
                $this->revoke($owner, (int) $row->id);
            }
        });
        $session->invalidate();
        $session->regenerateToken();
    }

    public function logout(Session $session): void
    {
        try {
            $this->withCurrent($session, fn (object $owner, object $current) => $this->revoke($owner, (int) $current->id, 'logout'));
        } catch (ValidationException) {
            // Already stale/expired logout still clears the browser; it does not rewrite database history.
        }
        $session->invalidate();
        $session->regenerateToken();
    }

    /** All writers serialize on user -> TOTP -> session and use current locking reads. */
    public function transactionAsCurrent(Session $session, callable $action): mixed
    {
        return $this->withCurrent($session, $action);
    }

    private function withCurrent(Session $session, callable $action): mixed
    {
        $this->assertServerSide($session);
        $payload = $this->payload($session);
        $userId = DB::connection('mariadb')->table('user_sessions')->where('id', $payload['user_session_id'])->value('user_id');
        $owners = $this->owners()->where('users.id', $userId);

        return DB::connection('mariadb')->transaction(function () use ($session, $owners, $action): mixed {
            $owner = (clone $owners)->lockForUpdate()->first();
            $credential = $owner === null ? null : $this->credential((int) $owner->id)->lockForUpdate()->first();
            if ($owner === null || $credential === null) {
                $this->reject($session);
            }
            $current = $this->assertCurrent($session, $owner, $credential);

            return $action($owner, $current);
        }, 3);
    }

    private function activeRows(int $ownerId): Builder
    {
        return DB::connection('mariadb')->table('user_sessions')->where('user_id', $ownerId)->whereNull('revoked_at')
            ->whereRaw('idle_expires_at > UTC_TIMESTAMP(6) AND absolute_expires_at > UTC_TIMESTAMP(6)');
    }

    private function audit(object $owner, string $event, int $sessionId): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $owner->id, 'actor_role_id' => $owner->current_role_id,
            'actor_department_id' => $owner->current_department_id, 'subject_type' => 'session', 'subject_id' => $sessionId,
            'after_json' => json_encode(['issued' => $event === 'user.logged_in', 'revoked' => $event !== 'user.logged_in'], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function payload(Session $session): array
    {
        $payload = $session->get('owner_session');
        if (! is_array($payload) || ! is_int($payload['user_session_id'] ?? null)
            || ! is_string($payload['token'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $payload['token']) !== 1
            || ! is_string($payload['absolute_expires_at'] ?? null) || ! is_string($payload['stamp'] ?? null)) {
            $this->reject($session);
        }

        return $payload;
    }

    private function stamp(Session $session, #[SensitiveParameter] array $issued): string
    {
        return $this->digest('caesar:owner-session-stamp:v1', json_encode([
            $session->getId(), $issued['user_session_id'], $issued['user_id'], $issued['absolute_expires_at'], $issued['fingerprint'],
        ], JSON_THROW_ON_ERROR));
    }

    private function digest(string $purpose, #[SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', $secret, hash_hmac('sha256', $purpose, app('encrypter')->getKey(), true));
    }

    private function assertTransaction(): void
    {
        if (DB::connection('mariadb')->transactionLevel() === 0) {
            throw new RuntimeException('Session mutation requires the caller\'s user/TOTP transaction.');
        }
    }

    private function reject(Session $session): never
    {
        $session->invalidate();
        $session->regenerateToken();
        throw OwnerReauthenticationRequired::withMessages(['login' => __('login.reauthenticate')]);
    }
}
