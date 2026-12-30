<?php

namespace App\Reservations;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Normalizer;
use RuntimeException;
use Throwable;

/**
 * Pending-only private intake for air ticket files. Bytes are checked by content type (finfo, extension, image shape or
 * PDF header) on the server before anything is stored, staged under server-generated keys on the private reservation_attachments
 * disk or, while RES-B2-30 is enabled, the private B2 bucket, and recorded as pending_scan with that backend by the caller. None
 * of these checks is a malware scan, and nothing here marks a file clean or available.
 */
final class TicketPendingUploads
{
    public const DISK = 'reservation_attachments';

    public const MAX_FILES = 10;

    public const MAX_BYTES = 10485760;

    /** Content MIME type => accepted client extensions; the first is used for the safe name. */
    private const TYPES = [
        'image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp'], 'application/pdf' => ['pdf'],
    ];

    private const IMAGE_TYPES = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];

    /** Control, format, private-use, unassigned and line/paragraph separator characters are refused in a file name. */
    private const UNSAFE_NAME = '/[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}]/u';

    public function __construct(private readonly ReservationAttachmentStore $store, private readonly ReservationStorageHealth $health) {}

    /**
     * Validates the submitted files in order without storing anything.
     *
     * @return list<array{path: string, original_name: string, safe_name: string, mime_type: string, size_bytes: int, sha256: string}>
     */
    public function inspect(mixed $files): array
    {
        if (! is_array($files) || ! array_is_list($files) || $files === [] || count($files) > self::MAX_FILES) {
            throw ValidationException::withMessages(['attachments' => [__('reservation_ticket.files_count', ['max' => self::MAX_FILES])]]);
        }
        $errors = [];
        $inspected = [];
        foreach ($files as $index => $file) {
            $field = "attachments.$index";
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                $errors[$field][] = __('reservation_ticket.file_invalid');

                continue;
            }
            $path = $file->getRealPath();
            $size = $path === false ? false : filesize($path);
            if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
                $errors[$field][] = __('reservation_ticket.file_size');

                continue;
            }
            $name = $this->originalName($file->getClientOriginalName());
            if ($name === null) {
                $errors[$field][] = __('reservation_ticket.file_name');

                continue;
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
            $extension = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION), 'UTF-8');
            if (! is_string($mime) || ! isset(self::TYPES[$mime]) || ! in_array($extension, self::TYPES[$mime], true) || ! $this->contentMatches($path, $mime)) {
                $errors[$field][] = __('reservation_ticket.file_type');

                continue;
            }
            $inspected[] = [
                'path' => $path, 'original_name' => $name, 'safe_name' => $this->safeName($name, self::TYPES[$mime][0], $index + 1),
                'mime_type' => $mime, 'size_bytes' => $size, 'sha256' => hash_file('sha256', $path),
            ];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $inspected;
    }

    /**
     * Optional intake for ground transport (D-054: 0-10 files): only null or an empty list means no files; anything else goes
     * through the same 1-10 inspection, so ticket intake is never weakened.
     *
     * @return list<array{path: string, original_name: string, safe_name: string, mime_type: string, size_bytes: int, sha256: string}>
     */
    public function inspectOptional(mixed $files): array
    {
        return $files === null || $files === [] ? [] : $this->inspect($files);
    }

    /**
     * Stores inspected files and proves each copy (ReservationAttachmentStore::write). The caller records storage_backend on every
     * row of the command and sets offload_pending_at when storage_offload is true; keys keep the input order.
     * - B2 off: the private local disk, exactly as before; a failure propagates.
     * - B2 on (RES-B2-30): the local disk first when the fallback has room, marked for the background offload, so the employee
     *   never waits on or sees B2. Otherwise, or when the local write fails, B2 directly if its circuit is closed and the bucket
     *   not full. When neither works nothing is kept and a validation error asks to try again; the form keeps its draft.
     *
     * @return array{storage_backend: string, storage_offload: bool, storage_keys: list<string>}
     */
    public function stage(array $inspected): array
    {
        if ($inspected === [] || ! $this->health->enabled()) {
            return ['storage_backend' => ReservationAttachmentStore::LOCAL, 'storage_offload' => false,
                'storage_keys' => $inspected === [] ? [] : $this->write($inspected, ReservationAttachmentStore::LOCAL)];
        }
        if ($this->health->localHasRoom(array_sum(array_column($inspected, 'size_bytes')))) {
            try {
                return ['storage_backend' => ReservationAttachmentStore::LOCAL, 'storage_offload' => true, 'storage_keys' => $this->write($inspected, ReservationAttachmentStore::LOCAL)];
            } catch (Throwable $error) {
                Log::warning('reservation_attachment_local_fallback_failed', ['exception' => $error::class]);
            }
        }
        if ($this->health->writable()) {
            try {
                return ['storage_backend' => ReservationAttachmentStore::B2, 'storage_offload' => false, 'storage_keys' => $this->write($inspected, ReservationAttachmentStore::B2)];
            } catch (Throwable $error) {
                Log::warning('reservation_attachment_remote_write_failed', ['exception' => $error::class]);
                $this->health->recordFailure();
            }
        }
        throw ValidationException::withMessages(['attachments' => [__('reservation_storage.retry')]]);
    }

    /**
     * @return list<string>
     */
    private function write(array $inspected, string $backend): array
    {
        $keys = [];
        try {
            foreach ($inspected as $file) {
                $key = bin2hex(random_bytes(32));
                $keys[] = $key;
                $this->store->write($backend, $key, $file['path'], $file['sha256'], $file['mime_type']);
            }
        } catch (Throwable $error) {
            $this->discardAfterFailure($keys, $backend, $error);
        }

        return $keys;
    }

    /** Removes only the given keys created by this intake from their backend; missing files are already gone. */
    public function discard(array $keys, string $backend): void
    {
        foreach ($keys as $key) {
            if (! is_string($key) || preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
                throw new RuntimeException('Refusing to discard a key not produced by ticket intake.');
            }
        }
        foreach ($keys as $key) {
            $this->store->remove($backend, $key);
        }
    }

    /**
     * Cleanup after a failure never replaces the original error. A cleanup failure is logged by exception class only,
     * since its message and trace may contain private storage paths.
     */
    public function discardAfterFailure(array $keys, string $backend, Throwable $original): never
    {
        try {
            $this->discard($keys, $backend);
        } catch (Throwable $cleanup) {
            Log::warning('reservation_ticket_upload_cleanup_failed', ['exception' => $cleanup::class]);
        }

        throw $original;
    }

    /**
     * The client name as a single NFC display name: path separators, dot-only names and unsafe characters are refused
     * rather than stripped, spaces are collapsed, and at most 255 characters remain.
     */
    private function originalName(string $name): ?string
    {
        if (! mb_check_encoding($name, 'UTF-8') || str_contains($name, '/') || str_contains($name, '\\') || preg_match(self::UNSAFE_NAME, $name) !== 0) {
            return null;
        }
        $normalized = Normalizer::normalize($name, Normalizer::FORM_C);
        if (! is_string($normalized)) {
            return null;
        }
        $clean = trim(preg_replace('/[ \p{Zs}]+/u', ' ', $normalized), ' ');
        if ($clean === '' || trim($clean, '.') === '' || mb_strlen($clean, 'UTF-8') > 255) {
            return null;
        }

        return $clean;
    }

    /** Letters, digits, dot, dash and underscore only, with the canonical extension of the detected type. */
    private function safeName(string $name, string $extension, int $position): string
    {
        $stem = preg_replace('/[^\p{L}\p{N}._-]+/u', '_', pathinfo($name, PATHINFO_FILENAME));
        $stem = mb_substr(trim($stem, '._-'), 0, 200, 'UTF-8');

        return ($stem === '' ? 'attachment-'.$position : $stem).'.'.$extension;
    }

    private function contentMatches(string $path, string $mime): bool
    {
        if ($mime === 'application/pdf') {
            $handle = fopen($path, 'rb');
            $head = $handle === false ? false : fread($handle, 5);
            if ($handle !== false) {
                fclose($handle);
            }

            return $head === '%PDF-';
        }
        $image = @getimagesize($path);

        return is_array($image) && $image[2] === self::IMAGE_TYPES[$mime] && $image[0] > 0 && $image[1] > 0;
    }
}
