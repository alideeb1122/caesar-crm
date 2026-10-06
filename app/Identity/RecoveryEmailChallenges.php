<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Table operations only; callers hold the eligible user's lock and validate their proof. */
final class RecoveryEmailChallenges
{
    public function awaitingVerification(object $user): bool
    {
        return (int) $user->must_change_password === 0 && $user->password_changed_at !== null
            && $user->recovery_email !== null && $user->recovery_email_verified_at === null;
    }

    public function assertRequestLimit(int $userId): void
    {
        // Cancelled requests still count toward the rolling cap.
        $recent = DB::connection('mariadb')->table('recovery_email_changes')->where('user_id', $userId)
            ->whereRaw('created_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR');
        if ((clone $recent)->count() >= 5 || (clone $recent)->whereRaw('created_at > UTC_TIMESTAMP(6) - INTERVAL 60 SECOND')->exists()) {
            throw ValidationException::withMessages(['email_verification' => __('email_verification.throttled')]);
        }
    }

    public function cancelActive(int $userId, string $eventType): void
    {
        $active = DB::connection('mariadb')->table('recovery_email_changes')->where('user_id', $userId)
            ->whereNull('verified_at')->whereNull('cancelled_at')->lockForUpdate()->first();
        if ($active === null) {
            return;
        }
        DB::connection('mariadb')->table('recovery_email_changes')->where('id', $active->id)
            ->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        // In-flight delivery rechecks cancellation before sending.
        DB::connection('mariadb')->table('outbox_events')->where('event_key', $eventType.':'.$active->id)
            ->where('state', 'queued')->update(['state' => 'cancelled', 'completed_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    public function enqueue(object $user, string $eventType): void
    {
        $challengeId = DB::connection('mariadb')->table('recovery_email_changes')->insertGetId([
            'user_id' => $user->id, 'old_email' => null, 'pending_email' => $user->recovery_email,
            'requested_by_user_id' => $user->id, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        DB::connection('mariadb')->table('outbox_events')->insert([
            'event_key' => $eventType.':'.$challengeId,
            'event_type' => $eventType, 'aggregate_kind' => 'recovery_email_change',
            'aggregate_id' => $challengeId, 'payload_ref' => 'recovery_email_changes:'.$challengeId,
            'state' => 'queued', 'available_at' => DB::raw('UTC_TIMESTAMP(6)'), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    public function lockUsable(int $userId, string $email, string $tokenHash): ?object
    {
        return DB::connection('mariadb')->table('recovery_email_changes')
            ->where('user_id', $userId)->where('verification_token_hash', $tokenHash)
            ->whereNull('old_email')->whereRaw('BINARY pending_email = BINARY ?', [$email])
            ->whereNull('verified_at')->whereNull('cancelled_at')->whereRaw('expires_at > UTC_TIMESTAMP(6)')
            ->lockForUpdate()->first();
    }

    public function markVerified(int $challengeId, int $userId): void
    {
        DB::connection('mariadb')->table('recovery_email_changes')->where('id', $challengeId)
            ->update(['verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        DB::connection('mariadb')->table('users')->where('id', $userId)
            ->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }
}
