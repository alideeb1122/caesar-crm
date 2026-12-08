<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

require_once dirname(__DIR__, 2).'/tools/deploy/ReleaseBundle.php';

final class ReleaseBundleTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = str_replace('\\', '/', sys_get_temp_dir()).'/crm-bundle-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_valid_bundle_is_extracted_without_running_code_or_overwriting_existing_files(): void
    {
        $this->bundle(['app/Example.php' => '<?php throw new Exception("never execute");', 'resources/empty.txt' => '']);
        (new \ReleaseBundle)->extract($this->directory.'/bundle.zip', $this->directory.'/scratch');

        self::assertSame('<?php throw new Exception("never execute");', file_get_contents($this->directory.'/scratch/app/Example.php'));
        self::assertSame('', file_get_contents($this->directory.'/scratch/resources/empty.txt'));
        $this->expectExceptionMessage('Destination must be new');
        (new \ReleaseBundle)->extract($this->directory.'/bundle.zip', $this->directory.'/scratch');
    }

    #[DataProvider('unsafePaths')]
    public function test_unsafe_or_secret_paths_are_rejected_before_any_extraction(string $path): void
    {
        $this->bundle([$path => 'refuse']);
        $this->assertRejected();
    }

    public static function unsafePaths(): array
    {
        return [
            'parent traversal' => ['app/../../outside.php'],
            'absolute' => ['/app/outside.php'],
            'backslash' => ['app\\outside.php'],
            'dot segment' => ['app/./outside.php'],
            'double separator' => ['app//outside.php'],
            'drive path' => ['C:/app/outside.php'],
            'device' => ['app/NUL.txt'],
            'trailing dot' => ['app/file.'],
            'private environment' => ['.env'],
            'nested environment' => ['vendor/library/.env.production'],
            'translation environment' => ['lang/ar/.env.production'],
            'translation private key' => ['lang/en/id_ed25519'],
            'composer credentials' => ['vendor/auth.json'],
            'private key name' => ['app/id_ed25519'],
            'git metadata' => ['vendor/library/.git/config'],
            'deployment tooling' => ['tools/deploy/staging-gate.php'],
            'runtime data' => ['storage/logs/laravel.log'],
            'generated cache' => ['bootstrap/cache/config.php'],
            'sqlite database' => ['database/database.sqlite'],
            'sqlite sidecar' => ['database/database.sqlite-wal'],
            'vite development marker' => ['public/hot'],
            'dereferenced uploads' => ['public/storage/upload.pdf'],
        ];
    }

    #[DataProvider('nonRegularTypes')]
    public function test_special_archive_types_are_rejected_without_following_targets(int $mode): void
    {
        $zip = $this->bundle(['app/link' => '/outside']);
        $zip->setExternalAttributesName('app/link', ZipArchive::OPSYS_UNIX, $mode << 16);
        $zip->close();
        $this->assertRejected();
    }

    public static function nonRegularTypes(): array
    {
        return ['symlink' => [0120777], 'directory' => [0040700], 'fifo' => [0010600], 'device' => [0020600]];
    }

    public function test_dos_metadata_cannot_hide_a_link_or_omit_the_required_unix_file_type(): void
    {
        $zip = $this->bundle(['app/link' => '/outside']);
        $zip->setExternalAttributesName('app/link', ZipArchive::OPSYS_DOS, 0120777 << 16);
        $zip->close();
        $this->assertRejected();
    }

    public function test_unsupported_compression_is_rejected_before_extraction(): void
    {
        if (! ZipArchive::isCompressionMethodSupported(ZipArchive::CM_BZIP2)) {
            self::markTestSkipped('Installed libzip cannot create the BZIP2 rejection fixture.');
        }
        $zip = $this->bundle([]);
        self::assertTrue($zip->setCompressionName('artisan', ZipArchive::CM_BZIP2));
        $zip->close();
        $this->assertRejected();
    }

    #[DataProvider('pathConflicts')]
    public function test_duplicate_or_conflicting_paths_are_rejected_before_any_write(array $extra): void
    {
        $this->bundle($extra);
        $this->assertRejected();
    }

    public static function pathConflicts(): array
    {
        return [
            'case duplicate' => [['app/Example.php' => 'first', 'app/example.php' => 'second']],
            'file then child' => [['app/parent' => 'first', 'app/parent/child.php' => 'second']],
            'child then file' => [['app/parent/child.php' => 'first', 'app/parent' => 'second']],
        ];
    }

    public function test_missing_runtime_file_cannot_be_staged(): void
    {
        $zip = $this->bundle([]);
        $zip->deleteName('vendor/autoload.php');
        $zip->close();
        $this->assertRejected();
    }

    public function test_compressed_oversized_entry_is_rejected_before_expansion(): void
    {
        $this->bundle(['resources/oversized.txt' => str_repeat('x', 16 * 1024 * 1024 + 1)]);
        self::assertLessThan(1024 * 1024, filesize($this->directory.'/bundle.zip'));
        $this->assertRejected();
    }

    public function test_excessive_entry_count_is_rejected_before_expansion(): void
    {
        $extra = [];
        for ($index = 0; $index < 12000; $index++) {
            $extra['config/file'.$index] = '';
        }
        $this->bundle($extra);
        $this->assertRejected();
    }

    public function test_exact_file_limit_is_valid_and_streamed_completely(): void
    {
        $contents = str_repeat('x', 16 * 1024 * 1024);
        $this->bundle(['resources/boundary.txt' => $contents]);
        (new \ReleaseBundle)->extract($this->directory.'/bundle.zip', $this->directory.'/scratch');

        self::assertSame(strlen($contents), filesize($this->directory.'/scratch/resources/boundary.txt'));
        self::assertSame(hash('sha256', $contents), hash_file('sha256', $this->directory.'/scratch/resources/boundary.txt'));
    }

    public function test_total_expansion_limit_is_enforced_before_any_file_is_written(): void
    {
        file_put_contents($this->directory.'/large.txt', str_repeat('x', 16 * 1024 * 1024));
        $zip = $this->bundle([]);
        for ($index = 0; $index < 17; $index++) {
            $name = 'resources/large'.$index.'.txt';
            if (! $zip->addFile($this->directory.'/large.txt', $name)
                || ! $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100600 << 16)) {
                throw new RuntimeException('Cannot create expansion fixture.');
            }
        }
        $zip->close();
        $this->assertRejected();
    }

    public function test_encrypted_bundle_cannot_prompt_for_or_require_a_password(): void
    {
        $zip = $this->bundle([]);
        self::assertTrue($zip->setEncryptionName('artisan', ZipArchive::EM_AES_256, 'test-fixture-only'));
        $zip->close();
        $this->assertRejected();
    }

    public function test_cli_checker_stages_valid_bundle_and_reports_invalid_bundle_as_failure(): void
    {
        $this->bundle([]);
        $php = [PHP_BINARY];
        if (PHP_OS_FAMILY === 'Windows' && (new Process([PHP_BINARY, '-r', 'exit(extension_loaded("zip") ? 0 : 1);']))->run() !== 0) {
            $php = [PHP_BINARY, '-d', 'extension=zip'];
        }
        $arguments = [dirname(__DIR__, 2).'/tools/deploy/check-bundle.php', $this->directory.'/bundle.zip', $this->directory.'/scratch'];
        $valid = new Process(array_merge($php, $arguments));
        $valid->run();
        self::assertSame(0, $valid->getExitCode());
        self::assertFileExists($this->directory.'/scratch/vendor/autoload.php');
        $invalid = new Process(array_merge($php, $arguments));
        $invalid->run();
        self::assertSame(78, $invalid->getExitCode());
        self::assertStringContainsString('Destination must be new', $invalid->getErrorOutput());
        self::assertSame('', $invalid->getOutput());
    }

    public function test_corrupt_content_cannot_be_accepted_as_a_complete_release(): void
    {
        $zip = $this->bundle(['app/content.txt' => 'unique-crc-fixture']);
        $zip->setCompressionName('app/content.txt', ZipArchive::CM_STORE);
        $zip->close();
        $bytes = file_get_contents($this->directory.'/bundle.zip');
        self::assertSame(1, substr_count($bytes, 'unique-crc-fixture'));
        file_put_contents($this->directory.'/bundle.zip', str_replace('unique-crc-fixture', 'broken-crc-fixture', $bytes));

        $this->expectException(RuntimeException::class);
        (new \ReleaseBundle)->extract($this->directory.'/bundle.zip', $this->directory.'/scratch');
    }

    private function bundle(array $extra): ZipArchive
    {
        $zip = new ZipArchive;
        self::assertTrue($zip->open($this->directory.'/bundle.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $runtime = ['artisan', 'composer.json', 'composer.lock', 'bootstrap/app.php', 'public/index.php', 'vendor/autoload.php'];
        foreach (array_merge(array_fill_keys($runtime, 'runtime fixture'), $extra) as $path => $contents) {
            if (! $zip->addFromString($path, $contents)
                || ! $zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, 0100600 << 16)) {
                throw new RuntimeException('Cannot create ZIP test fixture.');
            }
        }
        $zip->close();
        self::assertTrue($zip->open($this->directory.'/bundle.zip'));

        // Reopened so tests can mutate metadata with the same libzip used by production.
        return $zip;
    }

    private function assertRejected(): void
    {
        try {
            (new \ReleaseBundle)->extract($this->directory.'/bundle.zip', $this->directory.'/scratch');
            self::fail('Unsafe bundle was accepted.');
        } catch (RuntimeException) {
            self::assertDirectoryDoesNotExist($this->directory.'/scratch');
            self::assertFileDoesNotExist($this->directory.'/outside.php');
        }
    }
}
