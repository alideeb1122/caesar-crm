<?php

namespace App\Visa;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * D-254: a current VISA head of the request's department explicitly releases listed unscanned test files of one request on
 * Staging. Each file must be pending_scan, not removed, and its private bytes must still hash to the recorded SHA-256; the
 * release records that hash. S13 keeps this endpoint and historical rows for compatibility only: readiness no longer depends
 * on a release and no screen offers the action. Nothing is marked scanned or available. Every post re-checks
 * the bytes; an already released file with intact bytes changes nothing, so a repeated post is safe without a command key.
 */
final class VisaTestRelease
{
    public function __construct(private readonly HeadVisaAccess $heads, private readonly VisaFileReadiness $readiness) {}

    /**
     * @return array{public_id: string, released: list<int>}
     */
    public function release(Session $session, string $publicId, mixed $ids): array
    {
        $this->heads->asHead($session, static fn (): null => null);
        if (! $this->readiness->exceptionActive()) {
            throw ValidationException::withMessages(['release' => [__('visa_files.release_unavailable')]]);
        }
        if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > VisaFileReadiness::MAX_FILES) {
            throw ValidationException::withMessages(['release' => [__('visa_files.release_invalid')]]);
        }
        $ids = array_map(fn (mixed $id): int => is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 ? (int) $id
            : (is_int($id) && $id > 0 ? $id : throw ValidationException::withMessages(['release' => [__('visa_files.release_invalid')]])), $ids);
        $ids = array_values(array_unique($ids));

        return $this->heads->asHead($session, function (object $user) use ($publicId, $ids): array {
            // Fresh again inside the transaction: a flag or environment change between the two checks refuses the release.
            if (! $this->readiness->exceptionActive()) {
                throw ValidationException::withMessages(['release' => [__('visa_files.release_unavailable')]]);
            }
            $database = DB::connection('mariadb');
            $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) === 1
                ? $database->table('visa_requests')->where('public_id', $publicId)->lockForUpdate()->first(['id', 'public_id', 'department_id'])
                : null;
            if ($request === null || (int) $request->department_id !== (int) $user->current_department_id) {
                throw new AuthorizationException(__('visa_entry.not_found'));
            }
            $rows = $database->table('visa_attachments as a')->leftJoin('visa_attachment_test_releases as t', 't.visa_attachment_id', '=', 'a.id')
                ->where('a.visa_request_id', $request->id)->whereIn('a.id', $ids)->lockForUpdate()
                ->get(['a.id', 'a.scan_status', 'a.removed_at', 'a.storage_key', 'a.size_bytes', 'a.sha256', 't.id as release_id'])->keyBy('id');
            $disk = Storage::disk(VisaPendingUploads::DISK);
            $released = [];
            foreach ($ids as $id) {
                $file = $rows[$id] ?? null;
                if ($file === null || $file->scan_status !== 'pending_scan' || $file->removed_at !== null) {
                    throw ValidationException::withMessages(['release' => [__('visa_files.release_ineligible')]]);
                }
                // The private bytes are checked on every post, also for an already released file: changed bytes are refused.
                $path = $disk->path($file->storage_key);
                if (! is_file($path) || filesize($path) !== (int) $file->size_bytes || ! hash_equals($file->sha256, (string) hash_file('sha256', $path))) {
                    throw ValidationException::withMessages(['release' => [__('visa_files.release_bytes')]]);
                }
                if ($file->release_id === null) {
                    $released[] = $id;
                }
            }
            if ($released === []) {
                return ['public_id' => $request->public_id, 'released' => []];
            }
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            foreach ($released as $id) {
                $database->table('visa_attachment_test_releases')->insert([
                    'visa_attachment_id' => $id, 'visa_request_id' => $request->id, 'sha256_snapshot' => $rows[$id]->sha256,
                    'released_by_user_id' => $user->id, 'released_at' => $now,
                ]);
            }
            $database->table('audit_events')->insert([
                'event_type' => 'visa_attachment.test_released', 'actor_user_id' => $user->id, 'actor_role_id' => $user->current_role_id,
                'actor_department_id' => $user->current_department_id, 'subject_type' => 'visa_request', 'subject_id' => $request->id,
                'department_id' => $request->department_id,
                'after_json' => json_encode(['public_id' => $request->public_id, 'attachment_ids' => $released, 'unscanned' => true,
                    'environment' => 'staging'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'result' => 'success', 'occurred_at' => $now,
            ]);

            return ['public_id' => $request->public_id, 'released' => $released];
        });
    }
}
