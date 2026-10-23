<?php

namespace App\Visa;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The file set of an entry-correction or change candidate: files kept from the anchor (the approved base version, or the
 * previous proposal of the same change request) plus newly uploaded files. New bytes are inspected and staged like creation
 * (VisaPendingUploads) and recorded as proposed pending_scan rows; they become approved only when a head accepts the
 * candidate (publish). Keep IDs come from the user, so they are accepted only when the server-side anchor lists them and
 * the file is still present and not quarantined. The canonical form carries the ordered metadata of the new files, so an
 * idempotency key replays only the same keep list and the same bytes in the same order.
 */
final class VisaFileCandidate
{
    public const FIELD = 'attachments';

    public function __construct(private readonly VisaPendingUploads $uploads) {}

    /**
     * Inspects the posted files without storing anything and normalizes the keep list.
     *
     * @return array{keep: list<int>, files: list<array>}
     */
    public function input(mixed $keep, mixed $uploads): array
    {
        if (! is_array($keep) || ! array_is_list($keep)) {
            throw ValidationException::withMessages([self::FIELD => [__('visa_files.keep_invalid')]]);
        }
        $ids = [];
        foreach ($keep as $id) {
            $ids[] = match (true) {
                is_int($id) && $id > 0 => $id,
                is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 => (int) $id,
                default => throw ValidationException::withMessages([self::FIELD => [__('visa_files.keep_invalid')]]),
            };
        }
        $files = $uploads === null || $uploads === [] ? [] : $this->uploads->inspect($uploads);
        $count = count(array_unique($ids)) + count($files);
        if (count($ids) !== count(array_unique($ids)) || $count < 1 || $count > VisaFileReadiness::MAX_FILES) {
            throw ValidationException::withMessages([self::FIELD => [__('visa_request.files_count', ['max' => VisaFileReadiness::MAX_FILES])]]);
        }

        return ['keep' => $ids, 'files' => $files];
    }

    /** What the command hash covers: keep IDs in order and each new file's name, type, size and SHA-256 in order. */
    public function canonical(array $input): array
    {
        return ['keep' => $input['keep'], 'new' => array_map(fn (array $file): array => [
            $file['original_name'], $file['mime_type'], $file['size_bytes'], $file['sha256'],
        ], $input['files'])];
    }

    /**
     * Stages the new bytes, runs $command($candidate) with the input plus its staged storage keys and removes the staged copies
     * when nothing references them afterwards:
     * on a replay (the original command already holds its own files) or on a failure that left no row with these keys.
     * When the database cannot be asked, the bytes are kept rather than risk deleting committed files.
     *
     * @param  Closure(array{keep: list<int>, files: list<array>, keys: list<string>}): array  $command
     */
    public function staged(array $input, Closure $command): array
    {
        $keys = $input['files'] === [] ? [] : $this->uploads->stage($input['files']);
        try {
            $result = $command($input + ['keys' => $keys]);
        } catch (Throwable $error) {
            if ($keys !== []) {
                try {
                    $stored = DB::connection('mariadb')->table('visa_attachments')->whereIn('storage_key', $keys)->exists();
                } catch (Throwable $lookup) {
                    report($lookup);
                    throw $error;
                }
                if (! $stored) {
                    $this->uploads->discardAfterFailure($keys, $error);
                }
            }
            throw $error;
        }
        if ($result['replayed'] && $keys !== []) {
            $this->uploads->discard($keys);
        }

        return $result;
    }

    /**
     * Inside the command transaction: checks the keep list against the anchor and inserts the new proposed rows.
     * Returns the candidate's ordered file IDs: kept first in the given order, then the new ones.
     *
     * @param  list<int>  $anchor  the server-side file list the candidate starts from
     * @param  array{keep: list<int>, files: list<array>, keys: list<string>}  $candidate  from staged(), one key per new file
     * @return list<int>
     */
    public function store(object $user, object $request, array $anchor, array $candidate): array
    {
        $database = DB::connection('mariadb');
        if ($candidate['keep'] !== []) {
            $rows = $database->table('visa_attachments')->where('visa_request_id', $request->id)->whereIn('id', $candidate['keep'])
                ->sharedLock()->get(['id', 'scan_status', 'removed_at'])->keyBy('id');
            foreach ($candidate['keep'] as $id) {
                $row = $rows[$id] ?? null;
                if (! in_array($id, $anchor, true) || $row === null || $row->removed_at !== null || ! in_array($row->scan_status, ['pending_scan', 'available'], true)) {
                    throw ValidationException::withMessages([self::FIELD => [__('visa_files.keep_unavailable')]]);
                }
            }
        }
        $ids = $candidate['keep'];
        foreach ($candidate['files'] as $index => $file) {
            $ids[] = (int) $database->table('visa_attachments')->insertGetId([
                'visa_request_id' => $request->id, 'attachment_context' => 'proposed', 'storage_key' => $candidate['keys'][$index],
                'original_name' => $file['original_name'], 'safe_name' => $file['safe_name'], 'mime_type' => $file['mime_type'],
                'size_bytes' => $file['size_bytes'], 'sha256' => $file['sha256'], 'scan_status' => 'pending_scan', 'uploaded_by_user_id' => $user->id,
                'scanned_at' => null, 'available_at' => null, 'removed_at' => null, 'removed_by_user_id' => null,
            ]);
        }

        return $ids;
    }

    /** Inside the accepting transaction: the accepted candidate's proposed files become approved files of the request. */
    public function publish(object $request, array $ids): void
    {
        DB::connection('mariadb')->table('visa_attachments')->where('visa_request_id', $request->id)->whereIn('id', $ids)
            ->where('attachment_context', 'proposed')->update(['attachment_context' => 'approved']);
    }
}
