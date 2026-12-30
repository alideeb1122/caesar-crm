<?php

namespace App\Reservations;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one air ticket file rule for the Staging exception (S-07-S1-T, changed by D-262), used by the scoped download, the
 * finance preparation and the finance sender alike. While the exception is active (environment exactly "staging" and config
 * reservations.unscanned_test_release true), every not removed pending_scan file of an air ticket counts as a test file as
 * soon as it is saved: no head release is needed. It is never a scan result: no code marks it scanned or available, and it is
 * labelled unscanned everywhere. This rule is metadata only; each caller still proves the actual private bytes (size and
 * SHA-256, and the sender also MIME and the frozen notice hash) before serving or sending, so a missing or changed file stays
 * blocked. Production never accepts an unscanned file, whatever the flag or stored rows say. Ground files never use it.
 */
final class TicketFileReadiness
{
    public const MAX_FILES = 10;

    public function exceptionActive(): bool
    {
        return app()->environment() === 'staging' && config('reservations.unscanned_test_release') === true;
    }

    /**
     * Left-joins historical releases for the retained compatibility endpoint only. They no longer decide readiness.
     */
    public static function joinRelease(Builder $query): Builder
    {
        return $query->leftJoin('ticket_attachment_test_releases as tr', fn ($join) => $join->on('tr.reservation_attachment_id', '=', 'a.id')
            ->on('tr.air_ticket_id', '=', 'a.air_ticket_id'));
    }

    /**
     * The listed files of the ticket keyed by ID.
     *
     * @param  list<int>  $ids
     */
    public function files(int $ticketId, array $ids): Collection
    {
        $ids = array_values(array_filter($ids, fn (mixed $id): bool => is_int($id) && $id > 0));
        if ($ids === []) {
            return collect();
        }

        return DB::connection('mariadb')->table('reservation_attachments as a')->where('a.air_ticket_id', $ticketId)->whereIn('a.id', $ids)
            ->orderBy('a.id')->get(['a.id', 'a.air_ticket_id', 'a.scan_status', 'a.removed_at', 'a.purged_at', 'a.safe_name', 'a.mime_type', 'a.size_bytes', 'a.sha256',
                'a.storage_key', 'a.storage_backend'])
            ->keyBy('id');
    }

    /**
     * Scanned available and active, or an unscanned test file while the exception is active; the caller proves the bytes.
     * RES-B2-30: a file whose bytes the monthly cleanup removed is never usable; its row still lists it as unavailable.
     */
    public function usable(object $file): bool
    {
        return $file->removed_at === null && ($file->purged_at ?? null) === null && ($file->scan_status === 'available' || $this->unscannedTest($file));
    }

    /**
     * A not removed pending_scan file of an air ticket while the exception is active: eligible for the scoped download and the
     * frozen finance notices, labelled unscanned, without any head release. Never a scan result; never Ground (no air ticket).
     */
    public function unscannedTest(object $file): bool
    {
        return ($file->air_ticket_id ?? null) !== null && $file->removed_at === null && $file->scan_status === 'pending_scan' && $this->exceptionActive();
    }
}
