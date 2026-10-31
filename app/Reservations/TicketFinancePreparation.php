<?php

namespace App\Reservations;

use App\Finance\FinanceAlerts;
use App\Finance\FinanceMessage;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Releases air ticket finance notices to the delivery worker once their frozen files are genuinely available, or on Staging
 * with the exception active are unscanned test files with the frozen bytes (D-262, TicketFileReadiness; no head release). A
 * ticket notice is stored queued with no due time until then; nothing here scans, marks a file clean or sends.
 * The bytes are checked first through the sender's own spool checks, outside any transaction; the due time is then set under
 * the notification lock only while it is still waiting and every frozen row is still available. No attempt is opened, so no
 * automatic attempt budget is consumed while files wait.
 * D-263: a waiting notice whose frozen file metadata can never be sent (FinanceMessage::ticketFileState) gets the one shared
 * finance attention alert, recorded after the whole batch in its own transaction, so an alert error is reported but never
 * delays another notice. The notice keeps waiting as before: nothing is released, cancelled or replaced. A normal pending scan
 * opens no alert. Copies that fail verification get a distinct, possibly temporary, attention message, never a permanent-damage claim.
 */
final class TicketFinancePreparation
{
    public function __construct(private readonly FinanceMessage $message, private readonly TicketFileReadiness $readiness, private readonly FinanceAlerts $alerts) {}

    /** @return array{prepared: int, waiting: int} */
    public function prepare(int $limit = 10): array
    {
        $database = DB::connection('mariadb');
        if ($database->getDriverName() !== 'mariadb' || $database->transactionLevel() !== 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('finance_preparation_invalid_context');
        }
        $counts = ['prepared' => 0, 'waiting' => 0];
        $held = [];
        $waiting = $database->table('finance_notifications')->whereNotNull('air_ticket_id')->where('status', 'queued')->whereNull('next_attempt_at')
            // Never inspected first, then the least recently inspected: a waiting head of the queue cannot starve a later ready notice.
            ->orderByRaw('preparation_checked_at IS NOT NULL')->orderBy('preparation_checked_at')->orderBy('id')->limit($limit)->get(['id', 'air_ticket_id']);
        foreach ($waiting as $notification) {
            $ready = $this->message->ticketFilesReady($notification) && $database->transaction(function () use ($database, $notification): bool {
                $locked = $database->table('finance_notifications')->where('id', $notification->id)->lockForUpdate()->first(['id', 'air_ticket_id', 'status', 'created_at', 'next_attempt_at']);
                $frozen = $database->table('finance_notification_attachments as s')
                    ->join('reservation_attachments as a', 'a.id', '=', 's.reservation_attachment_id')
                    ->join('finance_notifications as n', 'n.id', '=', 's.finance_notification_id')
                    ->where('s.finance_notification_id', $notification->id)->sharedLock()
                    ->get(['a.air_ticket_id', 'a.scan_status', 'a.created_at', 'a.scanned_at', 'a.available_at', 'a.removed_at', 'a.sha256', 's.sha256_snapshot',
                        'n.created_at as notice_created_at', FinanceMessage::ticketRemovalProof(), DB::raw('UTC_TIMESTAMP(6) AS checked_at')]);
                $total = $database->table('finance_notification_attachments')->where('finance_notification_id', $notification->id)->count();
                $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
                if ($locked === null || $locked->status !== 'queued' || $locked->next_attempt_at !== null || $frozen->isEmpty() || $frozen->count() !== $total
                    || ! $frozen->every(fn (object $file): bool => (int) $file->air_ticket_id === (int) $locked->air_ticket_id
                        // The sender's own rule: availability follows the file's upload, not the notice, and a file removed
                        // after genuine availability still serves a notice written before the removal. An active unscanned
                        // test file with the frozen hash counts only while the Staging exception is active (D-262); its
                        // actual bytes were proven just before by the sender's own spool check.
                        && (FinanceMessage::ticketFileReady($file) || $this->readiness->unscannedTest($file)) && $file->sha256 === $file->sha256_snapshot)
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
                if (! $database->table('notification_events')->where('finance_notification_id', $notification->id)->exists()
                    && $this->message->ticketFileState($notification) !== 'waiting') {
                    $held[] = (int) $notification->id;
                }
            }
            $counts[$ready ? 'prepared' : 'waiting']++;
        }
        // Rechecked under the alert's own locks; a notice that changed meanwhile records nothing.
        foreach ($held as $id) {
            $this->alerts->record($id);
        }

        return $counts;
    }
}
