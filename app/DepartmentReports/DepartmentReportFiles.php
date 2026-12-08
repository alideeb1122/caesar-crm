<?php

namespace App\DepartmentReports;

use RuntimeException;

/**
 * The one private directory of sent department report files, after AttendanceExportFiles: outside the served storage root
 * and the public disk, never a URL or a caller-chosen name. A file is created exclusively under a fresh random key, written
 * once by its renderer and then only read: each read checks the stored size and SHA-256, so the Owner, the writer and every
 * mail retry get exactly the bytes that were sent first. discard() removes one owned file and nothing else (a file that
 * lost a race before it was recorded).
 */
final class DepartmentReportFiles
{
    public const EXTENSIONS = ['docx', 'xlsx'];

    private const DIRECTORY = 'department-daily-reports-private';

    private const SCRATCH = 'scratch';

    public function directory(): string
    {
        $storage = realpath(storage_path('app'));
        if ($storage === false) {
            throw new RuntimeException('The application storage directory is missing.');
        }
        $directory = $storage.DIRECTORY_SEPARATOR.self::DIRECTORY;
        $this->ensure($directory);

        return $directory;
    }

    /** The OpenSpout scratch directory inside the private directory. */
    public function scratch(): string
    {
        $scratch = $this->directory().DIRECTORY_SEPARATOR.self::SCRATCH;
        $this->ensure($scratch);

        return $scratch;
    }

    /** @return array{key: string, path: string} a new empty file of this type, never replacing an existing one */
    public function reserve(string $extension): array
    {
        $key = bin2hex(random_bytes(16));
        $path = $this->path($key, $extension);
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('A department report file could not be reserved.');
        }
        fclose($handle);
        if (! @chmod($path, 0600) && DIRECTORY_SEPARATOR === '/') {
            unlink($path);
            throw new RuntimeException('A department report file could not be made private.');
        }

        return ['key' => $key, 'path' => $path];
    }

    public function path(string $key, string $extension): string
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $key) !== 1 || ! in_array($extension, self::EXTENSIONS, true)) {
            throw new RuntimeException('Not a department report file key.');
        }

        return $this->directory().DIRECTORY_SEPARATOR.$key.'.'.$extension;
    }

    /** @return array{sha256: string, size: int} of a finished file */
    public function fingerprint(string $path): array
    {
        clearstatcache(true, $path);
        $size = is_file($path) && ! is_link($path) ? filesize($path) : false;
        $hash = $size === false ? false : hash_file('sha256', $path);
        if ($size === false || $size === 0 || ! is_string($hash)) {
            throw new RuntimeException('A department report file is missing or empty.');
        }

        return ['sha256' => $hash, 'size' => $size];
    }

    /** The stored file's path once its size and SHA-256 match the record; anything else is refused. */
    public function verified(string $key, string $extension, string $sha256, int $size): string
    {
        $path = $this->path($key, $extension);
        $actual = $this->fingerprint($path);
        if ($actual['size'] !== $size || ! hash_equals($sha256, $actual['sha256'])) {
            throw new RuntimeException('A department report file does not match its record.');
        }

        return $path;
    }

    public function discard(string $path): void
    {
        clearstatcache(true, $path);
        if (! file_exists($path)) {
            return;
        }
        $name = basename($path);
        if (preg_match('/\A[0-9a-f]{32}\.(docx|xlsx)\z/', $name) !== 1 || $path !== $this->directory().DIRECTORY_SEPARATOR.$name || is_link($path) || ! unlink($path)) {
            throw new RuntimeException('A department report file could not be removed.');
        }
    }

    private function ensure(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException('A department report directory must not be a link.');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0700) && ! is_dir($directory)) {
            throw new RuntimeException('A department report directory could not be created.');
        }
        if (DIRECTORY_SEPARATOR === '/' && (fileperms($directory) & 0777) !== 0700 && ! chmod($directory, 0700)) {
            throw new RuntimeException('A department report directory could not be made private.');
        }
    }
}
