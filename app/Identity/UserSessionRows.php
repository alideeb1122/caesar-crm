<?php

namespace App\Identity;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

/** Persistence mechanics only. Callers own identity eligibility, proof and user-lock ordering. */
final class UserSessionRows
{
    public function active(int $userId): Builder
    {
        return DB::connection('mariadb')->table('user_sessions')->where('user_id', $userId)->whereNull('revoked_at')
            ->whereRaw('idle_expires_at > UTC_TIMESTAMP(6) AND absolute_expires_at > UTC_TIMESTAMP(6)');
    }

    public function issue(object $user, #[SensitiveParameter] LoginDevice $device, #[SensitiveParameter] string $fingerprint): ?array
    {
        $this->assertTransaction();
        if ($this->active((int) $user->id)->lockForUpdate()->get(['id'])->count() >= 2) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $absolute = CarbonImmutable::parse($now, 'UTC')->addSeconds(43200)->format('Y-m-d H:i:s.u');
        $id = DB::connection('mariadb')->table('user_sessions')->insertGetId([
            'user_id' => $user->id, 'session_hash' => $this->digest('caesar:user-session:v1', $token),
            'device_key_hash' => $this->digest('caesar:user-device:v1', $device->deviceKey),
            'device_name' => $device->deviceName, 'user_agent_summary' => $device->userAgentSummary, 'ip_address' => $device->ipAddress,
            'created_at' => $now, 'last_activity_at' => $now, 'absolute_expires_at' => $absolute,
            'idle_expires_at' => CarbonImmutable::parse($now, 'UTC')->addSeconds(3600)->format('Y-m-d H:i:s.u'),
        ]);
        $this->audit($user, 'user.logged_in', (int) $id);

        return ['user_session_id' => (int) $id, 'user_id' => (int) $user->id, 'token' => $token,
            'absolute_expires_at' => $absolute, 'fingerprint' => $fingerprint];
    }

    public function choices(int $userId): array
    {
        $this->assertTransaction();

        return $this->active($userId)->orderBy('id')->lockForUpdate()
            ->get(['id', 'device_name', 'user_agent_summary', 'last_activity_at'])
            ->map(fn (object $row): array => (array) $row)->all();
    }

    public function revoke(object $user, int $sessionId, string $reason = 'user_revoked'): void
    {
        $this->assertTransaction();
        $row = $this->active((int) $user->id)->where('id', $sessionId)->lockForUpdate()->first();
        if ($row === null) {
            throw ValidationException::withMessages(['login' => __('login.reauthenticate')]);
        }
        DB::connection('mariadb')->table('user_sessions')->where('id', $row->id)->update([
            'revoked_at' => DB::raw('UTC_TIMESTAMP(6)'), 'revoked_by_user_id' => $user->id, 'revocation_reason' => $reason,
        ]);
        $this->audit($user, $reason === 'logout' ? 'user.logged_out' : 'session.revoked', (int) $row->id);
    }

    public function digest(string $purpose, #[SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', $secret, hash_hmac('sha256', $purpose, app('encrypter')->getKey(), true));
    }

    private function audit(object $user, string $event, int $sessionId): void
    {
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => $event, 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
            'actor_department_id' => $user->current_department_id, 'subject_type' => 'session', 'subject_id' => $sessionId,
            'after_json' => json_encode(['issued' => $event === 'user.logged_in', 'revoked' => $event !== 'user.logged_in'], JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function assertTransaction(): void
    {
        if (DB::connection('mariadb')->transactionLevel() === 0) {
            throw new RuntimeException('Session mutation requires the caller\'s identity transaction.');
        }
    }
}
