<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;

/** Staff self-recovery enqueue only (D-127/D-241); delivery mints the token later. Owner recovery is separate (D-247). */
final class PasswordResetRequests
{
    public const EVENT = 'identity.staff_password_reset';

    public function __construct(private readonly StaffSessions $staff) {}

    /** Every outcome is the same void: unknown, Owner, ineligible, pending email change or throttled. */
    public function request(string $accountCode): void
    {
        $eligible = $this->staff->staff();
        $id = (clone $eligible)->where('users.account_code', $accountCode)->value('users.id');
        if ($id === null) {
            return;
        }
        $database = DB::connection('mariadb');
        $database->transaction(function () use ($database, $eligible, $id): void {
            // User then previous request rows: the lock order later delivery and consume must keep.
            if ((clone $eligible)->where('users.id', $id)->lockForUpdate()->first() === null
                || $this->emailChangePending((int) $id) || $this->limited((int) $id)) {
                return;
            }
            $previous = $database->table('password_reset_tokens')->where('user_id', $id)
                ->whereNull('used_at')->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->pluck('id');
            if ($previous->isNotEmpty()) {
                $database->table('password_reset_tokens')->whereIn('id', $previous)
                    ->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                // An in-flight delivery must recheck revocation before sending.
                $database->table('outbox_events')->where('event_type', self::EVENT)
                    ->whereIn('event_key', $previous->map(fn ($tokenId) => self::EVENT.':'.$tokenId))
                    ->where('state', 'queued')->update(['state' => 'cancelled', 'completed_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            }
            $tokenId = $database->table('password_reset_tokens')->insertGetId([
                'user_id' => $id, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $database->table('outbox_events')->insert([
                'event_key' => self::EVENT.':'.$tokenId,
                'event_type' => self::EVENT, 'aggregate_kind' => 'password_reset_token',
                'aggregate_id' => $tokenId, 'payload_ref' => 'password_reset_tokens:'.$tokenId,
                'state' => 'queued', 'available_at' => DB::raw('UTC_TIMESTAMP(6)'), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        }, 3);
    }

    private function emailChangePending(int $userId): bool
    {
        return DB::connection('mariadb')->table('recovery_email_changes')->where('user_id', $userId)
            ->whereNull('verified_at')->whereNull('cancelled_at')->exists();
    }

    /** Same conservative cap as email verification (D-242); revoked requests still count. */
    private function limited(int $userId): bool
    {
        $recent = DB::connection('mariadb')->table('password_reset_tokens')->where('user_id', $userId)
            ->whereRaw('created_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR');

        return (clone $recent)->count() >= 5 || (clone $recent)->whereRaw('created_at > UTC_TIMESTAMP(6) - INTERVAL 60 SECOND')->exists();
    }
}
