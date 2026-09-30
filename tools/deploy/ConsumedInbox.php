<?php

declare(strict_types=1);

require_once __DIR__.'/ReceivedBundlePreflight.php';

/** Local-only transition from a verified upload to a recoverable private candidate. */
final class ConsumedInbox
{
    public function consume(string $directory, string $privateRoot, string $approvedSha256): string
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $approvedSha256) !== 1) {
            throw new RuntimeException('Invalid approved bundle SHA256.');
        }
        $this->privateDirectory($directory);
        $inbox = $directory.'/inbox';
        $this->privateDirectory($inbox);
        $this->privateDirectory($privateRoot);
        $lockPath = $directory.'/upload.lock';
        $this->privateFile($lockPath);
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open protected upload lock.');
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another upload is active; no files changed.');
            }

            return $this->consumeLocked($inbox, $privateRoot, $approvedSha256);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function consumeLocked(string $inbox, string $privateRoot, string $approvedSha256): string
    {
        foreach (new DirectoryIterator($privateRoot) as $entry) {
            $name = $entry->getFilename();
            if (str_starts_with($name, 'copy-') || str_starts_with($name, 'incomplete-')) {
                throw new RuntimeException('Private preflight residue requires inspection.');
            }
            if (str_starts_with($name, 'candidate-')) {
                $identifier = substr($name, strlen('candidate-'));
                $this->pairIdentifier($identifier);
                $this->privateDirectory($privateRoot.'/'.$name);
                $this->privateFile($privateRoot.'/received-'.$identifier.'.zip');
            }
            if (str_starts_with($name, 'received-')) {
                if (preg_match('/\Areceived-([a-f0-9]{32})\.zip\z/D', $name, $matches) !== 1) {
                    throw new RuntimeException('Incomplete or malformed private candidate pair requires inspection.');
                }
                $identifier = $matches[1];
                $this->privateFile($privateRoot.'/'.$name);
                $this->privateDirectory($privateRoot.'/candidate-'.$identifier);
            }
        }
        $inboxStat = lstat($inbox);
        $rootStat = lstat($privateRoot);
        if ($inboxStat === false || $rootStat === false || $inboxStat['dev'] !== $rootStat['dev']) {
            throw new RuntimeException('Inbox and candidate root must share a filesystem.');
        }

        $source = $inbox.'/bundle.zip';
        $before = $this->privateFile($source);
        $candidate = (new ReceivedBundlePreflight)->extract($inbox, $privateRoot, $approvedSha256);
        $identifier = substr(basename($candidate), strlen('candidate-'));
        $this->pairIdentifier($identifier);
        $received = $privateRoot.'/received-'.$identifier.'.zip';
        if (file_exists($received) || is_link($received)) {
            throw new RuntimeException('Received bundle archive already exists.');
        }
        $after = $this->privateFile($source);
        $digest = hash_file('sha256', $source);
        if ($before['dev'] !== $after['dev'] || $before['ino'] !== $after['ino']
            || $before['size'] !== $after['size'] || $digest === false || ! hash_equals($approvedSha256, $digest)) {
            throw new RuntimeException('Received bundle changed during preflight.');
        }
        if (! rename($source, $received)) {
            throw new RuntimeException('Cannot move verified bundle to private candidate root.');
        }
        $moved = $this->privateFile($received);
        if ($moved['dev'] !== $before['dev'] || $moved['ino'] !== $before['ino'] || $moved['size'] !== $before['size']) {
            throw new RuntimeException('Moved bundle identity changed; inspect private candidate root.');
        }

        return $candidate;
    }

    private function pairIdentifier(string $identifier): void
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $identifier) !== 1) {
            throw new RuntimeException('Incomplete or malformed private candidate pair requires inspection.');
        }
    }

    private function privateDirectory(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || ! is_dir($path) || str_replace('\\', '/', (string) realpath($path)) !== $path) {
            throw new RuntimeException('Private directory must exist at its canonical path.');
        }
        if (PHP_OS_FAMILY === 'Linux' && (fileowner($path) !== posix_geteuid() || (fileperms($path) & 0777) !== 0700)) {
            throw new RuntimeException('Unsafe private directory ownership or mode.');
        }
    }

    private function privateFile(string $path): array
    {
        clearstatcache(true, $path);
        if (! file_exists($path) && ! is_link($path)) {
            throw new RuntimeException('Private file must be one regular file.');
        }
        $stat = @lstat($path);
        if ($stat === false || is_link($path) || ! is_file($path) || $stat['nlink'] !== 1) {
            throw new RuntimeException('Private file must be one regular file.');
        }
        if (PHP_OS_FAMILY === 'Linux' && ($stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0777) !== 0600)) {
            throw new RuntimeException('Unsafe private file ownership or mode.');
        }

        return $stat;
    }
}
