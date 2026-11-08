<?php

namespace App\Visa;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one file readiness rule (D-163 with the D-254 Staging exception) used by review, correction, change, initial approval,
 * finance snapshots and finance byte checks alike. A file set is ready when it lists 1-10 distinct files of the request, none
 * removed, each in an allowed context and usable: scanned available, or pending_scan while the S13 Staging exception is
 * active. The exception requires exactly "staging" and boolean config visa.unscanned_test_release; Production never accepts
 * an unscanned test file. Historical releases are preserved but no longer decide readiness. Actual bytes are checked by the
 * download and finance sender. Preparation must be ready, except for a set carrying a pending test file; no scan is written.
 */
final class VisaFileReadiness
{
    public const MAX_FILES = 10;

    public function exceptionActive(): bool
    {
        return app()->environment() === 'staging' && config('visa.unscanned_test_release') === true;
    }

    /**
     * Only files owned by this request; locks protect the command's selected metadata, not the private bytes.
     *
     * @param  list<mixed>  $ids
     */
    public function files(int $requestId, array $ids, bool $lock): Collection
    {
        $ids = array_values(array_filter($ids, fn (mixed $id): bool => is_int($id) && $id > 0));
        if ($ids === []) {
            return collect();
        }
        $query = DB::connection('mariadb')->table('visa_attachments as a')
            ->where('a.visa_request_id', $requestId)->whereIn('a.id', $ids)->orderBy('a.id');
        if ($lock) {
            $query->sharedLock();
        }

        return $query->get(['a.id', 'a.attachment_context', 'a.scan_status', 'a.removed_at', 'a.original_name', 'a.safe_name', 'a.mime_type',
            'a.size_bytes', 'a.sha256', 'a.storage_key'])->keyBy('id');
    }

    /** Metadata eligibility only; a removed file never becomes usable through the exception. */
    public function usable(object $file): bool
    {
        if ($file->removed_at !== null) {
            return false;
        }

        return $file->scan_status === 'available' || $this->unscannedTest($file);
    }

    /** This never changes a scan result or grants a download without the caller's scope and byte checks. */
    public function unscannedTest(object $file): bool
    {
        return $file->removed_at === null && $file->scan_status === 'pending_scan' && $this->exceptionActive();
    }

    /**
     * $request needs id and preparation_status. Commands pass $lock so the files cannot change before they commit. Preparation
     * must be ready, unless this very set carries at least one pending test file (the Staging stand-in for the scanner);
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
            && ($request->preparation_status === 'ready' || $rows->contains(fn (object $file): bool => $this->unscannedTest($file)));
    }

    /** The same rule as SQL on a visa_requests query aliased r, for the current version's approved files. */
    public function whereReady(Builder $query): void
    {
        $listed = "FROM JSON_TABLE(v.attachment_ids_snapshot, '$[*]' COLUMNS (attachment_id BIGINT UNSIGNED PATH '$')) AS listed
            LEFT JOIN visa_attachments AS f ON f.id = listed.attachment_id AND f.visa_request_id = r.id";
        $pending = "f.scan_status = 'pending_scan'";
        $active = $this->exceptionActive();
        $usable = $active ? "(f.scan_status = 'available' OR $pending)" : "f.scan_status = 'available'";
        $prepared = $active ? "(r.preparation_status = 'ready' OR EXISTS (SELECT 1 $listed WHERE f.removed_at IS NULL AND $pending))" : "r.preparation_status = 'ready'";
        $query->whereExists(fn (Builder $version) => $version->from('visa_request_versions as v')->whereColumn('v.visa_request_id', 'r.id')
            ->whereColumn('v.version_number', 'r.current_version')->whereRaw('JSON_LENGTH(v.attachment_ids_snapshot) BETWEEN 1 AND '.self::MAX_FILES)
            ->whereRaw("(SELECT COUNT(DISTINCT d.attachment_id) FROM JSON_TABLE(v.attachment_ids_snapshot, '$[*]' COLUMNS (attachment_id BIGINT UNSIGNED PATH '$')) AS d)
                = JSON_LENGTH(v.attachment_ids_snapshot)")
            ->whereRaw("NOT EXISTS (SELECT 1 $listed WHERE f.id IS NULL OR f.attachment_context <> 'approved' OR f.removed_at IS NOT NULL OR NOT $usable)")
            ->whereRaw($prepared));
    }
}
