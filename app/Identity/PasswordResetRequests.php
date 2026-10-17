<?php

namespace App\Identity;

use Illuminate\Support\Facades\DB;

/** Self-recovery enqueue only (D-127/D-241/D-247); delivery mints the token later. Staff and Owner never share an entry point. */
final class PasswordResetRequests
{
    public const EVENT = 'identity.staff_password_reset';

    public const OWNER_EVENT = 'identity.owner_password_reset';

    public function __construct(private readonly PasswordResetSubjects $subjects, private readonly OwnerRecoveryCodeUsage $codes) {}

    /** Staff only. Every outcome is the same void: unknown, Owner, ineligible, pending email change or throttled. */
    public function request(string $accountCode): void
    {
        $this->enqueue(PasswordResetSubjects::STAFF, $accountCode);
    }

    /** Active bootstrap Owner only, and only while a backup code is left to pair with the link (D-247); same silent void. */
    public function requestOwner(string $accountCode): void
    {
        $this->enqueue(PasswordResetSubjects::OWNER, $accountCode);
    }

    private function enqueue(string $purpose, string $accountCode): void
    {
        $eligible = $this->subjects->eligible($purpose);
        $id = (clone $eligible)->where('users.account_code', $accountCode)->value('users.id');
        if ($id === null) {
            return;
        }
        $database = DB::connection('mariadb');
        $database->transaction(function () use ($database, $eligible, $id, $purpose): void {
            // User then previous request rows: the lock order later delivery and consume must keep.
            if ((clone $eligible)->where('users.id', $id)->lockForUpdate()->first() === null
                || $this->emailChangePending((int) $id) || $this->limited((int) $id)
                || ($purpose === PasswordResetSubjects::OWNER && ! $this->codes->usable((int) $id))) {
                return;
            }
            $previous = $database->table('password_reset_tokens')->where('user_id', $id)
                ->whereNull('used_at')->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->pluck('id');
            if ($previous->isNotEmpty()) {
                $database->table('password_reset_tokens')->whereIn('id', $previous)
                    ->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                self::cancelQueued($previous, DB::raw('UTC_TIMESTAMP(6)'));
            }
            $event = PasswordResetSubjects::requestEvent($purpose);
            $tokenId = $database->table('password_reset_tokens')->insertGetId([
                'user_id' => $id, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $database->table('outbox_events')->insert([
                'event_key' => $event.':'.$tokenId,
                'event_type' => $event, 'aggregate_kind' => 'password_reset_token',
                'aggregate_id' => $tokenId, 'payload_ref' => 'password_reset_tokens:'.$tokenId,
                'state' => 'queued', 'available_at' => DB::raw('UTC_TIMESTAMP(6)'), 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
        }, 3);
    }

    /** Cancels queued link deliveries of revoked requests, of either subject; an in-flight delivery rechecks revocation before sending. */
    public static function cancelQueued(iterable $requestIds, mixed $now): void
    {
        $keys = [];
        foreach ($requestIds as $requestId) {
            $keys[] = self::EVENT.':'.$requestId;
            $keys[] = self::OWNER_EVENT.':'.$requestId;
        }
        DB::connection('mariadb')->table('outbox_events')->whereIn('event_type', [self::EVENT, self::OWNER_EVENT])
            ->whereIn('event_key', $keys)->where('state', 'queued')->update(['state' => 'cancelled', 'completed_at' => $now]);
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
