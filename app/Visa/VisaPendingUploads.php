<?php

namespace App\Visa;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Pending-only private intake (D-147/D-163/D-249). Bytes are checked by content, staged on the private
 * visa_attachments disk under server-generated keys and recorded as pending_scan by the caller.
 * Nothing here marks a file clean or available; that belongs to the future real scanner integration.
 */
final class VisaPendingUploads
{
    public const DISK = 'visa_attachments';

    public const MAX_FILES = 10;

    public const MAX_BYTES = 10485760;

    /** Content MIME type => accepted client extensions; the first is used for the safe name. */
    private const TYPES = [
        'image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp'], 'application/pdf' => ['pdf'],
    ];

    private const IMAGE_TYPES = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];

    public function __construct(private readonly CatalogNames $names) {}

    /**
     * Validates the submitted files in order without storing anything.
     *
     * @return list<array{path: string, original_name: string, safe_name: string, mime_type: string, size_bytes: int, sha256: string}>
     */
    public function inspect(mixed $files): array
    {
        if (! is_array($files) || ! array_is_list($files) || $files === [] || count($files) > self::MAX_FILES) {
            throw ValidationException::withMessages(['attachments' => [__('visa_request.files_count', ['max' => self::MAX_FILES])]]);
        }
        $errors = [];
        $inspected = [];
        foreach ($files as $index => $file) {
            $field = "attachments.$index";
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                $errors[$field][] = __('visa_request.file_invalid');

                continue;
            }
            $path = $file->getRealPath();
            $size = $path === false ? false : filesize($path);
            if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
                $errors[$field][] = __('visa_request.file_size');

                continue;
            }
            $name = $this->originalName($file->getClientOriginalName());
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
            $extension = strtolower(pathinfo($name ?? '', PATHINFO_EXTENSION));
            if ($name === null || ! is_string($mime) || ! isset(self::TYPES[$mime]) || ! in_array($extension, self::TYPES[$mime], true)
                || ! $this->contentMatches($path, $mime)) {
                $errors[$field][] = __('visa_request.file_type');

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
     * Copies inspected files to the private disk; returns storage keys in the same order.
     * On failure the keys written by this call are removed before the original error propagates.
     *
     * @return list<string>
     */
    public function stage(array $inspected): array
    {
        $disk = Storage::disk(self::DISK);
        $keys = [];
        try {
            foreach ($inspected as $file) {
                $key = bin2hex(random_bytes(32));
                $keys[] = $key;
                $stream = fopen($file['path'], 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Uploaded file could not be read for staging.');
                }
                try {
                    $disk->writeStream($key, $stream);
                } finally {
                    fclose($stream);
                }
                if (hash_file('sha256', $disk->path($key)) !== $file['sha256']) {
                    throw new RuntimeException('Staged file content changed during upload.');
                }
            }
        } catch (Throwable $error) {
            $this->discardAfterFailure($keys, $error);
        }

        return $keys;
    }

    /** Removes only the given keys created by this intake; missing files are already gone. */
    public function discard(array $keys): void
    {
        $disk = Storage::disk(self::DISK);
        foreach ($keys as $key) {
            if (! is_string($key) || preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
                throw new RuntimeException('Refusing to discard a key not produced by visa intake.');
            }
            if ($disk->exists($key)) {
                $disk->delete($key);
            }
        }
    }

    /** Cleanup after a failure never replaces the original error; a cleanup failure is reported separately. */
    public function discardAfterFailure(array $keys, Throwable $original): never
    {
        try {
            $this->discard($keys);
        } catch (Throwable $cleanup) {
            report($cleanup);
        }

        throw $original;
    }

    private function originalName(string $name): ?string
    {
        $base = basename(str_replace('\\', '/', $name));
        if (! $this->names->isSafe($base)) {
            return null;
        }
        $clean = $this->names->display($base);

        return $clean === '' || mb_strlen($clean, 'UTF-8') > 255 ? null : $clean;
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
