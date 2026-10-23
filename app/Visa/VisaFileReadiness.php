<?php

namespace App\Visa;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one file readiness rule (D-163 with the D-254 Staging exception) used by review, correction, change, initial approval,
 * finance snapshots and finance byte checks alike. A file set is ready when it lists 1-10 distinct files of the request, none
 * removed, each in an allowed context and usable: scanned available, or a pending_scan file a head released for testing with
 * its exact bytes while the exception is active. The exception is active only when the environment is exactly "staging" and
 * config visa.unscanned_test_release is true; Production never accepts a released file, whatever the flag or stored rows say.
 * Preparation must be ready, except for a set that actually carries a released pending test file (no code marks it ready).
 */
final class VisaFileReadiness
{
    public const MAX_FILES = 10;

    public function exceptionActive(): bool
    {
        return app()->environment() === 'staging' && config('visa.unscanned_test_release') === true;
    }

    /**
     * The listed files of the request keyed by ID, each with released_sha256 (null when never released).
     *
     * @param  list<mixed>  $ids
     */
    public function files(int $requestId, array $ids, bool $lock): Collection
    {
        $ids = array_values(array_filter($ids, fn (mixed $id): bool => is_int($id) && $id > 0));
        if ($ids === []) {
            return collect();
        }
        // A release counts only for the same file of the same request (the schema enforces the pair too).
        $query = DB::connection('mariadb')->table('visa_attachments as a')
            ->leftJoin('visa_attachment_test_releases as t', fn ($join) => $join->on('t.visa_attachment_id', '=', 'a.id')->on('t.visa_request_id', '=', 'a.visa_request_id'))
            ->where('a.visa_request_id', $requestId)->whereIn('a.id', $ids)->orderBy('a.id');
        if ($lock) {
            $query->sharedLock();
        }

        return $query->get(['a.id', 'a.attachment_context', 'a.scan_status', 'a.removed_at', 'a.original_name', 'a.safe_name', 'a.mime_type',
            'a.size_bytes', 'a.sha256', 'a.storage_key', 't.sha256_snapshot as released_sha256', 't.released_at'])->keyBy('id');
    }

    /** Scanned available, or released for testing with the same bytes while the exception is active. Removed files never are. */
    public function usable(object $file): bool
    {
        if ($file->removed_at !== null) {
            return false;
        }

        return $file->scan_status === 'available' || $this->releasedPending($file);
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

    /**
     * $request needs id and preparation_status. Commands pass $lock so the files cannot change before they commit. Preparation
     * must be ready, unless this very set carries at least one released pending test file (the D-254 stand-in for the scanner);
     * an all-available set of a preparing request never becomes ready through the flag alone.
     *
     * @param  list<string>  $contexts
     */
    public function ready(object $request, mixed $ids, bool $lock = true, array $contexts = ['approved']): bool
    {
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > self::MAX_FILES || count($ids) !== count(array_unique($ids, SORT_REGULAR))) {
            return false;
        }
        $rows = $this->files((int) $request->id, $ids, $lock);

        return $rows->count() === count($ids)
            && $rows->every(fn (object $file): bool => in_array($file->attachment_context, $contexts, true) && $this->usable($file))
            && ($request->preparation_status === 'ready' || $rows->contains(fn (object $file): bool => $this->releasedPending($file)));
    }

    /** The same rule as SQL on a visa_requests query aliased r, for the current version's approved files. */
    public function whereReady(Builder $query): void
    {
        $listed = "FROM JSON_TABLE(v.attachment_ids_snapshot, '$[*]' COLUMNS (attachment_id BIGINT UNSIGNED PATH '$')) AS listed
            LEFT JOIN visa_attachments AS f ON f.id = listed.attachment_id AND f.visa_request_id = r.id";
        $released = "(f.scan_status = 'pending_scan' AND EXISTS (SELECT 1 FROM visa_attachment_test_releases AS t
            WHERE t.visa_attachment_id = f.id AND t.visa_request_id = f.visa_request_id AND t.sha256_snapshot = f.sha256))";
        $active = $this->exceptionActive();
        $usable = $active ? "(f.scan_status = 'available' OR $released)" : "f.scan_status = 'available'";
        $prepared = $active ? "(r.preparation_status = 'ready' OR EXISTS (SELECT 1 $listed WHERE f.removed_at IS NULL AND $released))" : "r.preparation_status = 'ready'";
        $query->whereExists(fn (Builder $version) => $version->from('visa_request_versions as v')->whereColumn('v.visa_request_id', 'r.id')
            ->whereColumn('v.version_number', 'r.current_version')->whereRaw('JSON_LENGTH(v.attachment_ids_snapshot) BETWEEN 1 AND '.self::MAX_FILES)
            ->whereRaw("(SELECT COUNT(DISTINCT d.attachment_id) FROM JSON_TABLE(v.attachment_ids_snapshot, '$[*]' COLUMNS (attachment_id BIGINT UNSIGNED PATH '$')) AS d)
                = JSON_LENGTH(v.attachment_ids_snapshot)")
            ->whereRaw("NOT EXISTS (SELECT 1 $listed WHERE f.id IS NULL OR f.attachment_context <> 'approved' OR f.removed_at IS NOT NULL OR NOT $usable)")
            ->whereRaw($prepared));
    }
}
