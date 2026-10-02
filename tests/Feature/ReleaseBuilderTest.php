<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use ZipArchive;

require_once dirname(__DIR__, 2).'/tools/deploy/ReleaseBuilder.php';

final class ReleaseBuilderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = str_replace('\\', '/', sys_get_temp_dir()).'/crm-build-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        foreach (['app', 'bootstrap/cache', 'config', 'database', 'lang/ar', 'lang/en', 'public', 'resources', 'routes', 'vendor/composer'] as $path) {
            mkdir($this->directory.'/source/'.$path, 0700, true);
        }
        foreach (['artisan', 'bootstrap/app.php', 'public/index.php', 'vendor/autoload.php'] as $path) {
            file_put_contents($this->directory.'/source/'.$path, '<?php throw new Exception("must not execute");');
        }
        file_put_contents($this->directory.'/source/composer.json', '{}');
        file_put_contents($this->directory.'/source/composer.lock', '{"packages":[{"name":"example/runtime","version":"v1.0.0"}]}');
        $this->installed(false, [['name' => 'example/runtime', 'version' => 'v1.0.0']]);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_bundle_round_trips_and_manifest_describes_bytes_without_local_state(): void
    {
        file_put_contents($this->directory.'/source/.env', 'DO_NOT_PACKAGE');
        file_put_contents($this->directory.'/source/bootstrap/cache/config.php', 'DO_NOT_PACKAGE');
        mkdir($this->directory.'/source/storage');
        file_put_contents($this->directory.'/source/storage/private.txt', 'DO_NOT_PACKAGE');
        file_put_contents($this->directory.'/source/resources/empty.txt', '');
        foreach (['ar' => 'تسجيل الدخول', 'en' => 'Sign in'] as $locale => $label) {
            file_put_contents($this->directory.'/source/lang/'.$locale.'/login.php', '<?php return '.var_export(['title' => $label], true).';');
        }
        $this->build();
        $manifest = json_decode(file_get_contents($this->directory.'/output/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(str_repeat('a', 40), $manifest['source_commit']);
        self::assertSame(hash_file('sha256', $this->directory.'/output/bundle.zip'), $manifest['bundle_sha256']);
        self::assertSame(hash_file('sha256', $this->directory.'/source/composer.lock'), $manifest['composer_lock_sha256']);
        self::assertSame(filesize($this->directory.'/output/bundle.zip'), $manifest['bundle_bytes']);
        self::assertSame('', file_get_contents($this->directory.'/output/verified/resources/empty.txt'));
        foreach (['ar', 'en'] as $locale) {
            self::assertSame(file_get_contents($this->directory.'/source/lang/'.$locale.'/login.php'), file_get_contents($this->directory.'/output/verified/lang/'.$locale.'/login.php'));
        }
        $zip = new ZipArchive;
        self::assertTrue($zip->open($this->directory.'/output/bundle.zip'));
        foreach (['.env', 'bootstrap/cache/config.php', 'storage/private.txt', 'manifest.json'] as $excluded) {
            self::assertFalse($zip->locateName($excluded));
        }
        $zip->close();
    }

    #[DataProvider('wrongDependencies')]
    public function test_non_production_or_wrong_locked_dependencies_produce_no_bundle(bool $dev, array $packages): void
    {
        $this->installed($dev, $packages);
        try {
            $this->build();
            self::fail('Invalid dependency tree accepted.');
        } catch (\RuntimeException) {
            self::assertDirectoryDoesNotExist($this->directory.'/output');
        }
    }

    public static function wrongDependencies(): array
    {
        return [
            'dev install' => [true, [['name' => 'example/runtime', 'version' => 'v1.0.0']]],
            'missing package' => [false, []],
            'wrong version' => [false, [['name' => 'example/runtime', 'version' => 'v2.0.0']]],
            'extra dev package' => [false, [['name' => 'example/runtime', 'version' => 'v1.0.0'], ['name' => 'example/dev', 'version' => 'v1.0.0']]],
        ];
    }

    public function test_existing_output_is_not_overwritten(): void
    {
        mkdir($this->directory.'/output');
        file_put_contents($this->directory.'/output/manifest.json', 'keep');
        try {
            $this->build();
            self::fail('Existing output accepted.');
        } catch (\RuntimeException) {
            self::assertSame('keep', file_get_contents($this->directory.'/output/manifest.json'));
        }
    }

    public function test_forbidden_nested_secret_cannot_get_a_success_manifest(): void
    {
        file_put_contents($this->directory.'/source/vendor/.env', 'refuse');
        try {
            $this->build();
            self::fail('Secret bundle accepted.');
        } catch (\RuntimeException) {
            self::assertFileDoesNotExist($this->directory.'/output/manifest.json');
            self::assertDirectoryDoesNotExist($this->directory.'/output/verified');
        }
    }

    public function test_symlink_source_is_not_dereferenced(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux filesystem symlink contract.');
        }
        symlink($this->directory.'/source/artisan', $this->directory.'/source/app/link.php');
        $this->expectExceptionMessage('symlink refused');
        $this->build();
    }

    #[DataProvider('missingMetadata')]
    public function test_missing_dependency_metadata_fails_before_output(string $missing): void
    {
        unlink($this->directory.'/source/'.$missing);
        try {
            $this->build();
            self::fail('Missing metadata accepted.');
        } catch (\RuntimeException) {
            self::assertDirectoryDoesNotExist($this->directory.'/output');
        }
    }

    public static function missingMetadata(): array
    {
        return [['composer.lock'], ['vendor/composer/installed.json']];
    }

    public function test_commit_without_lock_is_refused_before_composer_can_resolve_dependencies(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux Bash build entry point.');
        }
        $source = $this->directory.'/source';
        (new Process(['git', 'init', '--quiet', $source]))->mustRun();
        (new Process(['git', '-C', $source, 'add', 'composer.json']))->mustRun();
        (new Process(['git', '-C', $source, '-c', 'user.name=Builder test', '-c', 'user.email=builder@example.com', 'commit', '--quiet', '-m', 'No lock fixture']))->mustRun();
        $head = new Process(['git', '-C', $source, 'rev-parse', 'HEAD']);
        $head->mustRun();
        $build = new Process(['bash', dirname(__DIR__, 2).'/tools/deploy/build-release.sh', $source, trim($head->getOutput()), $this->directory.'/output']);
        $build->run();
        self::assertSame(78, $build->getExitCode());
        self::assertStringContainsString('Committed composer.lock is required', $build->getErrorOutput());
        self::assertDirectoryDoesNotExist($this->directory.'/output');
    }

    private function installed(bool $dev, array $packages): void
    {
        file_put_contents($this->directory.'/source/vendor/composer/installed.json', json_encode(['dev' => $dev, 'packages' => $packages], JSON_THROW_ON_ERROR));
    }

    private function build(): void
    {
        (new \ReleaseBuilder)->build($this->directory.'/source', $this->directory.'/output', str_repeat('a', 40));
    }
}
