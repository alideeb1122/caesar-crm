<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Session\CookieSessionHandler;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

/** Restricted setup only: never issues a user_sessions row or operational permissions. */
final class StaffFirstLogin
{
    private const SESSION_KEY = 'staff_first_login';

    private const LIFETIME_SECONDS = 900;

    public function __construct(private readonly PasswordCredentials $credentials, private readonly FirstPasswordChange $passwords) {}

    public function start(Session $session, string $accountCode, #[SensitiveParameter] string $password): void
    {
        $this->assertServerSide($session);
        $this->forget($session);
        $this->issue($session, $accountCode, $password, Date::now()->getTimestamp() + self::LIFETIME_SECONDS);
    }

    public function current(Session $session): object
    {
        $this->assertServerSide($session);
        $payload = $session->get(self::SESSION_KEY);
        if (! is_array($payload) || ! is_int($payload['user_id'] ?? null)
            || ! is_int($payload['expires_at'] ?? null) || ! is_string($payload['stamp'] ?? null)
            || $payload['expires_at'] <= Date::now()->getTimestamp()) {
            $this->reject($session);
        }
        $user = $this->pendingStaff()->where('users.id', $payload['user_id'])->first();
        if ($user === null) {
            $this->reject($session);
        }
        $this->assertProof($session, $user);

        return $user;
    }

    public function changePassword(Session $session, #[SensitiveParameter] string $temporaryPassword, #[SensitiveParameter] string $newPassword): void
    {
        $user = $this->current($session);
        $expiresAt = $session->get(self::SESSION_KEY)['expires_at'];
        if ($this->credentials->verify($this->pendingStaff(), $user->account_code, $temporaryPassword) !== (int) $user->id) {
            $this->reject($session);
        }
        $eligible = $this->pendingStaff()->where('users.id', $user->id)->where('must_change_password', 1);
        // Pin security fields in the CAS too, not only in the preceding proof check.
        foreach (['account_code', 'current_role_id', 'current_department_id', 'recovery_email', 'recovery_email_verified_at', 'temporary_password_expires_at', 'password_changed_at'] as $field) {
            $eligible->where($field, $user->{$field});
        }
        $this->passwords->replace($eligible,
            $temporaryPassword, $newPassword, fn () => $this->current($session));
        // Reverify after CAS, keep the original deadline, and never persist either password.
        $this->forget($session);
        $this->issue($session, $user->account_code, $newPassword, $expiresAt);
    }

    public function forget(Session $session): void
    {
        $session->invalidate();
        $session->regenerateToken();
    }

    /** Write guard; callers supply the eligible row held under their user lock. */
    public function assertProof(Session $session, object $user): void
    {
        $this->assertServerSide($session);
        $payload = $session->get(self::SESSION_KEY);
        if (! is_array($payload) || ! is_int($payload['user_id'] ?? null)
            || ! is_int($payload['expires_at'] ?? null) || ! is_string($payload['stamp'] ?? null)
            || $payload['expires_at'] <= Date::now()->getTimestamp()
            || $payload['user_id'] !== (int) $user->id
            || ! hash_equals($payload['stamp'], $this->stamp($session, $user, $payload['expires_at']))) {
            $this->reject($session);
        }
    }

    public function refreshAfterEmailVerification(Session $session, object $before): void
    {
        $this->assertProof($session, $before);
        $expiresAt = $session->get(self::SESSION_KEY)['expires_at'];
        $after = $this->pendingStaff()->where('users.id', $before->id)->first();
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

    private function issue(Session $session, string $accountCode, #[SensitiveParameter] string $password, int $expiresAt): void
    {
        $before = $this->pendingStaff()->where('account_code', $accountCode)->first();
        $id = $this->credentials->verify($this->pendingStaff(), $accountCode, $password);
        $after = $this->pendingStaff()->where('users.id', $id)->first();
        if ($before === null || $after === null || (int) $before->id !== $id
            || $this->fingerprint($before) !== $this->fingerprint($after) || $expiresAt <= Date::now()->getTimestamp()) {
            $this->reject($session);
        }
        $session->regenerate(true);
        $session->put(self::SESSION_KEY, ['user_id' => $id, 'expires_at' => $expiresAt, 'stamp' => $this->stamp($session, $after, $expiresAt)]);
    }

    public function pendingStaff(): Builder
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0) {
            throw new RuntimeException('Staff setup requires MariaDB without a surrounding transaction.');
        }

        return $database->table('users')->where('status', 'pending_first_login')->whereNotNull('password_hash')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $temporary) => $temporary->where('must_change_password', 1)
                    ->whereRaw('temporary_password_expires_at > UTC_TIMESTAMP(6)'))
                ->orWhere(fn (Builder $permanent) => $permanent->where('must_change_password', 0)->whereNotNull('password_changed_at')))
            ->where(fn (Builder $query) => $query->whereNull('locked_until')->orWhereRaw('locked_until <= UTC_TIMESTAMP(6)'))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('roles')
                ->join('departments', 'departments.id', '=', 'users.current_department_id')
                ->whereColumn('roles.id', 'users.current_role_id')->where('roles.is_system', 1)
                ->where(fn (Builder $role) => $role
                    ->where(fn (Builder $employee) => $employee->where('roles.key', 'employee')->where('departments.status', 'active'))
                    ->orWhere(fn (Builder $head) => $head->where('roles.key', 'department_head')->where('departments.code', '!=', 'HR'))
                    ->orWhere(fn (Builder $hr) => $hr->where('roles.key', 'hr')->where('departments.code', 'HR'))));
    }

    private function fingerprint(object $user): string
    {
        return json_encode([
            $user->id, $user->account_code, $user->status, $user->password_hash, $user->must_change_password,
            $user->temporary_password_expires_at, $user->password_changed_at, $user->current_role_id,
            $user->current_department_id, $user->recovery_email, $user->recovery_email_verified_at,
        ], JSON_THROW_ON_ERROR);
    }

    private function stamp(Session $session, object $user, int $expiresAt): string
    {
        $purposeKey = hash_hmac('sha256', 'caesar:staff-first-login:v1', app('encrypter')->getKey(), true);

        return hash_hmac('sha256', json_encode([$session->getId(), (int) $user->id, $expiresAt, $this->fingerprint($user)], JSON_THROW_ON_ERROR), $purposeKey);
    }

    private function assertServerSide(Session $session): void
    {
        if (config('session.driver') === 'cookie' || $session->getHandler() instanceof CookieSessionHandler) {
            throw new RuntimeException('Staff setup requires server-side session storage.');
        }
    }

    private function reject(Session $session): never
    {
        $this->forget($session);
        throw ValidationException::withMessages(['staff_first_login' => __('staff_first_login.reauthenticate')]);
    }
}
