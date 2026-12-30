<?php

namespace App\Reservations;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * RES-B2-30 monthly cleanup: removes the stored bytes of reservation attachments saved before the current Damascus month, on
 * either backend, and marks each row purged_at. The row, the ticket or order, revisions, finance notices, their frozen
 * snapshots and every sent email stay; screens keep listing the file as unavailable. Kept back: a file already purged,
 * quarantined (kept for review), referenced by a finance notice that is not delivered or superseded (it may still be sent or
 * retried), or of a flight or trip not before the cutoff. A storage_key is unique, so no other row shares its bytes.
 * Each file is re-checked under a row lock, removed and proven gone (every B2 version, ReservationAttachmentStore::remove),
 * then marked and audited in the same transaction. A file still waiting for the background offload is removed locally and its
 * pending mark cleared; ReservationAttachmentOffload then removes any copy it was uploading. A failure leaves the row unmarked and stops the batch (fail closed); a
 * repeat finds the same file and an already removed copy counts as gone, so every run is idempotent.
 */
final class ReservationAttachmentCleanup
{
    public const EVENT = 'reservation_attachment.bytes_purged';

    public const TIMEZONE = 'Asia/Damascus';

    /** Finance notice states that can never send again. */
    private const SETTLED = ['delivered', 'superseded_by_correction'];

    public function __construct(private readonly ReservationAttachmentStore $store) {}

    /** The UTC instant the current Damascus month began; files saved before it belong to earlier months. */
    public static function cutoff(?DateTimeImmutable $now = null): string
    {
        $local = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone(self::TIMEZONE));

        return $local->modify('first day of this month')->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * Lists (dry run) or removes up to $limit eligible files in ID order. The caller checks the cleanup flag before executing.
     *
     * @return array{cutoff: string, eligible: int, purged: int, failed: int}
     */
    public function run(int $limit, bool $execute, ?DateTimeImmutable $now = null): array
    {
        $database = DB::connection('mariadb');
        $cutoff = self::cutoff($now);
        $ids = $this->eligible($database->table('reservation_attachments as a'), $cutoff)->orderBy('a.id')->limit($limit)->pluck('a.id')
            ->map(fn (mixed $id): int => (int) $id)->all();
        $counts = ['cutoff' => $cutoff, 'eligible' => count($ids), 'purged' => 0, 'failed' => 0];
        if (! $execute) {
            return $counts;
        }
        foreach ($ids as $id) {
            try {
                $counts['purged'] += $this->purge($id, $cutoff) ? 1 : 0;
            } catch (Throwable $error) {
                // Class only: storage messages may name private paths. Nothing was marked; later files wait for the next run.
                Log::warning('reservation_attachment_cleanup_failed', ['attachment_id' => $id, 'exception' => $error::class]);
                $this->audit($id, 'failure', ['cutoff' => $cutoff]);
                $counts['failed']++;
                break;
            }
        }

        return $counts;
    }

    private function purge(int $id, string $cutoff): bool
    {
        $database = DB::connection('mariadb');

        return $database->transaction(function () use ($database, $id, $cutoff): bool {
            // Re-checked under the row lock: a notice frozen or a file changed since the listing keeps the file.
            $file = $this->eligible($database->table('reservation_attachments as a'), $cutoff)->where('a.id', $id)->lockForUpdate()
                ->first(['a.id', 'a.storage_key', 'a.storage_backend', 'a.created_at']);
            if ($file === null) {
                return false;
            }
            $this->store->remove($file->storage_backend, $file->storage_key);
            if ($file->storage_backend !== ReservationAttachmentStore::LOCAL) {
                // A local copy left by an interrupted offload goes too; the key is unique to this file.
                $this->store->remove(ReservationAttachmentStore::LOCAL, $file->storage_key);
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            // The row lock orders this against the offload's conditional switch, which then finds the file purged (no resurrection).
            $database->table('reservation_attachments')->where('id', $id)->whereNull('purged_at')->update(['purged_at' => $now, 'offload_pending_at' => null]);
            $this->audit($id, 'success', ['storage_backend' => $file->storage_backend, 'created_at' => $file->created_at, 'cutoff' => $cutoff], $now);

            return true;
        });
    }

    private function eligible(Builder $query, string $cutoff): Builder
    {
        return $query->whereNull('a.purged_at')->where('a.created_at', '<', $cutoff)->where('a.scan_status', '<>', 'quarantined')
            ->whereNotExists(fn (Builder $open) => $open->from('finance_notification_attachments as s')
                ->join('finance_notifications as n', 'n.id', '=', 's.finance_notification_id')
                ->whereColumn('s.reservation_attachment_id', 'a.id')->whereNotIn('n.status', self::SETTLED))
            ->whereNotExists(fn (Builder $flight) => $flight->from('air_tickets as t')->whereColumn('t.id', 'a.air_ticket_id')->where('t.flight_at_utc', '>=', $cutoff))
            ->whereNotExists(fn (Builder $trip) => $trip->from('ground_transport_orders as g')->whereColumn('g.id', 'a.ground_transport_order_id')->where('g.trip_at_utc', '>=', $cutoff));
    }

    /** System audit row without an actor; never a storage key or path. */
    private function audit(int $id, string $result, array $after, ?string $now = null): void
    {
        $database = DB::connection('mariadb');
        $department = $database->table('reservation_attachments as a')->leftJoin('air_tickets as t', 't.id', '=', 'a.air_ticket_id')
            ->leftJoin('ground_transport_orders as g', 'g.id', '=', 'a.ground_transport_order_id')->where('a.id', $id)
            ->value(DB::raw('COALESCE(t.department_id, g.department_id)'));
        $database->table('audit_events')->insert([
            'event_type' => self::EVENT, 'actor_user_id' => null, 'actor_role_id' => null, 'actor_department_id' => null,
            'subject_type' => 'reservation_attachment', 'subject_id' => $id, 'department_id' => $department,
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'result' => $result,
            'occurred_at' => $now ?? $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now,
        ]);
    }
}
