<?php

namespace App\Reservations;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one air ticket file rule for the S-07-S1-T Staging exception, used by the release, the scoped download, the finance
 * preparation and the finance sender alike. A pending_scan file a RESERVATIONS head released for testing counts only while it
 * is not removed, its current hash still equals the released hash, and the exception is active: the environment is exactly
 * "staging" and config reservations.unscanned_test_release is true. Production never accepts a released file, whatever the
 * flag or stored rows say. It is never a scan result: no code marks it scanned or available. Ground files have no release.
 */
final class TicketFileReadiness
{
    public const MAX_FILES = 10;

    /** The release hash column of joinRelease's alias, selected as released_sha256. */
    public const RELEASED = 'tr.sha256_snapshot as released_sha256';

    public function exceptionActive(): bool
    {
        return app()->environment() === 'staging' && config('reservations.unscanned_test_release') === true;
    }

    /**
     * Left-joins the file's own release onto a query with reservation_attachments aliased a; select RELEASED for the hash.
     * A release counts only for the same file of the same ticket (the schema enforces the pair too).
     */
    public static function joinRelease(Builder $query): Builder
    {
        return $query->leftJoin('ticket_attachment_test_releases as tr', fn ($join) => $join->on('tr.reservation_attachment_id', '=', 'a.id')
            ->on('tr.air_ticket_id', '=', 'a.air_ticket_id'));
    }

    /**
     * The listed files of the ticket keyed by ID, each with released_sha256 (null when never released).
     *
     * @param  list<int>  $ids
     */
    public function files(int $ticketId, array $ids): Collection
    {
        $ids = array_values(array_filter($ids, fn (mixed $id): bool => is_int($id) && $id > 0));
        if ($ids === []) {
            return collect();
        }

        return self::joinRelease(DB::connection('mariadb')->table('reservation_attachments as a'))->where('a.air_ticket_id', $ticketId)->whereIn('a.id', $ids)
            ->orderBy('a.id')->get(['a.id', 'a.scan_status', 'a.removed_at', 'a.safe_name', 'a.mime_type', 'a.size_bytes', 'a.sha256', 'a.storage_key', self::RELEASED])
            ->keyBy('id');
    }

    /** Scanned available and active, or released for testing with the same bytes while the exception is active. */
    public function usable(object $file): bool
    {
        return $file->removed_at === null && ($file->scan_status === 'available' || $this->releasedPending($file));
    }

    /** A pending_scan file whose test release matches its current bytes; not a scan result and not usable by itself. */
    public function released(object $file): bool
    {
        return is_string($file->released_sha256 ?? null) && hash_equals($file->released_sha256, $file->sha256);
    }

    /** A not removed pending_scan file usable only through its matching test release while the exception is active. */
    public function releasedPending(object $file): bool
    {
        return $file->removed_at === null && $file->scan_status === 'pending_scan' && $this->released($file) && $this->exceptionActive();
    }
}
