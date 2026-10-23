<?php

namespace App\Visa;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Scoped private download of one visa file: a current VISA head of the request's department, or the employee who created the
 * request. Only a usable file under the shared VisaFileReadiness rule is served (scanned available, or released for testing on
 * Staging with the D-254 exception active); its bytes are read from the private disk and must still match size and SHA-256.
 */
final class VisaAttachmentDownloads
{
    public function __construct(
        private readonly HeadVisaAccess $heads,
        private readonly EmployeeVisaAccess $employees,
        private readonly VisaFileReadiness $readiness,
    ) {}

    /** @return array{name: string, mime: string, bytes: string, unscanned: bool} */
    public function read(Session $session, string $publicId, int $id): array
    {
        try {
            $file = $this->heads->asHead($session, fn (object $user): object => $this->file($user, $publicId, $id, false));
        } catch (AuthorizationException) {
            $file = $this->employees->asEmployee($session, fn (object $user): object => $this->file($user, $publicId, $id, true));
        }
        $path = Storage::disk(VisaPendingUploads::DISK)->path($file->storage_key);
        $bytes = is_file($path) && ! is_link($path) ? file_get_contents($path) : false;
        if ($bytes === false || strlen($bytes) !== (int) $file->size_bytes || ! hash_equals($file->sha256, hash('sha256', $bytes))) {
            throw new AuthorizationException(__('visa_files.unavailable'));
        }

        return ['name' => $file->safe_name, 'mime' => $file->mime_type, 'bytes' => $bytes, 'unscanned' => $file->scan_status !== 'available'];
    }

    private function file(object $user, string $publicId, int $id, bool $creatorOnly): object
    {
        $request = preg_match('/\AVIS-[0-9]{6,20}\z/', $publicId) === 1
            ? DB::connection('mariadb')->table('visa_requests')->where('public_id', $publicId)->first(['id', 'department_id', 'creator_user_id'])
            : null;
        if ($request === null || (int) $request->department_id !== (int) $user->current_department_id
            || ($creatorOnly && (int) $request->creator_user_id !== (int) $user->id)) {
            throw new AuthorizationException(__('visa_files.unavailable'));
        }
        $file = $this->readiness->files((int) $request->id, [$id], false)[$id] ?? null;
        if ($file === null || ! $this->readiness->usable($file)) {
            throw new AuthorizationException(__('visa_files.unavailable'));
        }

        return $file;
    }
}
