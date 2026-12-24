<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;

/** What every completed password change ends (D-127/D-133), whether by reset link or by the signed-in user. Callers hold the user lock. */
final class PasswordChangeRevocations
{
    /** Every unrevoked row, including expired history, so no older session row can ever be revived. */
    public function sessions(object $user, string $now, string $reason): int
    {
        $database = DB::connection('mariadb');
        $sessions = $database->table('user_sessions')->where('user_id', $user->id)->whereNull('revoked_at')
            ->orderBy('id')->lockForUpdate()->pluck('id');
        foreach ($sessions as $sessionId) {
            $database->table('user_sessions')->where('id', $sessionId)->update([
                'revoked_at' => $now, 'revoked_by_user_id' => $user->id, 'revocation_reason' => $reason,
            ]);
            $database->table('audit_events')->insert([
                'event_type' => 'session.revoked', 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
                'actor_department_id' => $user->current_department_id, 'subject_type' => 'session', 'subject_id' => (int) $sessionId,
                'after_json' => json_encode(['issued' => false, 'revoked' => true], JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
            ]);
        }

        return $sessions->count();
    }

    /** Unused reset requests other than a just consumed one; used history stays as is. */
    public function resetRequests(object $user, string $now, ?int $usedId = null): int
    {
        $database = DB::connection('mariadb');
        $others = $database->table('password_reset_tokens')->where('user_id', $user->id)
            ->when($usedId !== null, fn ($query) => $query->where('id', '!=', $usedId))
            ->whereNull('used_at')->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->pluck('id');
        if ($others->isNotEmpty()) {
            $database->table('password_reset_tokens')->whereIn('id', $others)->update(['revoked_at' => $now]);
            PasswordResetRequests::cancelQueued($others, $now);
        }

        return $others->count();
    }
}
