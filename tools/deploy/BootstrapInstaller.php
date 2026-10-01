<?php

declare(strict_types=1);

/** Trusted bootstrap only; never loaded by the SSH gate or the application. */
final class BootstrapInstaller
{
    public function install(string $home, string $php, string $gate, string $publicKey): array
    {
        if (! preg_match('~\A(?:[A-Za-z]:)?/[A-Za-z0-9_./-]+\z~', $home)
            || ! preg_match('~\A/[A-Za-z0-9_./-]+\z~', $php)
            || str_contains($home, '/..') || str_contains($php, '/..')) {
            throw new RuntimeException('Unsafe installation path.');
        }
        $this->checkPath($home, true);
        $canonicalHome = realpath($home);
        if ($canonicalHome === false || str_replace('\\', '/', $canonicalHome) !== $home) {
            throw new RuntimeException('Home must be a canonical directory.');
        }
        if (! preg_match('/\Assh-ed25519 ([A-Za-z0-9+\/]+={0,2})(?: [A-Za-z0-9_.-]+)?\z/', $publicKey, $match)) {
            throw new RuntimeException('Expected a single Ed25519 public key.');
        }
        $decoded = base64_decode($match[1], true);
        if ($decoded === false || strlen($decoded) !== 51 || substr($decoded, 0, 19) !== pack('N', 11).'ssh-ed25519'.pack('N', 32)) {
            throw new RuntimeException('Malformed Ed25519 public key.');
        }

        $directory = $home.'/.caesar-crm-deploy';
        $ssh = $home.'/.ssh';
        $this->directory($directory);
        $this->directory($ssh);
        $lockPath = $directory.'/bootstrap.lock';
        $this->checkPath($lockPath, false);
        $lock = fopen($lockPath, 'c');
        if ($lock === false || ! chmod($lockPath, 0600) || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Cannot acquire bootstrap lock.');
        }
        try {
            $gatePath = $directory.'/staging-gate.php';
            $keysPath = $ssh.'/authorized_keys';
            $existingGate = $this->readOptional($gatePath);
            if ($existingGate !== null && $existingGate !== $gate) {
                throw new RuntimeException('Unexpected gate exists; no overwrite allowed.');
            }
            $original = $this->readOptional($keysPath);
            $command = $php.' '.$gatePath;
            $line = 'restrict,command="'.$command.'" '.$publicKey;
            $matches = [];
            foreach (explode("\n", $original ?? '') as $existingLine) {
                if (str_contains($existingLine, $match[1])) {
                    $matches[] = $existingLine;
                }
            }
            if ($matches !== [] && $matches !== [$line]) {
                throw new RuntimeException('Deployment key already has unexpected authorization; no changes made.');
            }

            // All conflicts are checked before installing the gate or authorizing a key.
            if ($existingGate === null) {
                $this->writeNew($gatePath, $gate);
            }
            if ($matches === [$line]) {
                return ['status' => 'already-installed', 'gate_sha256' => hash('sha256', $gate), 'backup' => null];
            }
            $backup = null;
            if ($original !== null) {
                $backup = $directory.'/authorized_keys.before-'.bin2hex(random_bytes(8));
                $this->writeNew($backup, $original);
            }
            $newKeys = ($original ?? '').(($original === null || $original === '' || str_ends_with($original, "\n")) ? '' : "\n").$line."\n";
            $temporary = $ssh.'/.crm-authorized-'.bin2hex(random_bytes(8));
            $this->writeNew($temporary, $newKeys);
            try {
                if ($this->readOptional($keysPath) !== $original) {
                    throw new RuntimeException('Authorized keys changed concurrently; retry after inspection.');
                }
                if (! rename($temporary, $keysPath)) {
                    throw new RuntimeException('Atomic authorization failed.');
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }

            return ['status' => 'installed-probe-only', 'gate_sha256' => hash('sha256', $gate), 'backup' => $backup];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function directory(string $path): void
    {
        $this->checkPath($path, true);
        if (! is_dir($path) && ! mkdir($path, 0700)) {
            throw new RuntimeException('Cannot create bootstrap directory.');
        }
        $this->checkPath($path, true);
    }

    private function checkPath(string $path, bool $directory): void
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Symlink target refused.');
        }
        if (! file_exists($path)) {
            return;
        }
        if ($directory ? ! is_dir($path) : ! is_file($path)) {
            throw new RuntimeException('Unexpected target type.');
        }
        $stat = stat($path);
        if ($stat === false || (! $directory && $stat['nlink'] !== 1)) {
            throw new RuntimeException('Hard-linked or unreadable target refused.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && ($stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0022) !== 0)) {
            throw new RuntimeException('Unsafe target owner or write permissions.');
        }
    }

    private function readOptional(string $path): ?string
    {
        $this->checkPath($path, false);
        if (! file_exists($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read installation target.');
        }

        return $contents;
    }

    private function writeNew(string $path, string $contents): void
    {
        $handle = fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException('Cannot exclusively create installation file.');
        }
        try {
            if (! chmod($path, 0600) || fwrite($handle, $contents) !== strlen($contents) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Cannot persist installation file.');
            }
        } finally {
            fclose($handle);
        }
    }
}
