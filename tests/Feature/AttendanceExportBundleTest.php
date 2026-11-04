<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * ATT6-BUNDLE-COMPAT: the runtime checker refuses anything but a fresh extracted tree before it boots or writes. The full
 * render runs only in CI over a real no-dev bundle extracted by check-bundle.php.
 */
final class AttendanceExportBundleTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = str_replace('\\', '/', realpath(sys_get_temp_dir())).'/crm-runtime-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        foreach (['bootstrap', 'vendor', 'public/ui/vuexy/brand'] as $path) {
            mkdir($this->directory.'/'.$path, 0700, true);
        }
        foreach (['artisan', 'bootstrap/app.php', 'vendor/autoload.php'] as $path) {
            file_put_contents($this->directory.'/'.$path, '<?php throw new Exception("must not execute");');
        }
        file_put_contents($this->directory.'/public/ui/vuexy/brand/IBMPlexSansArabic-Regular.ttf', 'font');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_a_tree_with_runtime_state_is_refused_and_left_untouched(): void
    {
        mkdir($this->directory.'/storage');
        file_put_contents($this->directory.'/storage/keep.txt', 'keep');
        $check = $this->check($this->directory);
        self::assertSame(78, $check->getExitCode());
        self::assertStringContainsString('already holds runtime state', $check->getErrorOutput());
        self::assertSame('keep', file_get_contents($this->directory.'/storage/keep.txt'));
        self::assertDirectoryDoesNotExist($this->directory.'/bootstrap/cache');
    }

    public function test_a_non_release_or_non_canonical_root_is_refused_before_anything_is_created(): void
    {
        unlink($this->directory.'/vendor/autoload.php');
        $check = $this->check($this->directory);
        self::assertSame(78, $check->getExitCode());
        self::assertStringContainsString('not an extracted release tree', $check->getErrorOutput());
        self::assertDirectoryDoesNotExist($this->directory.'/storage');
        $check = $this->check($this->directory.'/public/..');
        self::assertSame(78, $check->getExitCode());
        self::assertStringContainsString('existing canonical directory', $check->getErrorOutput());
        self::assertSame(64, (new Process([PHP_BINARY, $this->script()]))->run());
    }

    private function check(string $root): Process
    {
        $process = new Process([PHP_BINARY, $this->script(), $root]);
        $process->run();

        return $process;
    }

    private function script(): string
    {
        return dirname(__DIR__, 2).'/tools/deploy/check-attendance-export-runtime.php';
    }
}
