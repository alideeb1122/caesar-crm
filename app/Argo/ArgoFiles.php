<?php

namespace App\Argo;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The private argo_files disk: ticket attachments and the exact bytes of each sent message, under fresh server keys,
 * never served or linked directly. Every read checks the recorded size and SHA-256, so a download, a Sent copy or a retry
 * only ever uses the bytes that were stored first.
 */
final class ArgoFiles
{
    public const DISK = 'argo_files';

    /** Copies an inspected upload under a new key and proves the copy; returns the key. */
    public function stage(string $path, string $sha256): string
    {
        $key = bin2hex(random_bytes(32));
        try {
            $stream = fopen($path, 'rb');
            if ($stream === false) {
                throw new RuntimeException('An Argo attachment could not be read.');
            }
            try {
                Storage::disk(self::DISK)->writeStream($key, $stream);
            } finally {
                fclose($stream);
            }
            if (! hash_equals($sha256, (string) hash_file('sha256', $this->path($key)))) {
                throw new RuntimeException('A stored Argo attachment changed during upload.');
            }
        } catch (Throwable $error) {
            $this->discard($key);

            throw $error;
        }

        return $key;
    }

    /** @return array{key: string, sha256: string, size: int} the stored bytes */
    public function put(string $bytes): array
    {
        $key = bin2hex(random_bytes(32));
        try {
            Storage::disk(self::DISK)->put($key, $bytes);
        } catch (Throwable $error) {
            $this->discard($key);

            throw $error;
        }

        return ['key' => $key, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)];
    }

    public function path(string $key): string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1) {
            throw new RuntimeException('Not an Argo file key.');
        }

        return Storage::disk(self::DISK)->path($key);
    }

    /** The stored file's path once its size and SHA-256 match the record; anything else is refused. */
    public function verified(string $key, string $sha256, int $size): string
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        if (! is_file($path) || is_link($path) || filesize($path) !== $size || ! hash_equals($sha256, (string) hash_file('sha256', $path))) {
            throw new RuntimeException('An Argo file does not match its record.');
        }

        return $path;
    }

    /** Removes one key no record needs any more; a cleanup failure is reported, never thrown over the original outcome. */
    public function discard(string $key): void
    {
        try {
            $disk = Storage::disk(self::DISK);
            if (preg_match('/\A[0-9a-f]{64}\z/', $key) === 1 && $disk->exists($key)) {
                $disk->delete($key);
            }
        } catch (Throwable $cleanup) {
            report($cleanup);
        }
    }
}
