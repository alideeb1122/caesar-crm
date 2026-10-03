<?php

declare(strict_types=1);

require_once __DIR__.'/ConsumedInbox.php';

/** Trusted cPanel release publication. No database, mail or SSH activation. */
final class TrustedActivation
{
    public const OLD_SHA = 'b7f3d399beaba1cc69404814ad8815f772e01cb1556c6ae84b915a34d148567d';

    private const REQUIRED_ENV = [
        'APP_ENV' => 'staging', 'APP_DEBUG' => 'false',
        'APP_URL' => 'https://staging.crm.caesar-road.com',
        'SESSION_DRIVER' => 'file', 'SESSION_SECURE_COOKIE' => 'true',
        'SESSION_HTTP_ONLY' => 'true', 'SESSION_DOMAIN' => 'null',
        'SESSION_SAME_SITE' => 'lax', 'CACHE_STORE' => 'file',
        'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'log',
        'CRM_STAGING_IDENTITY_HTTP' => 'false', 'CRM_LOCAL_ONBOARDING_HTTP' => 'false',
    ];

    public function __construct(private readonly string $home = '/home/caesar') {}

    public static function assertTrustedRuntime(): void
    {
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || PHP_VERSION_ID < 80400
            || ! function_exists('posix_geteuid') || posix_geteuid() === 0
            || (posix_getpwuid(posix_geteuid())['name'] ?? null) !== 'caesar'
            || getenv('SSH_ORIGINAL_COMMAND') !== false
            || realpath('/home/caesar') !== '/home/caesar' || fileowner('/home/caesar') !== posix_geteuid()) {
            throw new RuntimeException('Trusted install requires the caesar cPanel terminal and PHP8.4+ Linux.');
        }
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Trusted install requires the PHP zip extension; no files changed.');
        }
    }

    public static function manifest(string $json, string $commit): array
    {
        try {
            $manifest = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid release manifest.');
        }
        if (! is_array($manifest) || ! preg_match('/\A[a-f0-9]{40}\z/D', $commit)
            || ($manifest['schema'] ?? null) !== 'caesar-crm-release.v1'
            || ($manifest['source_commit'] ?? null) !== $commit
            || ($manifest['dependencies'] ?? null) !== 'locked-production-no-dev'
            || ! is_int($manifest['bundle_bytes'] ?? null) || $manifest['bundle_bytes'] < 1 || $manifest['bundle_bytes'] > 64 * 1024 * 1024) {
            throw new RuntimeException('Invalid release manifest.');
        }
        foreach (['bundle_sha256', 'composer_lock_sha256'] as $key) {
            if (! is_string($manifest[$key] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/D', $manifest[$key])) {
                throw new RuntimeException('Invalid release manifest.');
            }
        }
        if ($manifest['bundle_sha256'] === self::OLD_SHA) {
            throw new RuntimeException('Historical bundle cannot be installed.');
        }

        return $manifest;
    }

    public function park(string $sha): array
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $sha)) {
            throw new RuntimeException('Invalid parked archive identity.');
        }
        $this->directory($this->home);
        $lock = $this->activationLock();
        try {
            $private = $this->home.'/.caesar-crm-deploy/candidates';
            $this->ensureDirectory($private, 0700);
            $candidate = (new ConsumedInbox)->consume($this->home.'/.caesar-crm-deploy', $private, $sha);

            return ['mode' => 'parked-not-activated', 'identifier' => substr(basename($candidate), 10)];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function install(string $manifestJson, string $expectedCommit): array
    {
        return $this->activate($manifestJson, $expectedCommit, null);
    }

    public function upgrade(string $manifestJson, string $expectedCommit): array
    {
        $app = $this->home.'/caesar-crm-staging';

        return $this->activate($manifestJson, $expectedCommit, $this->currentRelease($app));
    }

    private function activate(string $manifestJson, string $expectedCommit, ?array $previous): array
    {
        $manifest = self::manifest($manifestJson, $expectedCommit);
        $this->webDirectory($this->home);
        $app = $this->home.'/caesar-crm-staging';
        $this->webDirectory($app);
        $this->webDirectory($app.'/public');
        $this->publicationState($app, $previous);
        $lock = $this->activationLock();
        try {
            $this->publicationState($app, $previous);
            if ($previous !== null && $previous['source_commit'] === $expectedCommit) {
                throw new RuntimeException('Current source already installed; no retry or overwrite.');
            }
            $handler = $this->handler($previous === null ? $app.'/public/.htaccess' : $app.'/releases/'.$previous['release'].'/public/.htaccess');
            $this->acmeSource($app);
            $private = $this->home.'/.caesar-crm-deploy/candidates';
            $this->ensureDirectory($private, 0700);
            $received = $this->receivedArchive($private, $manifest);
            $this->archive($received, $manifest);
            $inventory = $this->inventory($received);
            if (! isset($inventory['public/.htaccess']) || isset($inventory['public/.well-known'])
                || array_filter(array_keys($inventory), fn (string $path): bool => str_starts_with($path, 'public/.well-known/'))
                || ($inventory['composer.lock']['hash'] ?? null) !== $manifest['composer_lock_sha256']) {
                throw new RuntimeException('Release layout or Composer identity unavailable.');
            }
            if ($previous === null) {
                $this->environment($app);
            } else {
                if (! is_file($app.'/shared/.env') || is_link($app.'/shared/.env')) {
                    throw new RuntimeException('Existing private staging configuration required.');
                }
                $this->file($app.'/shared/.env', 0600);
                $this->environment($app, array_replace(self::REQUIRED_ENV, [
                    'MAIL_MAILER' => ['log', 'smtp'], 'CRM_STAGING_IDENTITY_HTTP' => ['false', 'true'],
                ]));
            }
            $candidate = dirname($received) === $private
                ? $private.'/candidate-'.substr(basename($received), 9, 32)
                : (new ConsumedInbox)->consume($this->home.'/.caesar-crm-deploy', $private, $manifest['bundle_sha256']);
            $this->compare($candidate, $inventory);
            $this->ensureDirectory($app.'/releases', 0711);
            $id = substr(basename($candidate), 10);
            $archive = $private.'/received-'.$id.'.zip';
            $this->archive($archive, $manifest);
            $name = substr($expectedCommit, 0, 12).'-'.$id;
            $incomplete = $app.'/releases/.incomplete-'.$id;
            // Reuse the audited extractor as a byte-copy, never trust or move cached files.
            (new ReleaseBundle)->extract($archive, $incomplete);
            $this->compare($incomplete, $inventory);
            $combined = file_get_contents($incomplete.'/public/.htaccess')."\n".$handler;
            $this->runtimeLayout($app, $incomplete, $combined);
            $receipt = [
                'schema' => 'caesar-crm-activation.v1', 'source_commit' => $expectedCommit,
                'bundle_sha256' => $manifest['bundle_sha256'], 'bundle_bytes' => $manifest['bundle_bytes'],
                'composer_lock_sha256' => $manifest['composer_lock_sha256'],
                'manifest_sha256' => hash('sha256', $manifestJson), 'candidate_id' => $id,
                'release' => $name, 'handler_sha256' => hash('sha256', $handler),
                'environment_checks' => 'passed', 'installed_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            if ($previous !== null) {
                $receipt['previous_release'] = $previous['release'];
            }
            $receiptJson = json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            $this->writeNew($incomplete.'/release.json', $receiptJson);
            $this->postcheck($incomplete, $this->runtimeInventory($app, $inventory, $combined, $receiptJson));
            $this->archive($archive, $manifest);
            $this->directory($candidate, 0700);
            $this->publicationState($app, $previous, $incomplete);
            if (! rename($incomplete, $app.'/releases/'.$name)) {
                throw new RuntimeException('Release publication failed; inspect incomplete state.');
            }
            $this->publishLink($app, $name, $previous);

            return $receipt + ['document_root' => $app.'/current/public'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function publicationState(string $app, ?array $previous, ?string $allowedIncomplete = null): void
    {
        if ($previous === null) {
            $this->firstInstall($app, $allowedIncomplete);

            return;
        }
        if ($this->currentRelease($app, $allowedIncomplete) !== $previous) {
            throw new RuntimeException('Current release changed during upgrade.');
        }
    }

    private function currentRelease(string $app, ?string $allowedIncomplete = null): array
    {
        $this->directory($app);
        $this->directory($app.'/releases', 0711);
        if (! is_link($app.'/current') || lstat($app.'/current')['uid'] !== posix_geteuid()
            || file_exists($app.'/.current-next') || is_link($app.'/.current-next')) {
            throw new RuntimeException('Current link or publication residue requires inspection.');
        }
        $target = readlink($app.'/current');
        if (! preg_match('/\Areleases\/([a-f0-9]{12}-[a-f0-9]{32})\z/D', $target, $match)) {
            throw new RuntimeException('Current link must target a published local release.');
        }
        $receipt = $this->publishedReceipt($app, $match[1]);
        foreach (new DirectoryIterator($app.'/releases') as $entry) {
            if (! $entry->isDot() && $entry->getPathname() !== $allowedIncomplete) {
                $this->publishedReceipt($app, $entry->getFilename());
            }
        }

        return $receipt;
    }

    private function publishedReceipt(string $app, string $name): array
    {
        if (! preg_match('/\A([a-f0-9]{12})-([a-f0-9]{32})\z/D', $name, $match)) {
            throw new RuntimeException('Unpublished release residue requires inspection.');
        }
        $path = $app.'/releases/'.$name;
        $this->publishedDirectory($path);
        $stat = $this->file($path.'/release.json', 0600);
        if ($stat['size'] > 16384) {
            throw new RuntimeException('Published receipt unavailable.');
        }
        $receipt = json_decode(file_get_contents($path.'/release.json'), true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($receipt) || ($receipt['schema'] ?? null) !== 'caesar-crm-activation.v1'
            || ($receipt['release'] ?? null) !== $name || ($receipt['candidate_id'] ?? null) !== $match[2]
            || ! is_string($receipt['source_commit'] ?? null)
            || ! preg_match('/\A[a-f0-9]{40}\z/D', $receipt['source_commit'])
            || substr($receipt['source_commit'], 0, 12) !== $match[1]
            || ($receipt['environment_checks'] ?? null) !== 'passed'
            || ($receipt['handler_sha256'] ?? null) !== hash('sha256', $this->handler($path.'/public/.htaccess'))) {
            throw new RuntimeException('Published receipt or handler identity mismatch.');
        }
        foreach (['bundle_sha256', 'composer_lock_sha256', 'manifest_sha256', 'handler_sha256'] as $key) {
            if (! is_string($receipt[$key] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/D', $receipt[$key])) {
                throw new RuntimeException('Published receipt digest unavailable.');
            }
        }
        if (! is_int($receipt['bundle_bytes'] ?? null) || $receipt['bundle_bytes'] < 1
            || $receipt['bundle_bytes'] > 64 * 1024 * 1024) {
            throw new RuntimeException('Published receipt bundle length unavailable.');
        }
        $this->file($path.'/composer.lock', 0600);
        if (hash_file('sha256', $path.'/composer.lock') !== $receipt['composer_lock_sha256']) {
            throw new RuntimeException('Published Composer identity mismatch.');
        }
        foreach (['.env' => '../../shared/.env', 'storage' => '../../shared/storage', 'public/.well-known' => $app.'/acme/.well-known'] as $link => $target) {
            if (! is_link($path.'/'.$link) || readlink($path.'/'.$link) !== $target) {
                throw new RuntimeException('Published runtime link mismatch.');
            }
        }

        return $receipt;
    }

    private function publishLink(string $app, string $name, ?array $previous): void
    {
        if ($previous === null) {
            if (! @symlink('releases/'.$name, $app.'/current')) {
                throw new RuntimeException('Current link unavailable; old document root unchanged.');
            }

            return;
        }
        $this->publicationState($app, $previous);
        if (! @symlink('releases/'.$name, $app.'/.current-next') || ! rename($app.'/.current-next', $app.'/current')) {
            throw new RuntimeException('Atomic current switch failed; inspect publication state.');
        }
    }

    private function firstInstall(string $app, ?string $allowedIncomplete = null): void
    {
        if (file_exists($app.'/current') || is_link($app.'/current')) {
            throw new RuntimeException('First install only: current already exists.');
        }
        if (file_exists($app.'/releases') || is_link($app.'/releases')) {
            $this->directory($app.'/releases', 0711);
            foreach (new DirectoryIterator($app.'/releases') as $entry) {
                if (! $entry->isDot() && $entry->getPathname() !== $allowedIncomplete) {
                    throw new RuntimeException('Existing releases require inspection.');
                }
            }
        }
    }

    private function activationLock()
    {
        $deploy = $this->home.'/.caesar-crm-deploy';
        $this->directory($deploy, 0700);
        $path = $deploy.'/activation.lock';
        if (file_exists($path) || is_link($path)) {
            $this->file($path, 0600);
            $lock = fopen($path, 'r+b');
        } else {
            $lock = fopen($path, 'x+b');
            if ($lock !== false) {
                chmod($path, 0600);
            }
        }
        if ($lock === false) {
            throw new RuntimeException('Activation lock unavailable.');
        }
        $stat = $this->file($path, 0600);
        $opened = fstat($lock);
        if ($opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino'] || ! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('Another activation is active or lock changed.');
        }

        return $lock;
    }

    private function receivedArchive(string $private, array $manifest): string
    {
        $sha = $manifest['bundle_sha256'];
        $matches = [];
        foreach (new DirectoryIterator($private) as $entry) {
            if ($entry->isDot()) {
                continue;
            }
            if (! preg_match('/\A(?:candidate-([a-f0-9]{32})|received-([a-f0-9]{32})\.zip)\z/D', $entry->getFilename(), $match)) {
                throw new RuntimeException('Private candidate residue requires inspection.');
            }
            $id = $match[1] !== '' ? $match[1] : $match[2];
            $this->directory($private.'/candidate-'.$id, 0700);
            $this->file($private.'/received-'.$id.'.zip', 0600);
            if (str_starts_with($entry->getFilename(), 'received-') && hash_file('sha256', $entry->getPathname()) === $sha) {
                $matches[] = $entry->getPathname();
            }
        }
        if (count($matches) > 1) {
            throw new RuntimeException('Ambiguous candidate requires inspection.');
        }

        if ($matches !== []) {
            return $matches[0];
        }
        $deploy = $this->home.'/.caesar-crm-deploy';
        $this->directory($deploy.'/inbox', 0700);
        $this->archive($deploy.'/inbox/bundle.zip', $manifest);

        return $deploy.'/inbox/bundle.zip';
    }

    private function archive(string $path, array $manifest): void
    {
        $stat = $this->file($path, 0600);
        if ($stat['size'] !== $manifest['bundle_bytes'] || hash_file('sha256', $path) !== $manifest['bundle_sha256']) {
            throw new RuntimeException('Received archive differs from approved manifest.');
        }
    }

    private function handler(string $path): string
    {
        $stat = $this->file($path);
        if ($stat['size'] > 16384) {
            throw new RuntimeException('Unexpected hosting handler.');
        }
        $content = file_get_contents($path);
        $begin = '# php -- BEGIN cPanel-generated handler, do not edit';
        $end = '# php -- END cPanel-generated handler, do not edit';
        if (substr_count($content, $begin) !== 1 || substr_count($content, $end) !== 1
            || ! preg_match('/^'.preg_quote($begin, '/').'\R.*?^'.preg_quote($end, '/').'(?:\R|\z)/ms', $content, $match)
            || ! preg_match('/^\h*AddHandler application\/x-httpd-ea-php84 \.php \.php8 \.phtml\h*$/m', $match[0])
            || preg_match_all('/^\h*AddHandler\b/m', $match[0]) !== 1
            || ! str_contains($match[0], '<IfModule mime_module>') || ! str_contains($match[0], '</IfModule>')) {
            throw new RuntimeException('Unexpected hosting handler.');
        }

        return $match[0];
    }

    private function environment(string $app, array $required = self::REQUIRED_ENV): void
    {
        $this->ensureDirectory($app.'/shared', 0700);
        $path = $app.'/shared/.env';
        if (! file_exists($path) && ! is_link($path)) {
            $content = "APP_NAME=\"Caesar CRM\"\nAPP_KEY=base64:".base64_encode(random_bytes(32))."\n";
            foreach (self::REQUIRED_ENV as $key => $value) {
                $content .= $key.'='.$value."\n";
            }
            $content .= "APP_LOCALE=ar\nAPP_FALLBACK_LOCALE=en\nLOG_CHANNEL=single\nLOG_LEVEL=warning\n";
            $this->writeNew($path, $content);
        }
        $stat = $this->file($path, 0600);
        if ($stat['size'] > 65536) {
            throw new RuntimeException('Private staging configuration unavailable.');
        }
        $values = [];
        foreach (preg_split('/\r\n|\n|\r/', file_get_contents($path)) as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            if (! preg_match('/\A([A-Z][A-Z0-9_]*)=(.*)\z/D', $line, $match)) {
                throw new RuntimeException('Private staging configuration unavailable.');
            }
            $key = $match[1];
            if ($key !== 'APP_KEY' && ! array_key_exists($key, self::REQUIRED_ENV)) {
                continue;
            }
            if (isset($values[$key])) {
                throw new RuntimeException('Private staging configuration unavailable.');
            }
            $value = $match[2];
            if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
                $value = substr($value, 1, -1);
            }
            $values[$key] = $value;
        }
        foreach ($required as $key => $value) {
            if (! in_array($values[$key] ?? null, (array) $value, true)) {
                throw new RuntimeException('Private staging configuration unavailable.');
            }
        }
        if (! preg_match('/\Abase64:([A-Za-z0-9+\/]{43}=)\z/D', $values['APP_KEY'] ?? '', $match)
            || strlen((string) base64_decode($match[1], true)) !== 32) {
            throw new RuntimeException('Private staging configuration unavailable.');
        }
        foreach (['storage', 'storage/app', 'storage/logs', 'storage/framework', 'storage/framework/cache', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views'] as $directory) {
            $this->ensureDirectory($app.'/shared/'.$directory, 0700);
        }
    }

    private function inventory(string $archive): array
    {
        $zip = new ZipArchive;
        if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Received archive unavailable.');
        }
        try {
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $stream = $zip->getStreamIndex($i);
                if ($entry === false || $stream === false) {
                    throw new RuntimeException('Received archive unavailable.');
                }
                try {
                    $hash = hash_init('sha256');
                    if (hash_update_stream($hash, $stream) !== $entry['size']) {
                        throw new RuntimeException('Received archive content unavailable.');
                    }
                    $files[$entry['name']] = ['type' => 'file', 'hash' => hash_final($hash), 'mode' => 0600];
                } finally {
                    fclose($stream);
                }
            }

            return $files;
        } finally {
            $zip->close();
        }
    }

    private function compare(string $root, array $files): void
    {
        $expected = $this->withParents($files);
        $actual = $this->tree($root);
        ksort($expected);
        ksort($actual);
        if ($actual !== $expected) {
            throw new RuntimeException('Candidate bytes, paths or modes differ from approved archive.');
        }
    }

    private function withParents(array $files): array
    {
        $entries = $files;
        foreach (array_keys($files) as $path) {
            for ($parent = dirname($path); $parent !== '.'; $parent = dirname($parent)) {
                $entries[$parent] ??= ['type' => 'directory', 'mode' => 0700];
            }
        }

        return $entries;
    }

    private function runtimeLayout(string $app, string $release, string $combined): void
    {
        $this->ensureDirectory($release.'/bootstrap/cache', 0700);
        $this->acme($app);
        foreach (['.env' => '../../shared/.env', 'storage' => '../../shared/storage', 'public/.well-known' => $app.'/acme/.well-known'] as $path => $target) {
            if (! @symlink($target, $release.'/'.$path)) {
                throw new RuntimeException('Runtime link creation failed.');
            }
        }
        $handle = fopen($release.'/public/.htaccess', 'r+b');
        if ($handle === false) {
            throw new RuntimeException('Release handler unavailable.');
        }
        try {
            if (! ftruncate($handle, 0) || fwrite($handle, $combined) !== strlen($combined) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Release handler persistence failed.');
            }
        } finally {
            fclose($handle);
        }
        foreach ($this->tree($release.'/public') as $path => $entry) {
            if ($entry['type'] !== 'link' && ! chmod($release.'/public/'.$path, $entry['type'] === 'directory' ? 0755 : 0644)) {
                throw new RuntimeException('Public modes unavailable.');
            }
        }
        if (! chmod($release.'/public', 0755) || ! chmod($release, 0711)) {
            throw new RuntimeException('Public traversal unavailable.');
        }
    }

    private function acmeSource(string $app): array
    {
        if (file_exists($app.'/.acme-incomplete') || is_link($app.'/.acme-incomplete')) {
            throw new RuntimeException('Incomplete ACME copy requires inspection.');
        }
        $target = $app.'/acme';
        if (file_exists($target) || is_link($target)) {
            $this->directory($target, 0711);
            $this->directory($target.'/.well-known', 0755);
            $this->directory($target.'/.well-known/acme-challenge', 0755);
            foreach ($this->tree($target.'/.well-known') as $entry) {
                if ($entry['type'] === 'link' || $entry['mode'] !== ($entry['type'] === 'directory' ? 0755 : 0644)) {
                    throw new RuntimeException('Existing ACME tree requires inspection.');
                }
            }

            return [];
        }
        if (! file_exists($app.'/public/.well-known') && ! is_link($app.'/public/.well-known')) {
            return [];
        }
        $this->webDirectory($app.'/public/.well-known');
        $source = $this->tree($app.'/public/.well-known');
        foreach ($source as $path => $entry) {
            if ($entry['type'] === 'link') {
                throw new RuntimeException('Unsafe original ACME tree.');
            }
            if ($entry['type'] === 'directory') {
                $this->webDirectory($app.'/public/.well-known/'.$path);
            } else {
                $stat = $this->file($app.'/public/.well-known/'.$path);
                $nobody = posix_getgrnam('nobody');
                if (($stat['mode'] & 0004) === 0 && ! (($stat['mode'] & 0040) !== 0 && $nobody !== false && $stat['gid'] === $nobody['gid'])) {
                    throw new RuntimeException('Original ACME file is not public-readable.');
                }
            }
        }

        return $source;
    }

    private function acme(string $app): void
    {
        $source = $this->acmeSource($app);
        $target = $app.'/acme';
        if (is_dir($target)) {
            return;
        }
        $incomplete = $app.'/.acme-incomplete';
        $this->ensureDirectory($incomplete, 0711);
        $this->ensureDirectory($incomplete.'/.well-known', 0755);
        foreach ($source as $path => $entry) {
            if ($entry['type'] === 'directory') {
                $this->ensureDirectory($incomplete.'/.well-known/'.$path, 0755);
            } else {
                $this->writeNew($incomplete.'/.well-known/'.$path, file_get_contents($app.'/public/.well-known/'.$path), 0644);
            }
        }
        $this->ensureDirectory($incomplete.'/.well-known/acme-challenge', 0755);
        if (file_exists($target) || is_link($target) || ! rename($incomplete, $target)) {
            throw new RuntimeException('ACME copy publication failed; original tree retained.');
        }
    }

    private function runtimeInventory(string $app, array $inventory, string $combined, string $receipt): array
    {
        $expected = $this->withParents($inventory);
        foreach ($expected as $path => &$entry) {
            if ($path === 'public' || str_starts_with($path, 'public/')) {
                $entry['mode'] = $entry['type'] === 'directory' ? 0755 : 0644;
            }
        }
        unset($entry);
        $expected['public/.htaccess']['hash'] = hash('sha256', $combined);
        $expected['bootstrap/cache'] = ['type' => 'directory', 'mode' => 0700];
        $expected['release.json'] = ['type' => 'file', 'hash' => hash('sha256', $receipt), 'mode' => 0600];
        foreach (['.env' => '../../shared/.env', 'storage' => '../../shared/storage', 'public/.well-known' => $app.'/acme/.well-known'] as $path => $target) {
            $expected[$path] = ['type' => 'link', 'target' => $target];
        }

        return $expected;
    }

    private function postcheck(string $release, array $expected): void
    {
        $actual = $this->tree($release);
        ksort($actual);
        ksort($expected);
        if ($actual !== $expected) {
            throw new RuntimeException('Release runtime layout differs from approved additions.');
        }
        $this->directory($release, 0711);
    }

    private function tree(string $root): array
    {
        $entries = [];
        $walk = function (string $directory) use (&$walk, &$entries, $root): void {
            foreach (new DirectoryIterator($directory) as $file) {
                if ($file->isDot()) {
                    continue;
                }
                $path = $file->getPathname();
                $relative = substr($path, strlen($root) + 1);
                if (is_link($path)) {
                    $entries[$relative] = ['type' => 'link', 'target' => readlink($path)];
                } elseif (is_dir($path)) {
                    $this->directory($path);
                    $entries[$relative] = ['type' => 'directory', 'mode' => fileperms($path) & 0777];
                    $walk($path);
                } else {
                    $stat = $this->file($path);
                    $entries[$relative] = ['type' => 'file', 'hash' => hash_file('sha256', $path), 'mode' => $stat['mode'] & 0777];
                }
            }
        };
        $walk($root);

        return $entries;
    }

    private function directory(string $path, ?int $mode = null): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || is_link($path) || ! is_dir($path) || realpath($path) !== $path
            || $stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0022) !== 0
            || ($mode !== null && ($stat['mode'] & 0777) !== $mode)) {
            throw new RuntimeException('Unsafe directory ownership, path or mode.');
        }
    }

    private function publishedDirectory(string $path): void
    {
        $this->directory($path);
        $stat = lstat($path);
        $nobody = posix_getgrnam('nobody');
        if (($stat['mode'] & 0777) !== 0711
            && ! (($stat['mode'] & 0777) === 0750 && $nobody !== false && $stat['gid'] === $nobody['gid'])) {
            throw new RuntimeException('Unsafe directory ownership, path or mode.');
        }
    }

    private function webDirectory(string $path): void
    {
        $this->directory($path);
        $stat = lstat($path);
        $nobody = posix_getgrnam('nobody');
        if (($stat['mode'] & 0001) === 0
            && ! (($stat['mode'] & 0010) !== 0 && $nobody !== false && $stat['gid'] === $nobody['gid'])) {
            throw new RuntimeException('Static web traversal unavailable; do not loosen existing modes.');
        }
    }

    private function ensureDirectory(string $path, int $mode): void
    {
        if (! file_exists($path) && ! is_link($path)) {
            $this->directory(dirname($path));
            if (! mkdir($path, $mode) || ! chmod($path, $mode)) {
                throw new RuntimeException('Directory creation failed.');
            }
        }
        $this->directory($path, $mode);
    }

    private function file(string $path, ?int $mode = null): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || is_link($path) || ! is_file($path) || $stat['nlink'] !== 1
            || $stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0022) !== 0
            || ($mode !== null && ($stat['mode'] & 0777) !== $mode)) {
            throw new RuntimeException('Unsafe file ownership, type or mode.');
        }

        return $stat;
    }

    private function writeNew(string $path, string $content, int $mode = 0600): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('New private file unavailable; existing content retained.');
        }
        try {
            if (! chmod($path, $mode) || fwrite($handle, $content) !== strlen($content) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('New file persistence failed; inspect incomplete state.');
            }
        } finally {
            fclose($handle);
        }
    }
}
