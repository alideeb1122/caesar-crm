<?php

declare(strict_types=1);

/** Transport integrity only: a matching client hash is not reviewed-source provenance. */
final class BundleReceiver
{
    public const MAX_BYTES = 64 * 1024 * 1024;

    public const TIMEOUT_SECONDS = 120;

    /** Caller owns the input stream; deadline is monotonic hrtime seconds. */
    public function receive($input, string $inbox, string $sha256, float $deadline): void
    {
        $this->validateRequest($inbox, $sha256, $deadline);
        $partial = $inbox.'/bundle.part';
        $output = $this->createPartial($partial);
        try {
            if (! chmod($partial, 0600)) {
                throw new RuntimeException('Cannot protect incoming bundle.');
            }
            $this->copyAndVerify($input, $output, $sha256, $deadline);
            $this->publish($output, $partial, $inbox.'/bundle.zip');
        } finally {
            fclose($output);
            if (! unlink($partial)) {
                throw new RuntimeException('Cannot remove partial upload; inspect inbox.');
            }
        }
    }

    private function createPartial(string $partial)
    {
        set_error_handler(static function (): never {
            throw new RuntimeException('Inbox busy or partial upload requires inspection.');
        }, E_WARNING);
        try {
            $output = fopen($partial, 'xb');
            if ($output === false) {
                throw new RuntimeException('Inbox busy or partial upload requires inspection.');
            }

            return $output;
        } finally {
            restore_error_handler();
        }
    }

    private function validateRequest(string $inbox, string $sha256, float $deadline): void
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $sha256) !== 1) {
            throw new RuntimeException('Invalid bundle SHA256.');
        }
        $remaining = $deadline - hrtime(true) / 1e9;
        if (! is_finite($remaining) || $remaining <= 0 || $remaining > self::TIMEOUT_SECONDS) {
            throw new RuntimeException('Invalid receive deadline.');
        }
        if (is_link($inbox) || str_replace('\\', '/', (string) realpath($inbox)) !== $inbox || ! is_dir($inbox)) {
            throw new RuntimeException('Inbox must be an existing canonical private directory.');
        }
        if (PHP_OS_FAMILY === 'Linux' && ((fileperms($inbox) & 0777) !== 0700 || fileowner($inbox) !== posix_geteuid())) {
            throw new RuntimeException('Inbox must be private and owned by the deployment account.');
        }
        if (file_exists($inbox.'/bundle.zip') || is_link($inbox.'/bundle.zip')) {
            throw new RuntimeException('Inbox already contains a bundle; consume it before retrying.');
        }
    }

    private function copyAndVerify($input, $output, string $sha256, float $deadline): void
    {
        $digest = hash_init('sha256');
        $received = 0;
        while (true) {
            $chunk = $this->readChunk($input, min(65536, self::MAX_BYTES - $received + 1), $deadline);
            if ($chunk === '') {
                break;
            }
            $received += strlen($chunk);
            if ($received > self::MAX_BYTES) {
                throw new RuntimeException('Incoming bundle exceeds 64 MiB.');
            }
            hash_update($digest, $chunk);
            $this->writeChunk($output, $chunk);
        }
        if ($received === 0 || ! hash_equals($sha256, hash_final($digest))) {
            throw new RuntimeException('Empty, truncated or mismatched bundle.');
        }
    }

    private function readChunk($input, int $bytes, float $deadline): string
    {
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($remaining <= 0) {
            throw new RuntimeException('Bundle receive deadline exceeded.');
        }
        $readable = [$input];
        $writable = $exceptional = [];
        $seconds = (int) $remaining;
        $ready = stream_select($readable, $writable, $exceptional, $seconds, (int) (($remaining - $seconds) * 1e6));
        if ($ready === false || $ready === 0) {
            throw new RuntimeException('Bundle input unavailable or deadline exceeded.');
        }
        $chunk = fread($input, $bytes);
        if ($chunk === false || ($chunk === '' && ! feof($input))) {
            throw new RuntimeException('Cannot read incoming bundle.');
        }

        return $chunk;
    }

    private function writeChunk($output, string $chunk): void
    {
        $offset = 0;
        while ($offset < strlen($chunk)) {
            $written = fwrite($output, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Cannot write incoming bundle.');
            }
            $offset += $written;
        }
    }

    private function publish($output, string $partial, string $destination): void
    {
        if (! fflush($output) || ! fsync($output)) {
            throw new RuntimeException('Cannot synchronize incoming bundle.');
        }
        // link creates the verified name without replacing a concurrent existing target.
        if (! @link($partial, $destination)) {
            throw new RuntimeException('Cannot publish bundle without replacing an existing target.');
        }
    }
}
