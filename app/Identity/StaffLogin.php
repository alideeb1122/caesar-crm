<?php

namespace App\Identity;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class StaffLogin
{
    public function __construct(private readonly PasswordCredentials $credentials, private readonly StaffSessions $sessions, private readonly UserSessionRows $rows) {}

    public function start(Session $session, string $accountCode, #[SensitiveParameter] string $password, #[SensitiveParameter] LoginDevice $device): string
    {
        $this->sessions->assertServerSide($session);
        $this->forget($session);
        $eligible = $this->sessions->staff()->where(fn ($q) => $q->whereNull('locked_until')->orWhereRaw('locked_until <= UTC_TIMESTAMP(6)'));
        $before = (clone $eligible)->where('account_code', $accountCode)->first();
        $id = $this->credentials->verify(clone $eligible, $accountCode, $password);
        $deadline = Date::now()->getTimestamp() + 300;
        $result = DB::connection('mariadb')->transaction(function () use ($eligible, $before, $id, $device, $deadline): array {
            $user = (clone $eligible)->where('users.id', $id)->lockForUpdate()->first();
            if ($before === null || $user === null || (int) $before->id !== $id
                || $this->sessions->fingerprint($before) !== $this->sessions->fingerprint($user)
                || $deadline <= Date::now()->getTimestamp()) {
                throw ValidationException::withMessages(['login' => __('login.reauthenticate')]);
            }

            return [$user, $this->rows->issue($user, $device, $this->sessions->fingerprint($user))];
        }, 3);
        [$user, $issued] = $result;
        if ($issued !== null) {
            $this->sessions->bind($session, $issued);

            return 'authenticated';
        }
        $session->regenerate(true);
        $proof = ['user_id' => (int) $user->id, 'expires_at' => $deadline];
        $proof['stamp'] = $this->stamp($session, $user, $proof);
        $session->put('staff_login', $proof);

        return 'choice';
    }

    public function choices(Session $session): array
    {
        return $this->withProof($session, fn (object $user): array => $this->rows->choices((int) $user->id));
    }

    public function revokeForChoice(Session $session, int $id): void
    {
        $this->withProof($session, fn (object $user) => $this->rows->revoke($user, $id));
        $this->forget($session);
    }

    private function withProof(Session $session, callable $action): mixed
    {
        $this->sessions->assertServerSide($session);
        $proof = $session->get('staff_login');
        if (! is_array($proof) || ! is_int($proof['user_id'] ?? null) || ! is_int($proof['expires_at'] ?? null)
            || ! is_string($proof['stamp'] ?? null)) {
            $this->reject($session);
        }
        $eligible = $this->sessions->staff()->where('users.id', $proof['user_id'])
            ->where(fn ($q) => $q->whereNull('locked_until')->orWhereRaw('locked_until <= UTC_TIMESTAMP(6)'));

        return DB::connection('mariadb')->transaction(function () use ($eligible, $session, $proof, $action): mixed {
            $user = (clone $eligible)->lockForUpdate()->first();
            if ($user === null || $proof['expires_at'] <= Date::now()->getTimestamp()
                || ! hash_equals($proof['stamp'], $this->stamp($session, $user, $proof))) {
                $this->reject($session);
            }

            return $action($user);
        }, 3);
    }

    private function stamp(Session $session, object $user, array $proof): string
    {
        return $this->rows->digest('caesar:staff-login:v1', json_encode([
            $session->getId(), $proof['user_id'], $proof['expires_at'], $this->sessions->fingerprint($user),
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
