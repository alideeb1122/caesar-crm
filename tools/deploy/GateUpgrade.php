<?php

declare(strict_types=1);

/** Trusted authenticated terminal only; never exposed through the SSH command. */
final class GateUpgrade
{
    public function upgrade(string $directory, string $expectedHash, string $gate): array
    {
        $this->directory($directory);
        if (! preg_match('/\A[a-f0-9]{64}\z/', $expectedHash)) {
            throw new RuntimeException('Expected old gate SHA256 is required.');
        }
        $lockPath = $directory.'/bootstrap.lock';
        $this->regularFile($lockPath);
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Gate installer busy or lock unavailable.');
        }
        try {
            if (! chmod($lockPath, 0600)) {
                throw new RuntimeException('Cannot protect gate installation lock.');
            }
            $this->regularFile($lockPath);
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Gate installer busy or lock unavailable.');
            }

            return $this->replaceGate($directory, $expectedHash, $gate);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function replaceGate(string $directory, string $expectedHash, string $gate): array
    {
        $path = $directory.'/staging-gate.php';
        $this->regularFile($path);
        $old = file_get_contents($path);
        if ($old === false) {
            throw new RuntimeException('Existing probe gate is required.');
        }
        if ($old === $gate) {
            return ['status' => 'already-installed', 'gate_sha256' => hash('sha256', $gate)];
        }
        if (! hash_equals($expectedHash, hash('sha256', $old))) {
            throw new RuntimeException('Unexpected old gate; nothing replaced.');
        }
        $this->backup($directory.'/gate-before-'.$expectedHash.'.php', $old);
        $temporary = $directory.'/gate-new-'.bin2hex(random_bytes(8)).'.php';
        $this->writeNew($temporary, $gate);
        try {
            $this->regularFile($path);
            if (file_get_contents($path) !== $old || ! rename($temporary, $path)) {
                throw new RuntimeException('Gate changed concurrently or replacement failed.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        return ['status' => 'installed-upload-only', 'gate_sha256' => hash('sha256', $gate)];
    }

    private function backup(string $path, string $contents): void
    {
        $this->regularFile($path);
        if (file_exists($path)) {
            if (file_get_contents($path) !== $contents) {
                throw new RuntimeException('Unexpected gate backup; nothing replaced.');
            }

            return;
        }
        $this->writeNew($path, $contents);
    }

    private function writeNew(string $path, string $contents): void
    {
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Cannot create gate installation file.');
        }
        try {
            if (! chmod($path, 0600) || fwrite($handle, $contents) !== strlen($contents) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Cannot persist gate installation file.');
            }
        } finally {
            fclose($handle);
        }
    }

    private function directory(string $path): void
    {
        if (is_link($path) || ! is_dir($path) || str_replace('\\', '/', (string) realpath($path)) !== $path) {
            throw new RuntimeException('Canonical existing deployment directory required.');
        }
        if (PHP_OS_FAMILY === 'Linux' && (fileowner($path) !== posix_geteuid() || (fileperms($path) & 0777) !== 0700)) {
            throw new RuntimeException('Unsafe gate directory owner or permissions.');
        }
    }

    private function regularFile(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Gate installation symlink refused.');
        }
        if (! file_exists($path)) {
            return;
        }
        $stat = lstat($path);
        if ($stat === false || ! is_file($path) || $stat['nlink'] !== 1
            || (PHP_OS_FAMILY === 'Linux' && ($stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0777) !== 0600))) {
            throw new RuntimeException('Unsafe gate installation target.');
        }
    }
}
