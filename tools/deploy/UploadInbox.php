<?php

declare(strict_types=1);

require_once __DIR__.'/BundleReceiver.php';

/** Serializes the fixed transport inbox, including recovery after a dead receiver. */
final class UploadInbox
{
    public function receive($input, string $directory, string $sha256): void
    {
        $this->privateDirectory($directory);
        $lockPath = $directory.'/upload.lock';
        $this->regularFile($lockPath);
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open protected upload lock.');
        }
        try {
            if (! chmod($lockPath, 0600)) {
                throw new RuntimeException('Cannot protect upload lock.');
            }
            $this->regularFile($lockPath);
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another upload is active; no files changed.');
            }
            $this->receiveLocked($input, $directory, $sha256);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function receiveLocked($input, string $directory, string $sha256): void
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new RuntimeException('Invalid bundle SHA256.');
        }
        $inbox = $directory.'/inbox';
        $this->privateDirectory($inbox);
        if (file_exists($inbox.'/bundle.zip') || is_link($inbox.'/bundle.zip')) {
            throw new RuntimeException('Verified inbox occupied; no overwrite or stale cleanup performed.');
        }
        $this->removeStalePartial($inbox.'/bundle.part');
        (new BundleReceiver)->receive($input, $inbox, $sha256, hrtime(true) / 1e9 + BundleReceiver::TIMEOUT_SECONDS);
    }

    private function removeStalePartial(string $path): void
    {
        $this->regularFile($path);
        if (file_exists($path) && ! unlink($path)) {
            throw new RuntimeException('Cannot recover previous partial upload.');
        }
    }

    private function privateDirectory(string $path): void
    {
        if (is_link($path) || (! file_exists($path) && ! mkdir($path, 0700))) {
            throw new RuntimeException('Private upload directory unavailable.');
        }
        clearstatcache(true, $path);
        if (! is_dir($path) || str_replace('\\', '/', (string) realpath($path)) !== $path) {
            throw new RuntimeException('Upload directory must be canonical.');
        }
        if (PHP_OS_FAMILY === 'Linux' && (fileowner($path) !== posix_geteuid() || (fileperms($path) & 0777) !== 0700)) {
            throw new RuntimeException('Unsafe upload directory owner or permissions.');
        }
    }

    private function regularFile(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Upload symlink refused.');
        }
        if (! file_exists($path)) {
            return;
        }
        $stat = lstat($path);
        if ($stat === false || ! is_file($path) || $stat['nlink'] !== 1) {
            throw new RuntimeException('Upload special or hard-linked file refused.');
        }
        if (PHP_OS_FAMILY === 'Linux' && ($stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0777) !== 0600)) {
            throw new RuntimeException('Unsafe upload file owner or permissions.');
        }
    }
}
