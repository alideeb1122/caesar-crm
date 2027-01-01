<?php

declare(strict_types=1);

require_once __DIR__.'/ReleaseBundle.php';

/** Packages a fresh production Composer tree; build-release.sh owns Git provenance. */
final class ReleaseBuilder
{
    private const ROOTS = ['artisan', 'composer.json', 'composer.lock', 'app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'vendor'];

    /**
     * ATT6-BUNDLE-COMPAT: the reviewed packaging profile of mpdf/mpdf v8.4.0, whose dist tree the release gate refuses.
     * AttendancePdfRenderer embeds only the brand IBM Plex fonts (its own fontDir and fontdata) and builds no index, so
     * mPDF's development metadata, bundled font binaries and index collations are not runtime code here and are omitted.
     * Every font licence/info text is kept byte for byte; the two whose names hold spaces get these fixed ASCII names.
     * Anything else in those directories is unreviewed and refused, and so is any other mPDF version: review it first.
     */
    private const MPDF = ['name' => 'mpdf/mpdf', 'version' => 'v8.4.0', 'path' => 'vendor/mpdf/mpdf/'];

    private const MPDF_REVIEWED_DIRECTORIES = ['.github/', 'data/collations/', 'ttfonts/'];

    private const MPDF_OMITTED = [
        '~\A\.github/(?:[A-Za-z0-9_-]+/)?[A-Za-z0-9_-]+\.(?:md|ya?ml)\z~',
        '~\Adata/collations/[A-Za-z0-9_()-]+\.php\z~',
        '~\Attfonts/[A-Za-z0-9][A-Za-z0-9 ._-]*\.(?:ttf|otf)\z~',
    ];

    private const MPDF_FONT_TEXT = '~\Attfonts/[A-Za-z0-9][A-Za-z0-9_.-]*\.txt\z~';

    private const MPDF_RENAMED = [
        'ttfonts/Lateef font OFL.txt' => 'ttfonts/Lateef-font-OFL.txt',
        'ttfonts/XW Zar Font Info.txt' => 'ttfonts/XW-Zar-Font-Info.txt',
    ];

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
        $mpdf = $source.'/'.rtrim(self::MPDF['path'], '/');
        if ((isset($expected[self::MPDF['name']]) || file_exists($mpdf) || is_link($mpdf))
            && ($expected[self::MPDF['name']] ?? null) !== self::MPDF['version']) {
            throw new RuntimeException('Unreviewed mPDF version: review its packaging profile first.');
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
            // Only S3 is used. Retain the shared SDK metadata files and S3 models without packaging unrelated service models.
            if (dirname($relative) === 'vendor/aws/aws-sdk-php/src/data' && basename($relative) !== 's3') {
                return;
            }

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
        $name = $this->archiveName($source, $relative);
        if ($name === null) {
            return;
        }
        if (! $zip->addFile($path, $name)
            || ! $zip->setCompressionName($name, ZipArchive::CM_DEFLATE)
            || ! $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100600 << 16)) {
            throw new RuntimeException('Cannot add runtime file to bundle.');
        }
    }

    /** The bundle name of one regular source file, or null when the reviewed mPDF profile omits it. */
    private function archiveName(string $source, string $relative): ?string
    {
        if (! str_starts_with($relative, self::MPDF['path'])) {
            return $relative;
        }
        $inner = substr($relative, strlen(self::MPDF['path']));
        $reviewed = array_filter(self::MPDF_REVIEWED_DIRECTORIES, fn (string $directory): bool => str_starts_with($inner, $directory));
        if ($reviewed === []) {
            return $relative;
        }
        foreach (self::MPDF_OMITTED as $omitted) {
            if (preg_match($omitted, $inner) === 1) {
                return null;
            }
        }
        if (isset(self::MPDF_RENAMED[$inner])) {
            $renamed = self::MPDF['path'].self::MPDF_RENAMED[$inner];
            if (file_exists($source.'/'.$renamed) || is_link($source.'/'.$renamed)) {
                throw new RuntimeException('mPDF licence name conflict.');
            }

            return $renamed;
        }
        if (preg_match(self::MPDF_FONT_TEXT, $inner) === 1) {
            return $relative;
        }
        throw new RuntimeException('Unreviewed mPDF resource refused.');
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
