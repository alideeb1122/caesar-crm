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

final class StaffSessions
{
    public function __construct(private readonly UserSessionRows $rows, private readonly StaffScope $scope) {}

    public function staff(): Builder
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('Staff login requires MariaDB without a surrounding transaction.');
        }

        return $this->scope->apply($database->table('users')->where('users.status', 'active')
            ->where('must_change_password', 0)->whereNotNull('password_hash')->whereNotNull('password_changed_at')
            ->whereNotNull('recovery_email')->whereNotNull('recovery_email_verified_at'));
    }

    public function fingerprint(object $user): string
    {
        return json_encode([
            $user->id, $user->account_code, $user->status, $user->password_hash, $user->must_change_password,
            $user->password_changed_at, $user->current_role_id, $user->current_department_id,
            $user->recovery_email, $user->recovery_email_verified_at,
        ], JSON_THROW_ON_ERROR);
    }

    public function assertServerSide(Session $session): void
    {
        if (config('session.driver') === 'cookie' || $session->getHandler() instanceof CookieSessionHandler) {
            throw new RuntimeException('Staff login requires server-side session storage.');
        }
    }

    public function bind(Session $session, #[SensitiveParameter] array $issued): void
    {
        $this->assertServerSide($session);
        $session->invalidate();
        $session->regenerateToken();
        $session->put('staff_session', [
            'user_session_id' => $issued['user_session_id'], 'token' => $issued['token'],
            'absolute_expires_at' => $issued['absolute_expires_at'], 'stamp' => $this->stamp($session, $issued),
        ]);
    }

    public function current(Session $session): object
    {
        return $this->transactionAsCurrent($session, fn (object $user): object => $user);
    }

    /** Serialize all staff session readers/writers on the current eligible user then session. */
    public function transactionAsCurrent(Session $session, callable $action): mixed
    {
        $this->assertServerSide($session);
        $payload = $this->payload($session);
        $id = DB::connection('mariadb')->table('user_sessions')->where('id', $payload['user_session_id'])->value('user_id');
        $eligible = $this->staff()->where('users.id', $id);

        return DB::connection('mariadb')->transaction(function () use ($eligible, $session, $payload, $action): mixed {
            $user = (clone $eligible)->lockForUpdate()->first();
            if ($user === null) {
                $this->reject($session);
            }
            $current = $this->rows->active((int) $user->id)->where('id', $payload['user_session_id'])->lockForUpdate()->first();
            // SQL's UTC_TIMESTAMP is fixed at statement start, before a possible lock wait.
            $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if ($current === null || $current->idle_expires_at <= $now || $current->absolute_expires_at <= $now
                || $current->absolute_expires_at !== $payload['absolute_expires_at']
                || ! hash_equals($current->session_hash, $this->rows->digest('caesar:user-session:v1', $payload['token']))
                || ! hash_equals($payload['stamp'], $this->stamp($session, [
                    'user_session_id' => (int) $current->id, 'user_id' => (int) $user->id,
                    'absolute_expires_at' => $current->absolute_expires_at, 'fingerprint' => $this->fingerprint($user),
                ]))) {
                $this->reject($session);
            }

            return $action($user, $current);
        }, 3);
    }

    public function listOwn(Session $session): array
    {
        return $this->transactionAsCurrent($session, fn (object $user, object $current): array => $this->rows->active((int) $user->id)
            ->orderBy('id')->lockForUpdate()->get(['id', 'device_name', 'user_agent_summary', 'ip_address', 'created_at', 'last_activity_at'])
            ->map(fn (object $row): array => (array) $row + ['current' => (int) $row->id === (int) $current->id])->all());
    }

    public function status(Session $session): array
    {
        return $this->transactionAsCurrent($session, function (object $user, object $current): array {
            $now = CarbonImmutable::parse(DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now, 'UTC');
            $idle = max(0, (int) $now->diffInSeconds(CarbonImmutable::parse($current->idle_expires_at, 'UTC'), false));
            $absolute = max(0, (int) $now->diffInSeconds(CarbonImmutable::parse($current->absolute_expires_at, 'UTC'), false));

            return ['idle_seconds' => $idle, 'absolute_seconds' => $absolute, 'warning' => $idle <= 300];
        });
    }

    public function touch(Session $session): void
    {
        $this->transactionAsCurrent($session, function (object $user, object $current): void {
            $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $idle = CarbonImmutable::parse($now, 'UTC')->addSeconds(3600)->format('Y-m-d H:i:s.u');
            DB::connection('mariadb')->table('user_sessions')->where('id', $current->id)->update([
                'last_activity_at' => $now, 'idle_expires_at' => min($idle, $current->absolute_expires_at),
            ]);
        });
    }

    public function revokeOwn(Session $session, int $id): void
    {
        $this->transactionAsCurrent($session, function (object $user, object $current) use ($id): void {
            if ((int) $current->id === $id) {
                throw ValidationException::withMessages(['session' => __('login.use_logout')]);
            }
            $this->rows->revoke($user, $id);
        });
    }

    public function revokeAll(Session $session): void
    {
        $this->transactionAsCurrent($session, function (object $user): void {
            foreach ($this->rows->active((int) $user->id)->orderBy('id')->lockForUpdate()->get(['id']) as $row) {
                $this->rows->revoke($user, (int) $row->id);
            }
        });
        $this->forget($session);
    }

    public function logout(Session $session): void
    {
        try {
            $this->transactionAsCurrent($session, fn (object $user, object $current) => $this->rows->revoke($user, (int) $current->id, 'logout'));
        } catch (ValidationException) {
            // Expired logout still clears the browser, without changing historical rows.
        }
        $this->forget($session);
    }

    private function payload(Session $session): array
    {
        $payload = $session->get('staff_session');
        if (! is_array($payload) || ! is_int($payload['user_session_id'] ?? null)
            || ! is_string($payload['token'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $payload['token']) !== 1
            || ! is_string($payload['absolute_expires_at'] ?? null) || ! is_string($payload['stamp'] ?? null)) {
            $this->reject($session);
        }

        return $payload;
    }

    private function stamp(Session $session, #[SensitiveParameter] array $issued): string
    {
        return $this->rows->digest('caesar:staff-session-stamp:v1', json_encode([
            $session->getId(), $issued['user_session_id'], $issued['user_id'], $issued['absolute_expires_at'], $issued['fingerprint'],
        ], JSON_THROW_ON_ERROR));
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
