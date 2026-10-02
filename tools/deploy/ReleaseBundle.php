<?php

declare(strict_types=1);

/** Deployment artifacts only: never use this to accept employee attachments. */
final class ReleaseBundle
{
    private const MAX_ARCHIVE_BYTES = 64 * 1024 * 1024;

    private const MAX_FILE_BYTES = 16 * 1024 * 1024;

    private const MAX_EXPANDED_BYTES = 256 * 1024 * 1024;

    private const MAX_ENTRIES = 12000;

    private const REQUIRED_FILES = ['artisan', 'composer.json', 'composer.lock', 'bootstrap/app.php', 'public/index.php', 'vendor/autoload.php'];

    public function extract(string $archive, string $destination): void
    {
        $zip = $this->open($archive);
        try {
            $entries = $this->inventory($zip);
            $this->createDestination($destination);
            foreach ($entries as $entry) {
                $this->writeEntry($zip, $entry, $destination);
            }
        } finally {
            $zip->close();
        }
    }

    private function open(string $archive): ZipArchive
    {
        if (is_link($archive) || ! is_file($archive) || filesize($archive) > self::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('Invalid or oversized bundle.');
        }
        $zip = new ZipArchive;
        if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Unreadable bundle.');
        }

        return $zip;
    }

    private function inventory(ZipArchive $zip): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            throw new RuntimeException('Bundle entry limit exceeded.');
        }
        $entries = [];
        $totalBytes = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $this->validatedEntry($zip, $index);
            $key = strtolower($entry['name']);
            if (isset($entries[$key])) {
                throw new RuntimeException('Duplicate bundle path.');
            }
            $entries[$key] = $entry;
            $totalBytes += $entry['size'];
            if ($totalBytes > self::MAX_EXPANDED_BYTES) {
                throw new RuntimeException('Expanded bundle limit exceeded.');
            }
        }
        $this->validateTree($entries);

        return array_values($entries);
    }

    private function validatedEntry(ZipArchive $zip, int $index): array
    {
        $entry = $zip->statIndex($index);
        if ($entry === false) {
            throw new RuntimeException('Cannot inspect bundle entry.');
        }
        $this->validatePath($entry['name']);
        $this->validateAttributes($zip, $index);
        $this->validateSizeAndEncoding($entry);

        return $entry;
    }

    private function validatePath(string $path): void
    {
        if (strlen($path) > 1024 || ! preg_match('~\A[A-Za-z0-9_.@+-]+(?:/[A-Za-z0-9_.@+-]+)*\z~', $path)) {
            throw new RuntimeException('Unsafe bundle path.');
        }
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            $this->validateSegment($segment);
        }
        if (! in_array($path, ['artisan', 'composer.json', 'composer.lock'], true)
            && ! in_array($segments[0], ['app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'vendor'], true)) {
            throw new RuntimeException('Unexpected bundle root.');
        }
        $this->validateRuntimeExclusions($path);
    }

    private function validateRuntimeExclusions(string $path): void
    {
        if ($path === 'bootstrap/cache' || str_starts_with($path, 'bootstrap/cache/')
            || $path === 'public/hot' || $path === 'public/storage' || str_starts_with($path, 'public/storage/')
            || (str_starts_with($path, 'database/') && preg_match('/\.(?:sqlite[^\/]*|db|dump)(?:\z|\/)/i', $path))) {
            throw new RuntimeException('Runtime state refused.');
        }
    }

    private function validateSegment(string $segment): void
    {
        if (in_array(strtolower($segment), ['.', '..', '.git', '.github'], true)
            || preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\z)/i', $segment)
            || str_ends_with($segment, '.')) {
            throw new RuntimeException('Unsafe bundle path.');
        }
        if (str_starts_with(strtolower($segment), '.env') || in_array(strtolower($segment), ['auth.json', 'id_rsa', 'id_ed25519', 'id_dsa', 'id_ecdsa'], true)) {
            throw new RuntimeException('Secret-named bundle entry refused.');
        }
    }

    private function validateAttributes(ZipArchive $zip, int $index): void
    {
        if (! $zip->getExternalAttributesIndex($index, $operatingSystem, $attributes)) {
            throw new RuntimeException('Unreadable bundle attributes.');
        }
        // Only regular files. Parents are created here, never supplied by the archive.
        if ($operatingSystem !== ZipArchive::OPSYS_UNIX || (($attributes >> 16) & 0170000) !== 0100000) {
            throw new RuntimeException('Non-regular bundle entry refused.');
        }
    }

    private function validateSizeAndEncoding(array $entry): void
    {
        // Empty files are valid; exactly the limit is valid; negative/over-limit is not.
        if ($entry['size'] < 0 || $entry['size'] > self::MAX_FILE_BYTES
            || ($entry['encryption_method'] ?? -1) !== ZipArchive::EM_NONE
            || ! in_array($entry['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)) {
            throw new RuntimeException('Unsupported or oversized bundle entry.');
        }
    }

    private function validateTree(array $entries): void
    {
        foreach ($entries as $entry) {
            $parent = dirname(strtolower($entry['name']));
            while ($parent !== '.') {
                if (isset($entries[$parent])) {
                    throw new RuntimeException('Bundle file/directory conflict.');
                }
                $parent = dirname($parent);
            }
        }
        foreach (self::REQUIRED_FILES as $required) {
            if (! isset($entries[$required]) || $entries[$required]['name'] !== $required) {
                throw new RuntimeException('Required runtime file missing.');
            }
        }
    }

    private function createDestination(string $destination): void
    {
        $parent = dirname($destination);
        $canonicalParent = realpath($parent);
        if ($canonicalParent === false || str_replace('\\', '/', $canonicalParent) !== $parent
            || file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('Destination must be new under a canonical parent.');
        }
        if (! mkdir($destination, 0700)) {
            throw new RuntimeException('Cannot create private release scratch.');
        }
    }

    private function writeEntry(ZipArchive $zip, array $entry, string $destination): void
    {
        $path = $destination.'/'.$entry['name'];
        $this->createParents(dirname($path), $destination);
        $input = $zip->getStreamIndex($entry['index']);
        if ($input === false) {
            throw new RuntimeException('Cannot stream bundle entry.');
        }
        try {
            $this->persistEntry($input, $path, $entry);
        } finally {
            fclose($input);
        }
    }

    private function persistEntry($input, string $path, array $entry): void
    {
        $output = fopen($path, 'xb');
        if ($output === false) {
            throw new RuntimeException('Cannot exclusively create release file.');
        }
        try {
            if (! chmod($path, 0600)) {
                throw new RuntimeException('Cannot protect release file.');
            }
            $this->copyEntry($input, $output, $entry);
            if (! fflush($output) || ! fsync($output)) {
                throw new RuntimeException('Cannot persist release file.');
            }
        } finally {
            fclose($output);
        }
    }

    private function createParents(string $parent, string $destination): void
    {
        if ($parent === $destination) {
            return;
        }
        $this->createParents(dirname($parent), $destination);
        if (is_link($parent) || (file_exists($parent) && ! is_dir($parent))) {
            throw new RuntimeException('Unsafe release parent.');
        }
        if (! is_dir($parent) && ! mkdir($parent, 0700)) {
            throw new RuntimeException('Cannot create release parent.');
        }
    }

    private function copyEntry($input, $output, array $entry): void
    {
        $remaining = $entry['size'];
        $crc = hash_init('crc32b');
        while ($remaining > 0) {
            $chunk = $this->readChunk($input, min(65536, $remaining));
            if ($chunk === false || $chunk === '' || fwrite($output, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('Incomplete release entry.');
            }
            hash_update($crc, $chunk);
            $remaining -= strlen($chunk);
        }
        if ($this->readChunk($input, 1) !== '' || ! hash_equals(sprintf('%08x', $entry['crc']), hash_final($crc))) {
            throw new RuntimeException('Release entry integrity failed.');
        }
    }

    private function readChunk($input, int $bytes): string|false
    {
        // libzip CRC failures can raise E_WARNING; translate only this I/O call, never suppress it.
        set_error_handler(static function (): never {
            throw new RuntimeException('Cannot read release entry.');
        }, E_WARNING);
        try {
            return fread($input, $bytes);
        } finally {
            restore_error_handler();
        }
    }
}
