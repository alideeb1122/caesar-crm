<?php

declare(strict_types=1);

require_once __DIR__.'/ReleaseBundle.php';

/** Packages a fresh production Composer tree; build-release.sh owns Git provenance. */
final class ReleaseBuilder
{
    private const ROOTS = ['artisan', 'composer.json', 'composer.lock', 'app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'vendor'];

    public function build(string $source, string $output, string $commit): void
    {
        if (! preg_match('/\A[0-9a-f]{40}\z/', $commit)) {
            throw new RuntimeException('A full lowercase Git commit is required.');
        }
        $this->validateProductionDependencies($source);
        if (file_exists($output) || is_link($output) || ! mkdir($output, 0700)) {
            throw new RuntimeException('Build output must be a new directory.');
        }
        $this->createArchive($source, $output.'/bundle.zip');
        (new ReleaseBundle)->extract($output.'/bundle.zip', $output.'/verified');
        $this->writeManifest($source, $output, $commit);
    }

    private function validateProductionDependencies(string $source): void
    {
        foreach (['vendor/composer/installed.json', 'composer.lock'] as $required) {
            if (! is_file($source.'/'.$required)) {
                throw new RuntimeException('Production dependency metadata is missing.');
            }
        }
        $installed = json_decode(file_get_contents($source.'/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
        $lock = json_decode(file_get_contents($source.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        if (($installed['dev'] ?? null) !== false) {
            throw new RuntimeException('Production dependencies must be installed with --no-dev.');
        }
        $expected = $this->packageVersions($lock['packages']);
        if ($this->packageVersions($installed['packages']) !== $expected) {
            throw new RuntimeException('Installed dependencies do not match production composer.lock packages.');
        }
    }

    private function packageVersions(array $packages): array
    {
        $versions = [];
        foreach ($packages as $package) {
            $versions[$package['name']] = $package['version'];
        }
        ksort($versions);

        return $versions;
    }

    private function createArchive(string $source, string $archive): void
    {
        $zip = new ZipArchive;
        if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Cannot create release bundle.');
        }
        try {
            foreach (self::ROOTS as $root) {
                $this->addPath($zip, $source, $root);
            }
        } finally {
            if (! $zip->close()) {
                throw new RuntimeException('Cannot finish release bundle.');
            }
        }
        if (! chmod($archive, 0600)) {
            throw new RuntimeException('Cannot protect release bundle.');
        }
    }

    private function addPath(ZipArchive $zip, string $source, string $relative): void
    {
        // Cache is host-specific, including package discovery; regenerate before activation.
        if ($relative === 'bootstrap/cache') {
            return;
        }
        $path = $source.'/'.$relative;
        if (is_link($path)) {
            throw new RuntimeException('Build source symlink refused.');
        }
        if (is_dir($path)) {
            foreach (scandir($path) as $child) {
                if ($child !== '.' && $child !== '..') {
                    $this->addPath($zip, $source, $relative.'/'.$child);
                }
            }

            return;
        }
        if (! is_file($path)) {
            throw new RuntimeException('Build source must contain regular runtime files.');
        }
        if (! $zip->addFile($path, $relative)
            || ! $zip->setCompressionName($relative, ZipArchive::CM_DEFLATE)
            || ! $zip->setExternalAttributesName($relative, ZipArchive::OPSYS_UNIX, 0100600 << 16)) {
            throw new RuntimeException('Cannot add runtime file to bundle.');
        }
    }

    private function writeManifest(string $source, string $output, string $commit): void
    {
        $manifest = [
            'schema' => 'caesar-crm-release.v1',
            'source_commit' => $commit,
            'composer_lock_sha256' => hash_file('sha256', $source.'/composer.lock'),
            'bundle_sha256' => hash_file('sha256', $output.'/bundle.zip'),
            'bundle_bytes' => filesize($output.'/bundle.zip'),
            'dependencies' => 'locked-production-no-dev',
            'build_php' => PHP_VERSION,
        ];
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        if (file_put_contents($output.'/manifest.json.tmp', $json, LOCK_EX) !== strlen($json)
            || ! chmod($output.'/manifest.json.tmp', 0600)
            || ! rename($output.'/manifest.json.tmp', $output.'/manifest.json')) {
            throw new RuntimeException('Cannot finish release manifest.');
        }
    }
}
