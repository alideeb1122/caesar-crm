<?php

namespace App\Attendance\Exports;

use RuntimeException;

/**
 * The one private directory of transient attendance export files: never a public disk, never a URL, never a caller-chosen
 * name or path. Every file gets a fresh random name reserved exclusively (an existing file is never reused or overwritten),
 * and only such a name directly inside the directory is accepted back. Directories are 0700 and files 0600 where the OS
 * honours POSIX modes. discard() removes one exact owned file and nothing else.
 */
final class AttendanceExportFiles
{
    private const EXTENSIONS = ['jsonl', 'pdf', 'xlsx'];

    /** The library scratch directory (mPDF font cache and OpenSpout temporary parts) inside the private directory. */
    private const SCRATCH = 'scratch';

    /** Outside the served default local root (storage/app/private) and the public disk, like the visa and ticket roots. */
    private const DIRECTORY = 'attendance-export-private';

    public function directory(): string
    {
        $storage = realpath(storage_path('app'));
        if ($storage === false) {
            throw new RuntimeException('The application storage directory is missing.');
        }
        $directory = $storage.DIRECTORY_SEPARATOR.self::DIRECTORY;
        $this->ensure($directory);
        if (realpath($directory) !== $directory) {
            throw new RuntimeException('The attendance export directory is not the private storage directory.');
        }

        return $directory;
    }

    public function scratch(): string
    {
        $scratch = $this->directory().DIRECTORY_SEPARATOR.self::SCRATCH;
        $this->ensure($scratch);

        return $scratch;
    }

    /** A new empty file of this type, created exclusively; it never replaces an existing file. */
    public function reserve(string $extension): string
    {
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new RuntimeException('Unknown attendance export file type.');
        }
        $path = $this->directory().DIRECTORY_SEPARATOR.bin2hex(random_bytes(16)).'.'.$extension;
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('An attendance export file could not be reserved.');
        }
        fclose($handle);
        try {
            $this->seal($path);
        } catch (RuntimeException $error) {
            unlink($path);
            throw $error;
        }

        return $path;
    }

    /** Re-asserts 0600 on an owned file once a library has written it (they reopen the reserved file, never replace it). */
    public function seal(string $path): void
    {
        $this->owned($path, pathinfo($path, PATHINFO_EXTENSION));
        if (! @chmod($path, 0600) && DIRECTORY_SEPARATOR === '/') {
            throw new RuntimeException('An attendance export file could not be made private.');
        }
    }

    /** The path itself when it is a regular, non-linked export file of this type directly inside the directory. */
    public function owned(string $path, string $extension): string
    {
        $name = basename($path);
        if (preg_match('/\A[0-9a-f]{32}\.'.preg_quote($extension, '/').'\z/', $name) !== 1
            || ! in_array($extension, self::EXTENSIONS, true) || $path !== $this->directory().DIRECTORY_SEPARATOR.$name
            || is_link($path) || ! is_file($path)) {
            throw new RuntimeException('Not an attendance export file.');
        }

        return $path;
    }

    /** Removes this one export file if it is still there; anything else is refused, never searched or swept. */
    public function discard(string $path): void
    {
        clearstatcache(true, $path);
        if (! file_exists($path) && ! is_link($path)) {
            return;
        }
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $this->owned($path, $extension);
        if (! unlink($path)) {
            throw new RuntimeException('An attendance export file could not be removed.');
        }
    }

    private function ensure(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException('An attendance export directory must not be a link.');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0700) && ! is_dir($directory)) {
            throw new RuntimeException('An attendance export directory could not be created.');
        }
        if (DIRECTORY_SEPARATOR === '/' && (fileperms($directory) & 0777) !== 0700 && ! chmod($directory, 0700)) {
            throw new RuntimeException('An attendance export directory could not be made private.');
        }
    }
}
