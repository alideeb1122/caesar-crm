<?php

namespace App\Reservations;

use App\Finance\FinanceMessage;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Releases ground transport finance notices that froze files to the delivery worker once those files are genuinely available,
 * like TicketFinancePreparation. A notice without files is already due at creation and never waits here. Nothing scans, marks
 * a file clean or sends. The bytes are checked first through the sender's own spool checks, outside any transaction; the due
 * time is then set under the notification lock only while it is still waiting and every frozen row is still available. No
 * attempt is opened, so no automatic attempt budget is consumed while files wait.
 */
final class GroundFinancePreparation
{
    public function __construct(private readonly FinanceMessage $message) {}

    /** @return array{prepared: int, waiting: int} */
    public function prepare(int $limit = 10): array
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('finance_preparation_invalid_context');
        }
        $counts = ['prepared' => 0, 'waiting' => 0];
        $waiting = $database->table('finance_notifications')->whereNotNull('ground_transport_order_id')->where('status', 'queued')->whereNull('next_attempt_at')
            // Never inspected first, then the least recently inspected: a waiting head of the queue cannot starve a later ready notice.
            ->orderByRaw('preparation_checked_at IS NOT NULL')->orderBy('preparation_checked_at')->orderBy('id')->limit($limit)->get(['id', 'ground_transport_order_id']);
        foreach ($waiting as $notification) {
            $ready = $this->message->groundFilesReady($notification) && $database->transaction(function () use ($database, $notification): bool {
                $locked = $database->table('finance_notifications')->where('id', $notification->id)->lockForUpdate()
                    ->first(['id', 'ground_transport_order_id', 'status', 'created_at', 'next_attempt_at']);
                $frozen = $database->table('finance_notification_attachments as s')->join('reservation_attachments as a', 'a.id', '=', 's.reservation_attachment_id')
                    ->where('s.finance_notification_id', $notification->id)->sharedLock()
                    ->get(['a.ground_transport_order_id', 'a.scan_status', 'a.created_at', 'a.scanned_at', 'a.available_at', 'a.removed_at', 'a.sha256', 's.sha256_snapshot',
                        DB::raw('UTC_TIMESTAMP(6) AS checked_at')]);
                $total = $database->table('finance_notification_attachments')->where('finance_notification_id', $notification->id)->count();
                $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
                // Only a notice that froze files waits; one with none was due at creation, so an empty set here is inconsistent.
                if ($locked === null || $locked->status !== 'queued' || $locked->next_attempt_at !== null || $frozen->isEmpty() || $frozen->count() !== $total
                    || ! $frozen->every(fn (object $file): bool => (int) $file->ground_transport_order_id === (int) $locked->ground_transport_order_id
                        && FinanceMessage::groundFileReady($file) && $file->sha256 === $file->sha256_snapshot)
                    || $now < $locked->created_at) {
                    return false;
                }

                return $database->table('finance_notifications')->where('id', $notification->id)->where('status', 'queued')->whereNull('next_attempt_at')
                    ->update(['next_attempt_at' => $now, 'preparation_checked_at' => $now]) === 1;
            }, 3);
            if (! $ready) {
                // Only the inspection time moves; status, due time and attempts are untouched.
                $database->table('finance_notifications')->where('id', $notification->id)->where('status', 'queued')->whereNull('next_attempt_at')
                    ->update(['preparation_checked_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            }
            $counts[$ready ? 'prepared' : 'waiting']++;
        }

        return $counts;
    }
}
