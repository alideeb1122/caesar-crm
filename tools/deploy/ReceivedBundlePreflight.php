<?php

declare(strict_types=1);

require_once __DIR__.'/ReleaseBundle.php';

/** Authenticated-terminal preflight only; never activates a release. */
final class ReceivedBundlePreflight
{
    private const MAX_BYTES = 64 * 1024 * 1024;

    public function extract(string $inbox, string $privateRoot, string $expectedSha256): string
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $expectedSha256) !== 1) {
            throw new RuntimeException('Invalid expected bundle SHA256.');
        }
        $this->privateDirectory($inbox);
        $this->privateDirectory($privateRoot);
        $source = $inbox.'/bundle.zip';
        $this->privateFile($source);

        $copy = $privateRoot.'/copy-'.bin2hex(random_bytes(16)).'.zip';
        try {
            $this->verifiedCopy($source, $copy, $expectedSha256);
            $identifier = bin2hex(random_bytes(16));
            $incomplete = $privateRoot.'/incomplete-'.$identifier;
            $candidate = $privateRoot.'/candidate-'.$identifier;
            (new ReleaseBundle)->extract($copy, $incomplete);
            if (! rename($incomplete, $candidate)) {
                throw new RuntimeException('Cannot publish verified private candidate.');
            }

            return $candidate;
        } finally {
            if (file_exists($copy) && ! unlink($copy)) {
                throw new RuntimeException('Cannot remove private verified copy; inspect staging.');
            }
        }
    }

    private function privateDirectory(string $directory): void
    {
        clearstatcache(true, $directory);
        if (is_link($directory) || str_replace('\\', '/', (string) realpath($directory)) !== $directory || ! is_dir($directory)) {
            throw new RuntimeException('Preflight directory must be canonical and private.');
        }
        if (PHP_OS_FAMILY === 'Linux' && (fileowner($directory) !== posix_geteuid() || (fileperms($directory) & 0777) !== 0700)) {
            throw new RuntimeException('Unsafe preflight directory ownership or mode.');
        }
    }

    private function privateFile(string $source): void
    {
        clearstatcache(true, $source);
        $stat = lstat($source);
        if ($stat === false || is_link($source) || ! is_file($source) || $stat['nlink'] !== 1) {
            throw new RuntimeException('Received bundle must be one regular file.');
        }
        if (PHP_OS_FAMILY === 'Linux' && ($stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0777) !== 0600)) {
            throw new RuntimeException('Unsafe received bundle ownership or mode.');
        }
    }

    private function verifiedCopy(string $source, string $copy, string $expectedSha256): void
    {
        $input = fopen($source, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot read received bundle.');
        }
        $output = fopen($copy, 'xb');
        if ($output === false) {
            fclose($input);
            throw new RuntimeException('Cannot create private preflight copy.');
        }
        try {
            if (! chmod($copy, 0600)) {
                throw new RuntimeException('Cannot protect preflight copy.');
            }
            $digest = hash_init('sha256');
            $bytes = 0;
            while (! feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($input))) {
                    throw new RuntimeException('Cannot read received bundle.');
                }
                $bytes += strlen($chunk);
                if ($bytes > self::MAX_BYTES) {
                    throw new RuntimeException('Received bundle exceeds 64 MiB.');
                }
                hash_update($digest, $chunk);
                $this->writeAll($output, $chunk);
            }
            if ($bytes === 0 || ! hash_equals($expectedSha256, hash_final($digest)) || ! fflush($output) || ! fsync($output)) {
                throw new RuntimeException('Received bundle digest or persistence failed.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    private function writeAll($output, string $chunk): void
    {
        $offset = 0;
        while ($offset < strlen($chunk)) {
            $written = fwrite($output, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Cannot copy received bundle.');
            }
            $offset += $written;
        }
    }
}
