<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

require_once dirname(__DIR__, 2).'/tools/deploy/TrustedActivation.php';

final class TrustedActivationTest extends TestCase
{
    private string $home;

    private string $app;

    private string $deploy;

    private array $manifest;

    private string $handler;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux trusted-install ownership and mode contract.');
        }
        $this->home = sys_get_temp_dir().'/crm-trusted-install-'.bin2hex(random_bytes(8));
        $this->app = $this->home.'/caesar-crm-staging';
        $this->deploy = $this->home.'/.caesar-crm-deploy';
        foreach ([$this->home => 0711, $this->app => 0711, $this->app.'/public' => 0755,
            $this->app.'/public/.well-known' => 0755, $this->app.'/public/.well-known/acme-challenge' => 0755,
            $this->deploy => 0700, $this->deploy.'/inbox' => 0700] as $path => $mode) {
            mkdir($path, $mode);
            chmod($path, $mode);
        }
        file_put_contents($this->deploy.'/upload.lock', '');
        chmod($this->deploy.'/upload.lock', 0600);
        $this->handler = "# php -- BEGIN cPanel-generated handler, do not edit\n# ea-php84\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php84 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n";
        file_put_contents($this->app.'/public/.htaccess', $this->handler);
        chmod($this->app.'/public/.htaccess', 0644);
        file_put_contents($this->app.'/public/.well-known/keep.txt', 'public-validation');
        chmod($this->app.'/public/.well-known/keep.txt', 0644);
        file_put_contents($this->app.'/public/.well-known/acme-challenge/keep-token', 'existing-validation-token');
        chmod($this->app.'/public/.well-known/acme-challenge/keep-token', 0644);
        $this->bundle();
    }

    protected function tearDown(): void
    {
        if (isset($this->home)) {
            (new Filesystem)->deleteDirectory($this->home);
        }
    }

    public function test_first_install_preserves_original_and_private_pair_with_exact_public_and_private_layout(): void
    {
        $receipt = $this->install();
        $release = $this->app.'/releases/'.$receipt['release'];
        self::assertSame('releases/'.$receipt['release'], readlink($this->app.'/current'));
        self::assertSame($this->app.'/current/public', $receipt['document_root']);
        self::assertSame($this->handler, file_get_contents($this->app.'/public/.htaccess'));
        self::assertSame('public-validation', file_get_contents($this->app.'/public/.well-known/keep.txt'));
        self::assertSame("RewriteEngine On\n\n".$this->handler, file_get_contents($release.'/public/.htaccess'));
        self::assertSame($this->manifest['bundle_sha256'], $receipt['bundle_sha256']);
        self::assertSame($this->manifest['source_commit'], $receipt['source_commit']);
        self::assertSame('../../shared/.env', readlink($release.'/.env'));
        self::assertSame('../../shared/storage', readlink($release.'/storage'));
        self::assertSame($this->app.'/acme/.well-known', readlink($release.'/public/.well-known'));
        self::assertSame('public-validation', file_get_contents($this->app.'/acme/.well-known/keep.txt'));
        self::assertSame('existing-validation-token', file_get_contents($this->app.'/acme/.well-known/acme-challenge/keep-token'));
        self::assertDirectoryDoesNotExist($this->app.'/.acme-incomplete');
        foreach ([$this->app.'/releases' => 0711, $release => 0711, $release.'/public' => 0755,
            $release.'/public/css' => 0755, $release.'/public/css/app.css' => 0644,
            $release.'/app' => 0700, $release.'/app/Example.php' => 0600, $release.'/lang/ar/login.php' => 0600,
            $release.'/release.json' => 0600, $release.'/bootstrap/cache' => 0700,
            $this->app.'/shared' => 0700, $this->app.'/shared/.env' => 0600,
            $this->app.'/shared/storage/framework/sessions' => 0700, $this->app.'/acme' => 0711] as $path => $mode) {
            clearstatcache(true, $path);
            self::assertSame($mode, fileperms($path) & 0777, $path);
        }
        $env = file_get_contents($this->app.'/shared/.env');
        self::assertMatchesRegularExpression('/APP_KEY=base64:([A-Za-z0-9+\/]{43}=)/', $env);
        self::assertStringContainsString('CRM_STAGING_IDENTITY_HTTP=false', $env);
        self::assertStringContainsString('SESSION_SECURE_COOKIE=true', $env);
        self::assertStringNotContainsString('DB_PASSWORD', $env);
        preg_match('/APP_KEY=(.*)/', $env, $match);
        self::assertStringNotContainsString($match[1], json_encode($receipt, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($match[1], file_get_contents($release.'/release.json'));
        self::assertFileExists($this->deploy.'/candidates/received-'.$receipt['candidate_id'].'.zip');
        self::assertDirectoryExists($this->deploy.'/candidates/candidate-'.$receipt['candidate_id']);
        self::assertFileDoesNotExist($this->deploy.'/inbox/bundle.zip');
        $this->bundle();
        $next = (new \ConsumedInbox)->consume($this->deploy, $this->deploy.'/candidates', $this->manifest['bundle_sha256']);
        self::assertDirectoryExists($next);
        self::assertCount(2, glob($this->deploy.'/candidates/received-*.zip'));
    }

    public function test_park_only_retains_bundle_pair_without_touching_app_or_authorizing_anything(): void
    {
        $receipt = (new \TrustedActivation($this->home))->park($this->manifest['bundle_sha256']);
        self::assertSame('parked-not-activated', $receipt['mode']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $receipt['identifier']);
        self::assertFileExists($this->deploy.'/candidates/received-'.$receipt['identifier'].'.zip');
        self::assertDirectoryDoesNotExist($this->app.'/shared');
        self::assertDirectoryDoesNotExist($this->app.'/releases');
        self::assertFalse(is_link($this->app.'/current'));
        self::assertSame($this->handler, file_get_contents($this->app.'/public/.htaccess'));
        try {
            (new \TrustedActivation($this->home))->park($this->manifest['bundle_sha256']);
            self::fail('Empty inbox accepted.');
        } catch (RuntimeException) {
            self::assertCount(1, glob($this->deploy.'/candidates/received-*.zip'));
        }
    }

    public function test_wrong_park_digest_keeps_original_inbox_occupied(): void
    {
        try {
            (new \TrustedActivation($this->home))->park(str_repeat('0', 64));
            self::fail('Wrong digest accepted.');
        } catch (RuntimeException) {
            self::assertSame($this->manifest['bundle_sha256'], hash_file('sha256', $this->deploy.'/inbox/bundle.zip'));
            self::assertSame([], glob($this->deploy.'/candidates/*'));
            self::assertDirectoryDoesNotExist($this->app.'/releases');
        }
    }

    #[DataProvider('locks')]
    public function test_activation_and_upload_locks_refuse_without_deadlock_or_publication(string $name): void
    {
        $path = $this->deploy.'/'.$name;
        if (! file_exists($path)) {
            file_put_contents($path, '');
            chmod($path, 0600);
        }
        $lock = fopen($path, 'r+b');
        flock($lock, LOCK_EX);
        try {
            $this->assertInstallRefused();
            self::assertFileExists($this->deploy.'/inbox/bundle.zip');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function locks(): array
    {
        return [['activation.lock'], ['upload.lock']];
    }

    #[DataProvider('badHandlers')]
    public function test_missing_duplicate_or_wrong_php_handler_is_refused_before_consumption(string $change): void
    {
        $content = match ($change) {
            'missing' => 'no hosting handler',
            'duplicate' => $this->handler.$this->handler,
            'wrong' => str_replace('ea-php84', 'ea-php82', $this->handler),
            'extra' => str_replace('</IfModule>', "AddHandler application/x-httpd-ea-php82 .php\n</IfModule>", $this->handler),
        };
        file_put_contents($this->app.'/public/.htaccess', $content);
        $this->assertInstallRefused($content);
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
        self::assertDirectoryDoesNotExist($this->app.'/shared');
    }

    public static function badHandlers(): array
    {
        return [['missing'], ['duplicate'], ['wrong'], ['extra']];
    }

    #[DataProvider('invalidEnvironment')]
    public function test_existing_invalid_private_environment_is_preserved_and_never_leaked(string $key, string $value): void
    {
        $env = $this->environment([$key => $value]);
        $message = $this->assertInstallRefused();
        self::assertStringNotContainsString($value, $message);
        self::assertSame($env, file_get_contents($this->app.'/shared/.env'));
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
    }

    public static function invalidEnvironment(): array
    {
        return [
            ['APP_ENV', 'production-sensitive-marker'], ['APP_DEBUG', 'true-sensitive-marker'],
            ['APP_KEY', 'private-sensitive-key'], ['APP_URL', 'http://sensitive.invalid'],
            ['SESSION_DRIVER', 'database-sensitive-marker'], ['CACHE_STORE', 'database-sensitive-marker'],
            ['MAIL_MAILER', 'smtp-sensitive-marker'], ['SESSION_SECURE_COOKIE', 'false-sensitive-marker'],
            ['SESSION_HTTP_ONLY', 'false-sensitive-marker'], ['SESSION_DOMAIN', 'sensitive.invalid'],
            ['SESSION_SAME_SITE', 'none-sensitive-marker'], ['QUEUE_CONNECTION', 'database-sensitive-marker'],
            ['CRM_STAGING_IDENTITY_HTTP', 'true-sensitive-marker'], ['CRM_LOCAL_ONBOARDING_HTTP', 'true-sensitive-marker'],
        ];
    }

    public function test_valid_existing_environment_and_key_are_not_rewritten(): void
    {
        $env = $this->environment();
        $receipt = $this->install();
        self::assertSame($env, file_get_contents($this->app.'/shared/.env'));
        self::assertStringNotContainsString('APP_KEY', json_encode($receipt, JSON_THROW_ON_ERROR));
        self::assertSame('passed', $receipt['environment_checks']);
    }

    #[DataProvider('unsafeEnvironment')]
    public function test_symlink_hardlink_writable_or_duplicate_environment_is_refused(string $change): void
    {
        $env = $this->environment();
        $path = $this->app.'/shared/.env';
        match ($change) {
            'symlink' => $this->replaceWithLink($path, false),
            'hardlink' => $this->replaceWithLink($path, true),
            'writable' => chmod($path, 0666),
            'duplicate' => file_put_contents($path, $env."APP_ENV=staging\n"),
        };
        $this->assertInstallRefused();
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
    }

    public static function unsafeEnvironment(): array
    {
        return [['symlink'], ['hardlink'], ['writable'], ['duplicate']];
    }

    public function test_tampered_cached_candidate_refuses_even_with_matching_archive_and_leaves_recoverable_pair(): void
    {
        mkdir($this->deploy.'/candidates', 0700);
        $candidate = (new \ConsumedInbox)->consume($this->deploy, $this->deploy.'/candidates', $this->manifest['bundle_sha256']);
        file_put_contents($candidate.'/public/index.php', 'tampered-not-approved');
        $this->assertInstallRefused();
        self::assertDirectoryExists($candidate);
        self::assertCount(1, glob($this->deploy.'/candidates/received-*.zip'));
        self::assertDirectoryDoesNotExist($this->app.'/releases');
    }

    public function test_archive_bytes_mismatch_is_refused_before_consume(): void
    {
        $this->manifest['bundle_bytes']++;
        $this->assertInstallRefused();
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
        self::assertSame([], glob($this->deploy.'/candidates/*'));
    }

    public function test_composer_lock_mismatch_keeps_inbox_before_environment_or_extraction(): void
    {
        $this->manifest['composer_lock_sha256'] = str_repeat('0', 64);
        $this->assertInstallRefused();
        self::assertDirectoryDoesNotExist($this->app.'/releases');
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
        self::assertDirectoryDoesNotExist($this->app.'/shared');
        self::assertDirectoryDoesNotExist($this->app.'/acme');
    }

    #[DataProvider('blockedLayout')]
    public function test_existing_current_release_or_unsafe_root_is_not_replaced_or_chmodded(string $change): void
    {
        match ($change) {
            'current file' => file_put_contents($this->app.'/current', 'keep'),
            'current dangling link' => symlink('missing', $this->app.'/current'),
            'existing release' => mkdir($this->app.'/releases', 0711) && mkdir($this->app.'/releases/.incomplete-old', 0700),
            'writable root' => chmod($this->app, 0777),
            'private root' => chmod($this->app, 0700),
        };
        if ($change === 'existing release') {
            chmod($this->app.'/releases', 0711);
        }
        $before = fileperms($this->app) & 0777;
        try {
            $this->install();
            self::fail('Unknown layout accepted.');
        } catch (RuntimeException) {
            clearstatcache();
            self::assertSame($before, fileperms($this->app) & 0777);
            self::assertSame($this->handler, file_get_contents($this->app.'/public/.htaccess'));
            self::assertFileExists($this->deploy.'/inbox/bundle.zip');
            if ($change === 'current file') {
                self::assertSame('keep', file_get_contents($this->app.'/current'));
            }
            if ($change === 'current dangling link') {
                self::assertSame('missing', readlink($this->app.'/current'));
            }
        }
    }

    public static function blockedLayout(): array
    {
        return [['current file'], ['current dangling link'], ['existing release'], ['writable root'], ['private root']];
    }

    #[DataProvider('unsafeAcme')]
    public function test_unsafe_acme_preserves_inbox_before_environment_or_extraction(string $change): void
    {
        $path = $this->app.'/public/.well-known/keep.txt';
        match ($change) {
            'symlink' => $this->replaceWithLink($path, false),
            'hardlink' => $this->replaceWithLink($path, true),
            'private file' => chmod($path, 0600),
        };
        $this->assertInstallRefused();
        self::assertDirectoryDoesNotExist($this->app.'/releases');
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
        self::assertDirectoryDoesNotExist($this->app.'/shared');
        self::assertDirectoryDoesNotExist($this->app.'/acme');
    }

    public static function unsafeAcme(): array
    {
        return [['symlink'], ['hardlink'], ['private file']];
    }

    public function test_missing_original_acme_tree_installs_empty_public_challenge_directory(): void
    {
        unlink($this->app.'/public/.well-known/keep.txt');
        unlink($this->app.'/public/.well-known/acme-challenge/keep-token');
        rmdir($this->app.'/public/.well-known/acme-challenge');
        rmdir($this->app.'/public/.well-known');
        $this->install();
        self::assertDirectoryExists($this->app.'/acme/.well-known/acme-challenge');
        self::assertDirectoryDoesNotExist($this->app.'/public/.well-known');
        self::assertSame([], iterator_to_array(new \FilesystemIterator($this->app.'/acme/.well-known/acme-challenge')));
    }

    public function test_existing_safe_acme_tree_is_retained_not_overwritten(): void
    {
        mkdir($this->app.'/acme', 0711);
        chmod($this->app.'/acme', 0711);
        mkdir($this->app.'/acme/.well-known', 0755);
        chmod($this->app.'/acme/.well-known', 0755);
        mkdir($this->app.'/acme/.well-known/acme-challenge', 0755);
        chmod($this->app.'/acme/.well-known/acme-challenge', 0755);
        file_put_contents($this->app.'/acme/.well-known/keep.txt', 'new-existing-validation');
        chmod($this->app.'/acme/.well-known/keep.txt', 0644);
        $this->install();
        self::assertSame('new-existing-validation', file_get_contents($this->app.'/acme/.well-known/keep.txt'));
        self::assertSame('public-validation', file_get_contents($this->app.'/public/.well-known/keep.txt'));
    }

    public function test_nonmatching_cached_pair_is_retained_while_new_inbox_is_installed(): void
    {
        $parked = (new \TrustedActivation($this->home))->park($this->manifest['bundle_sha256']);
        $this->bundle('body{color:navy}');
        $installed = $this->install();
        self::assertNotSame($parked['identifier'], $installed['candidate_id']);
        self::assertDirectoryExists($this->deploy.'/candidates/candidate-'.$parked['identifier']);
        self::assertCount(2, glob($this->deploy.'/candidates/received-*.zip'));
    }

    #[DataProvider('candidateResidue')]
    public function test_unknown_private_candidate_residue_preserves_inbox_and_prevents_release(string $prefix): void
    {
        mkdir($this->deploy.'/candidates', 0700);
        mkdir($this->deploy.'/candidates/'.$prefix.str_repeat('a', 32), 0700);
        $this->assertInstallRefused();
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
        self::assertDirectoryDoesNotExist($this->app.'/shared');
        self::assertDirectoryDoesNotExist($this->app.'/releases');
    }

    public static function candidateResidue(): array
    {
        return [['copy-'], ['incomplete-']];
    }

    public function test_unsafe_existing_acme_tree_preserves_inbox_before_runtime_creation(): void
    {
        mkdir($this->app.'/acme', 0711);
        chmod($this->app.'/acme', 0711);
        mkdir($this->app.'/acme/.well-known', 0755);
        chmod($this->app.'/acme/.well-known', 0755);
        mkdir($this->app.'/acme/.well-known/acme-challenge', 0755);
        chmod($this->app.'/acme/.well-known/acme-challenge', 0755);
        file_put_contents($this->app.'/acme/.well-known/keep.txt', 'retain-unsafe-file');
        chmod($this->app.'/acme/.well-known/keep.txt', 0666);
        $this->assertInstallRefused();
        self::assertSame('retain-unsafe-file', file_get_contents($this->app.'/acme/.well-known/keep.txt'));
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
        self::assertDirectoryDoesNotExist($this->app.'/shared');
        self::assertDirectoryDoesNotExist($this->app.'/releases');
    }

    public function test_incomplete_acme_copy_is_refused_even_with_challenge_directory_present(): void
    {
        mkdir($this->app.'/.acme-incomplete', 0711);
        chmod($this->app.'/.acme-incomplete', 0711);
        mkdir($this->app.'/.acme-incomplete/.well-known', 0755);
        mkdir($this->app.'/.acme-incomplete/.well-known/acme-challenge', 0755);
        $this->assertInstallRefused();
        self::assertFileExists($this->deploy.'/inbox/bundle.zip');
        self::assertDirectoryDoesNotExist($this->app.'/shared');
        self::assertDirectoryDoesNotExist($this->app.'/releases');
        self::assertDirectoryDoesNotExist($this->app.'/acme');
    }

    #[DataProvider('publishedModes')]
    public function test_upgrade_switches_atomically_and_preserves_previous_release_and_private_configuration(int $mode): void
    {
        $old = $this->install();
        $oldPath = $this->app.'/releases/'.$old['release'];
        if ($mode === 0750) {
            self::assertSame($this->app.'/releases', dirname($oldPath));
            self::assertSame($oldPath, realpath($oldPath));
            self::assertStringStartsWith(sys_get_temp_dir().'/crm-trusted-install-', $oldPath);
            $group = posix_getgrnam('nobody');
            self::assertIsArray($group, 'Linux fixture requires the nobody group.');
            $process = new Process(['sudo', '-n', 'chgrp', '--', 'nobody', $oldPath]);
            $process->mustRun();
            chmod($oldPath, $mode);
        }
        clearstatcache(true, $oldPath);
        $oldGroup = filegroup($oldPath);
        if ($mode === 0750) {
            self::assertSame($group['gid'], $oldGroup);
        }
        $oldReceipt = file_get_contents($oldPath.'/release.json');
        $oldCss = file_get_contents($oldPath.'/public/css/app.css');
        $env = file_get_contents($this->app.'/shared/.env');
        $this->bundle('body{color:blue}');
        $this->manifest['source_commit'] = str_repeat('b', 40);
        $receipt = $this->upgrade();
        self::assertSame($old['release'], $receipt['previous_release']);
        self::assertSame('releases/'.$receipt['release'], readlink($this->app.'/current'));
        self::assertSame($env, file_get_contents($this->app.'/shared/.env'));
        self::assertSame($oldReceipt, file_get_contents($oldPath.'/release.json'));
        self::assertSame($oldCss, file_get_contents($oldPath.'/public/css/app.css'));
        self::assertSame('body{color:blue}', file_get_contents($this->app.'/current/public/css/app.css'));
        self::assertFalse(is_link($this->app.'/.current-next'));
        self::assertCount(2, glob($this->app.'/releases/*'));
        self::assertFileDoesNotExist($this->deploy.'/inbox/bundle.zip');
        clearstatcache(true, $oldPath);
        self::assertSame($mode, fileperms($oldPath) & 0777);
        self::assertSame($oldGroup, filegroup($oldPath));
        self::assertSame(0711, fileperms($this->app.'/releases/'.$receipt['release']) & 0777);
    }

    public static function publishedModes(): array
    {
        return ['original layout' => [0711], 'cPanel published release' => [0750]];
    }

    #[DataProvider('unsafeUpgrades')]
    public function test_unsafe_upgrade_refuses_before_consuming_inbox_and_keeps_current(string $change): void
    {
        $old = $this->install();
        $this->bundle('body{color:blue}');
        $this->manifest['source_commit'] = str_repeat('b', 40);
        $current = readlink($this->app.'/current');
        $oldPath = $this->app.'/releases/'.$old['release'];
        switch ($change) {
            case 'same source': $this->manifest['source_commit'] = $old['source_commit'];
                break;
            case 'missing env': unlink($this->app.'/shared/.env');
                break;
            case 'next residue': symlink($current, $this->app.'/.current-next');
                break;
            case 'release residue': mkdir($this->app.'/releases/.incomplete-unknown', 0700);
                break;
            case 'bad receipt': file_put_contents($oldPath.'/release.json', '{}');
                break;
            case 'bad handler': file_put_contents($oldPath.'/public/.htaccess', 'bad');
                break;
            case 'unsafe env': file_put_contents($this->app.'/shared/.env', str_replace('APP_DEBUG=false', 'APP_DEBUG=true', file_get_contents($this->app.'/shared/.env')));
                break;
            case 'wrong group':
                self::assertNotSame(posix_getgrnam('nobody')['gid'], filegroup($oldPath));
                chmod($oldPath, 0750);
                break;
            case 'world listing': chmod($oldPath, 0755);
                break;
            case 'mixed access': chmod($oldPath, 0751);
                break;
            case 'no web traversal': chmod($oldPath, 0700);
                break;
            case 'group traversal only': chmod($oldPath, 0710);
                break;
            case 'group writable': chmod($oldPath, 0731);
                break;
            case 'release link': rename($oldPath, $oldPath.'.saved');
                symlink($oldPath.'.saved', $oldPath);
                break;
        }
        try {
            $this->upgrade();
            self::fail('Unsafe upgrade accepted.');
        } catch (RuntimeException) {
            self::assertSame($current, readlink($this->app.'/current'));
            self::assertSame($this->manifest['bundle_sha256'], hash_file('sha256', $this->deploy.'/inbox/bundle.zip'));
            self::assertDirectoryExists($oldPath);
        }
    }

    public static function unsafeUpgrades(): array
    {
        return array_map(fn (string $change): array => [$change], ['same source', 'missing env', 'next residue', 'release residue', 'bad receipt', 'bad handler', 'unsafe env', 'wrong group', 'world listing', 'mixed access', 'no web traversal', 'group traversal only', 'group writable', 'release link']);
    }

    public function test_upgrade_accepts_existing_smtp_identity_configuration_without_changing_it(): void
    {
        $this->install();
        $env = str_replace(['MAIL_MAILER=log', 'CRM_STAGING_IDENTITY_HTTP=false'], ['MAIL_MAILER=smtp', 'CRM_STAGING_IDENTITY_HTTP=true'], file_get_contents($this->app.'/shared/.env'));
        file_put_contents($this->app.'/shared/.env', $env);
        $this->bundle('body{color:blue}');
        $this->manifest['source_commit'] = str_repeat('b', 40);
        $this->upgrade();
        self::assertSame($env, file_get_contents($this->app.'/shared/.env'));
    }

    private function upgrade(): array
    {
        return (new \TrustedActivation($this->home))->upgrade(json_encode($this->manifest, JSON_THROW_ON_ERROR), $this->manifest['source_commit']);
    }

    private function install(): array
    {
        return (new \TrustedActivation($this->home))->install(json_encode($this->manifest, JSON_THROW_ON_ERROR), str_repeat('a', 40));
    }

    private function assertInstallRefused(?string $oldHandler = null): string
    {
        try {
            $this->install();
            self::fail('Unsafe install accepted.');
        } catch (RuntimeException $error) {
            self::assertFalse(is_link($this->app.'/current'));
            self::assertSame($oldHandler ?? $this->handler, file_get_contents($this->app.'/public/.htaccess'));

            return $error->getMessage();
        }
    }

    private function environment(array $replace = []): string
    {
        mkdir($this->app.'/shared', 0700);
        $values = array_replace([
            'APP_ENV' => 'staging', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://staging.crm.caesar-road.com',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'SESSION_DRIVER' => 'file',
            'SESSION_SECURE_COOKIE' => 'true', 'SESSION_HTTP_ONLY' => 'true', 'SESSION_DOMAIN' => 'null',
            'SESSION_SAME_SITE' => 'lax', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'log', 'CRM_STAGING_IDENTITY_HTTP' => 'false', 'CRM_LOCAL_ONBOARDING_HTTP' => 'false',
        ], $replace);
        $env = '';
        foreach ($values as $key => $value) {
            $env .= $key.'='.$value."\n";
        }
        file_put_contents($this->app.'/shared/.env', $env);
        chmod($this->app.'/shared/.env', 0600);

        return $env;
    }

    private function replaceWithLink(string $path, bool $hard): bool
    {
        rename($path, $path.'.saved');

        return $hard ? link($path.'.saved', $path) : symlink($path.'.saved', $path);
    }

    private function bundle(string $css = 'body{}'): void
    {
        $files = [
            'artisan' => '<?php throw new Exception("never execute");', 'composer.json' => '{}',
            'composer.lock' => '{"packages":[]}', 'bootstrap/app.php' => '<?php throw new Exception("never execute");',
            'public/index.php' => '<?php throw new Exception("never execute");', 'public/.htaccess' => "RewriteEngine On\n",
            'public/css/app.css' => $css, 'app/Example.php' => '<?php throw new Exception("private");',
            'vendor/autoload.php' => '<?php throw new Exception("never execute");', 'lang/ar/login.php' => '<?php return ["title"=>"دخول"];',
        ];
        $path = $this->deploy.'/inbox/bundle.zip';
        $zip = new ZipArchive;
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($files as $name => $bytes) {
            self::assertTrue($zip->addFromString($name, $bytes));
            self::assertTrue($zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100600 << 16));
        }
        self::assertTrue($zip->close());
        chmod($path, 0600);
        $this->manifest = [
            'schema' => 'caesar-crm-release.v1', 'source_commit' => str_repeat('a', 40),
            'dependencies' => 'locked-production-no-dev', 'bundle_bytes' => filesize($path),
            'bundle_sha256' => hash_file('sha256', $path), 'composer_lock_sha256' => hash('sha256', $files['composer.lock']),
        ];
    }
}
