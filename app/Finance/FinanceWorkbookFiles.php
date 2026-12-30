<?php

namespace App\Finance;

use RuntimeException;

/**
 * FIN-V5-29: the one private directory of Finance workbook contents, after DepartmentReportFiles: outside the served storage
 * root and the public disk, never a URL or a caller-chosen name. Each file is created exclusively under a fresh random key
 * and written once; a save writes a new file and the row then points to it, so a reader never sees a half-written workbook.
 * Every read checks the recorded size and SHA-256. discard() removes one file of this directory and nothing else.
 */
final class FinanceWorkbookFiles
{
    private const DIRECTORY = 'finance-workbooks-private';

    /** @return array{key: string, sha256: string, size: int} a new private file holding $contents */
    public function write(string $contents): array
    {
        if ($contents === '') {
            throw new RuntimeException('A Finance workbook file cannot be empty.');
        }
        $key = bin2hex(random_bytes(16));
        $path = $this->path($key);
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('A Finance workbook file could not be reserved.');
        }
        try {
            if (! @chmod($path, 0600) && DIRECTORY_SEPARATOR === '/') {
                throw new RuntimeException('A Finance workbook file could not be made private.');
            }
            if (fwrite($handle, $contents) !== strlen($contents) || ! fflush($handle)) {
                throw new RuntimeException('A Finance workbook file could not be written.');
            }
        } catch (RuntimeException $error) {
            fclose($handle);
            @unlink($path);
            throw $error;
        }
        fclose($handle);

        return ['key' => $key, 'sha256' => hash('sha256', $contents), 'size' => strlen($contents)];
    }

    /** The stored contents once their size and SHA-256 match the record; anything else is refused. */
    public function read(string $key, string $sha256, int $size): string
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        $contents = is_file($path) && ! is_link($path) ? file_get_contents($path) : false;
        if (! is_string($contents) || strlen($contents) !== $size || ! hash_equals($sha256, hash('sha256', $contents))) {
            throw new RuntimeException('A Finance workbook file does not match its record.');
        }

        return $contents;
    }

    public function discard(string $key): void
    {
        $path = $this->path($key);
        clearstatcache(true, $path);
        if (! file_exists($path)) {
            return;
        }
        if (is_link($path) || ! unlink($path)) {
            throw new RuntimeException('A Finance workbook file could not be removed.');
        }
    }

    private function path(string $key): string
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $key) !== 1) {
            throw new RuntimeException('Not a Finance workbook file key.');
        }

        return $this->directory().DIRECTORY_SEPARATOR.$key.'.json';
    }

    private function directory(): string
    {
        $storage = realpath(storage_path('app'));
        if ($storage === false) {
            throw new RuntimeException('The application storage directory is missing.');
        }
        $directory = $storage.DIRECTORY_SEPARATOR.self::DIRECTORY;
        if (is_link($directory)) {
            throw new RuntimeException('The Finance workbook directory must not be a link.');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0700) && ! is_dir($directory)) {
            throw new RuntimeException('The Finance workbook directory could not be created.');
        }
        if (DIRECTORY_SEPARATOR === '/' && (fileperms($directory) & 0777) !== 0700 && ! chmod($directory, 0700)) {
            throw new RuntimeException('The Finance workbook directory could not be made private.');
        }

        return $directory;
    }
}
