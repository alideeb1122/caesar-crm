<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/tools/deploy/UploadInbox.php';
require_once dirname(__DIR__, 2).'/tools/deploy/GateUpgrade.php';

final class StagingUploadTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = str_replace('\\', '/', sys_get_temp_dir()).'/crm-upload-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        mkdir($this->directory.'/inbox', 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function test_stale_regular_partial_is_recovered_under_lock_and_received_bytes_are_verified(): void
    {
        file_put_contents($this->directory.'/inbox/bundle.part', 'old interrupted bytes');
        chmod($this->directory.'/inbox/bundle.part', 0600);
        $this->receive('new complete bytes');
        self::assertSame('new complete bytes', file_get_contents($this->directory.'/inbox/bundle.zip'));
        self::assertFileDoesNotExist($this->directory.'/inbox/bundle.part');
        self::assertFileExists($this->directory.'/upload.lock');
    }

    public function test_active_lock_refuses_upload_without_removing_another_partial(): void
    {
        file_put_contents($this->directory.'/inbox/bundle.part', 'active');
        chmod($this->directory.'/inbox/bundle.part', 0600);
        $lock = fopen($this->directory.'/upload.lock', 'c+b');
        chmod($this->directory.'/upload.lock', 0600);
        flock($lock, LOCK_EX);
        try {
            try {
                $this->receive('refused');
                self::fail('Concurrent upload accepted.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('Another upload is active', $error->getMessage());
                self::assertSame('active', file_get_contents($this->directory.'/inbox/bundle.part'));
                self::assertFileDoesNotExist($this->directory.'/inbox/bundle.zip');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_existing_verified_bundle_is_not_overwritten_or_used_to_remove_a_partial(): void
    {
        file_put_contents($this->directory.'/inbox/bundle.zip', 'previous verified');
        file_put_contents($this->directory.'/inbox/bundle.part', 'preserve');
        chmod($this->directory.'/inbox/bundle.part', 0600);
        try {
            $this->receive('new');
            self::fail('Occupied inbox accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Verified inbox occupied', $error->getMessage());
            self::assertSame('previous verified', file_get_contents($this->directory.'/inbox/bundle.zip'));
            self::assertSame('preserve', file_get_contents($this->directory.'/inbox/bundle.part'));
        }
    }

    public function test_killed_receiver_releases_lock_and_next_upload_recovers_partial(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux process termination and flock recovery.');
        }
        $code = <<<'PHP'
$directory = $argv[1];
$lock = fopen($directory.'/upload.lock', 'c+b');
chmod($directory.'/upload.lock', 0600);
flock($lock, LOCK_EX);
file_put_contents($directory.'/inbox/bundle.part', 'interrupted');
chmod($directory.'/inbox/bundle.part', 0600);
echo "locked\n";
fflush(STDOUT);
sleep(120);
PHP;
        $receiver = new Process([PHP_BINARY, '-r', $code, $this->directory], timeout: 10);
        $receiver->start();
        try {
            self::assertTrue($receiver->waitUntil(fn (string $type, string $output): bool => str_contains($output, "locked\n")));
        } finally {
            $receiver->stop(0, 9);
        }
        $this->receive('after crash');
        self::assertSame('after crash', file_get_contents($this->directory.'/inbox/bundle.zip'));
        self::assertFileDoesNotExist($this->directory.'/inbox/bundle.part');
    }

    public function test_busy_upgrade_preserves_old_gate(): void
    {
        file_put_contents($this->directory.'/staging-gate.php', 'old');
        chmod($this->directory.'/staging-gate.php', 0600);
        $lock = fopen($this->directory.'/bootstrap.lock', 'c+b');
        chmod($this->directory.'/bootstrap.lock', 0600);
        flock($lock, LOCK_EX);
        try {
            try {
                (new \GateUpgrade)->upgrade($this->directory, hash('sha256', 'old'), 'new');
                self::fail('Active installer lock ignored.');
            } catch (\RuntimeException) {
                self::assertSame('old', file_get_contents($this->directory.'/staging-gate.php'));
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    #[DataProvider('unsafeGateFiles')]
    public function test_unsafe_upgrade_target_is_refused_without_replacement(string $name, string $kind): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux installation link and permissions contract.');
        }
        $old = 'old gate';
        $gatePath = $this->directory.'/staging-gate.php';
        file_put_contents($gatePath, $old);
        chmod($gatePath, 0600);
        $target = $this->directory.'/outside';
        file_put_contents($target, $old);
        chmod($target, 0600);
        $path = $this->directory.'/'.$name;
        if (file_exists($path)) {
            unlink($path);
        }
        match ($kind) {
            'symlink' => symlink($target, $path),
            'hardlink' => link($target, $path),
            'permissions' => file_put_contents($path, $old),
        };
        if ($kind === 'permissions') {
            chmod($path, 0644);
        }
        try {
            (new \GateUpgrade)->upgrade($this->directory, hash('sha256', $old), 'new gate');
            self::fail('Unsafe installation target accepted.');
        } catch (\RuntimeException) {
            self::assertSame($old, file_get_contents($target));
            self::assertSame($old, file_get_contents($gatePath));
            self::assertTrue(file_exists($path) || is_link($path));
        }
    }

    public static function unsafeGateFiles(): array
    {
        return [
            ['staging-gate.php', 'symlink'], ['bootstrap.lock', 'symlink'],
            ['staging-gate.php', 'hardlink'], ['bootstrap.lock', 'hardlink'],
            ['staging-gate.php', 'permissions'], ['bootstrap.lock', 'permissions'],
        ];
    }

    #[DataProvider('unsafeFiles')]
    public function test_unsafe_stale_or_lock_file_is_preserved_without_following_target(string $name, string $kind): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux ownership/link/permission contract.');
        }
        $target = $this->directory.'/outside';
        file_put_contents($target, 'preserve');
        chmod($target, 0600);
        $path = $this->directory.'/'.$name;
        match ($kind) {
            'symlink' => symlink($target, $path),
            'hardlink' => link($target, $path),
            'permissions' => file_put_contents($path, 'unsafe'),
        };
        if ($kind === 'permissions') {
            chmod($path, 0644);
        }
        try {
            $this->receive('refused');
            self::fail('Unsafe upload target accepted.');
        } catch (\RuntimeException) {
            self::assertSame('preserve', file_get_contents($target));
            self::assertTrue(file_exists($path) || is_link($path));
            self::assertFileDoesNotExist($this->directory.'/inbox/bundle.zip');
        }
    }

    public static function unsafeFiles(): array
    {
        return [
            ['inbox/bundle.part', 'symlink'], ['upload.lock', 'symlink'],
            ['inbox/bundle.part', 'hardlink'], ['upload.lock', 'hardlink'],
            ['inbox/bundle.part', 'permissions'], ['upload.lock', 'permissions'],
        ];
    }

    public function test_failed_hash_does_not_publish_and_retry_can_acquire_released_lock(): void
    {
        try {
            $this->receive('wrong bytes', str_repeat('a', 64));
            self::fail('Bad digest accepted.');
        } catch (\RuntimeException) {
            self::assertFileDoesNotExist($this->directory.'/inbox/bundle.zip');
        }
        $this->receive('retry');
        self::assertSame('retry', file_get_contents($this->directory.'/inbox/bundle.zip'));
    }

    public function test_gate_upgrade_preserves_authorizations_backs_up_expected_gate_and_is_repeatable(): void
    {
        $old = '<?php exit(64);';
        $new = '<?php exit(78);';
        file_put_contents($this->directory.'/staging-gate.php', $old);
        chmod($this->directory.'/staging-gate.php', 0600);
        file_put_contents($this->directory.'/authorized_keys', 'must not touch');
        $upgrade = new \GateUpgrade;
        self::assertSame('installed-upload-only', $upgrade->upgrade($this->directory, hash('sha256', $old), $new)['status']);
        self::assertSame($old, file_get_contents($this->directory.'/gate-before-'.hash('sha256', $old).'.php'));
        self::assertSame($new, file_get_contents($this->directory.'/staging-gate.php'));
        self::assertSame('must not touch', file_get_contents($this->directory.'/authorized_keys'));
        self::assertSame('already-installed', $upgrade->upgrade($this->directory, hash('sha256', $old), $new)['status']);
    }

    public function test_unexpected_gate_hash_is_refused_without_replacement_or_backup(): void
    {
        file_put_contents($this->directory.'/staging-gate.php', 'keep');
        chmod($this->directory.'/staging-gate.php', 0600);
        try {
            (new \GateUpgrade)->upgrade($this->directory, str_repeat('a', 64), 'refused');
            self::fail('Unexpected gate replaced.');
        } catch (\RuntimeException) {
            self::assertSame('keep', file_get_contents($this->directory.'/staging-gate.php'));
            self::assertFileDoesNotExist($this->directory.'/gate-before-'.str_repeat('a', 64).'.php');
        }
    }

    #[DataProvider('invalidCommands')]
    public function test_upload_gate_rejects_non_protocol_commands_without_echoing_them(string $command): void
    {
        $gate = new Process([PHP_BINARY, dirname(__DIR__, 2).'/tools/deploy/upload-gate.php'], env: ['SSH_ORIGINAL_COMMAND' => $command]);
        $gate->run();
        self::assertSame(64, $gate->getExitCode());
        self::assertSame('', $gate->getOutput());
        self::assertSame("Deployment command denied.\n", $gate->getErrorOutput());
    }

    public static function invalidCommands(): array
    {
        return [['whoami'], ['internal-sftp'], ['crm-staging-upload '.str_repeat('a', 64).'; whoami'], ['crm-staging-upload '.str_repeat('a', 64)."\n"], ['crm-staging-upload '.str_repeat('a', 63)], ['crm-staging-upload '.str_repeat('A', 64)], ['crm-staging-upload '.str_repeat('a', 64).' /home/caesar']];
    }

    public function test_generated_gate_and_installer_are_valid_self_contained_php(): void
    {
        $commandPath = $this->directory.'/upgrade.sh';
        $generator = new Process([PHP_BINARY, dirname(__DIR__, 2).'/tools/deploy/build-upload-bootstrap.php', str_repeat('a', 64), $commandPath]);
        $generator->mustRun();
        $shell = file_get_contents($commandPath);
        $installer = substr($shell, strpos($shell, "\n") + 1);
        $installer = substr($installer, 0, strrpos($installer, "\nCAESAR_UPLOAD_GATE\n"));
        file_put_contents($this->directory.'/installer.php', $installer);
        (new Process([PHP_BINARY, '-l', $this->directory.'/installer.php']))->mustRun();
        if (PHP_OS_FAMILY !== 'Linux' || ! function_exists('posix_geteuid') || posix_geteuid() === 0
            || realpath('/home/caesar') !== '/home/caesar' || fileowner('/home/caesar') !== posix_geteuid()) {
            $refusedInstaller = new Process([PHP_BINARY], input: $installer);
            $refusedInstaller->run();
            self::assertSame(78, $refusedInstaller->getExitCode());
            self::assertSame("Gate upgrade refused: expected caesar account and PHP8.4+ Linux.\n", $refusedInstaller->getErrorOutput());
        }
        self::assertSame(1, preg_match('~base64_decode\(\x27([^\x27]+)\x27~', $installer, $encoded));
        file_put_contents($this->directory.'/embedded-gate.php', base64_decode($encoded[1], true));
        (new Process([PHP_BINARY, '-l', $this->directory.'/embedded-gate.php']))->mustRun();
        self::assertStringNotContainsString('require_once', file_get_contents($this->directory.'/embedded-gate.php'));
        $gate = new Process([PHP_BINARY, $this->directory.'/embedded-gate.php'], env: ['SSH_ORIGINAL_COMMAND' => 'whoami']);
        $gate->run();
        self::assertSame(64, $gate->getExitCode());
    }

    private function receive(string $bytes, ?string $digest = null): void
    {
        $input = tmpfile();
        fwrite($input, $bytes);
        rewind($input);
        try {
            (new \UploadInbox)->receive($input, $this->directory, $digest ?? hash('sha256', $bytes));
        } finally {
            fclose($input);
        }
    }
}
