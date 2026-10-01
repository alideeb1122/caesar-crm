<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/tools/deploy/BootstrapInstaller.php';

final class StagingBootstrapTest extends TestCase
{
    private const PUBLIC_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFH3LtNqIlmdsGfZfmvVbub+mzUxK5kvCT2kT6d9HdIr caesar-crm-staging-deploy';

    private string $home;

    protected function setUp(): void
    {
        $this->home = str_replace('\\', '/', sys_get_temp_dir()).'/crm-bootstrap-test-'.bin2hex(random_bytes(8));
        mkdir($this->home, 0700);
        mkdir($this->home.'/.ssh', 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->home);
    }

    public function test_install_preserves_existing_keys_and_creates_backup_and_is_repeatable(): void
    {
        $original = "# keep this comment\nssh-ed25519 unrelated-key older-user";
        file_put_contents($this->home.'/.ssh/authorized_keys', $original);
        chmod($this->home.'/.ssh/authorized_keys', 0600);
        $installer = new \BootstrapInstaller;
        $gate = file_get_contents(dirname(__DIR__, 2).'/tools/deploy/staging-gate.php');
        $result = $installer->install($this->home, '/usr/local/bin/ea-php84', $gate, self::PUBLIC_KEY);
        $keys = file_get_contents($this->home.'/.ssh/authorized_keys');

        self::assertSame('installed-probe-only', $result['status']);
        self::assertSame($original, file_get_contents($result['backup']));
        self::assertStringStartsWith($original."\n", $keys);
        self::assertStringContainsString('restrict,command="/usr/local/bin/ea-php84 '.$this->home.'/.caesar-crm-deploy/staging-gate.php" '.self::PUBLIC_KEY."\n", $keys);
        self::assertSame($gate, file_get_contents($this->home.'/.caesar-crm-deploy/staging-gate.php'));
        $again = $installer->install($this->home, '/usr/local/bin/ea-php84', $gate, self::PUBLIC_KEY);
        self::assertSame('already-installed', $again['status']);
        self::assertNull($again['backup']);
        self::assertSame($keys, file_get_contents($this->home.'/.ssh/authorized_keys'));
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0600, fileperms($this->home.'/.ssh/authorized_keys') & 0777);
        }
    }

    public function test_fresh_install_authorizes_only_the_restricted_key(): void
    {
        $result = (new \BootstrapInstaller)->install($this->home, '/usr/local/bin/ea-php84', '<?php exit(64);', self::PUBLIC_KEY);

        self::assertNull($result['backup']);
        self::assertSame(1, substr_count(file_get_contents($this->home.'/.ssh/authorized_keys'), self::PUBLIC_KEY));
        self::assertStringStartsWith('restrict,command=', file_get_contents($this->home.'/.ssh/authorized_keys'));
    }

    #[DataProvider('unexpectedAuthorizations')]
    public function test_unexpected_authorization_is_rejected_without_changing_keys_or_installing_gate(string $existing): void
    {
        file_put_contents($this->home.'/.ssh/authorized_keys', $existing);
        chmod($this->home.'/.ssh/authorized_keys', 0600);
        try {
            (new \BootstrapInstaller)->install($this->home, '/usr/local/bin/ea-php84', '<?php exit(64);', self::PUBLIC_KEY);
            self::fail('Unexpected authorization accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('unexpected authorization', $error->getMessage());
        }
        self::assertSame($existing, file_get_contents($this->home.'/.ssh/authorized_keys'));
        self::assertFileDoesNotExist($this->home.'/.caesar-crm-deploy/staging-gate.php');
    }

    public static function unexpectedAuthorizations(): array
    {
        return [
            'unrestricted' => [self::PUBLIC_KEY."\n"],
            'different restriction' => ['restrict,command="sh" '.self::PUBLIC_KEY."\n"],
            'duplicate authorization' => [self::PUBLIC_KEY."\n".self::PUBLIC_KEY."\n"],
        ];
    }

    public function test_existing_different_gate_is_not_overwritten_or_authorized(): void
    {
        mkdir($this->home.'/.caesar-crm-deploy', 0700);
        file_put_contents($this->home.'/.caesar-crm-deploy/staging-gate.php', 'unexpected gate');
        chmod($this->home.'/.caesar-crm-deploy/staging-gate.php', 0600);
        $this->expectExceptionMessage('Unexpected gate exists');
        try {
            (new \BootstrapInstaller)->install($this->home, '/usr/local/bin/ea-php84', '<?php exit(64);', self::PUBLIC_KEY);
        } finally {
            self::assertSame('unexpected gate', file_get_contents($this->home.'/.caesar-crm-deploy/staging-gate.php'));
            self::assertFileDoesNotExist($this->home.'/.ssh/authorized_keys');
        }
    }

    public function test_hard_linked_authorized_keys_are_rejected_without_modifying_original(): void
    {
        file_put_contents($this->home.'/untouched', 'keep');
        chmod($this->home.'/untouched', 0600);
        if (! link($this->home.'/untouched', $this->home.'/.ssh/authorized_keys')) {
            self::fail('This test requires real filesystem hard links.');
        }
        $this->expectExceptionMessage('Hard-linked');
        try {
            (new \BootstrapInstaller)->install($this->home, '/usr/local/bin/ea-php84', '<?php exit(64);', self::PUBLIC_KEY);
        } finally {
            self::assertSame('keep', file_get_contents($this->home.'/untouched'));
            self::assertFileDoesNotExist($this->home.'/.caesar-crm-deploy/staging-gate.php');
        }
    }

    public function test_generated_payload_is_valid_php_and_refuses_the_wrong_host_without_writing(): void
    {
        file_put_contents($this->home.'/deploy.pub', self::PUBLIC_KEY);
        $output = $this->home.'/bootstrap.sh';
        $builder = new Process([PHP_BINARY, dirname(__DIR__, 2).'/tools/deploy/build-bootstrap.php', $this->home.'/deploy.pub', $output]);
        $builder->mustRun();
        $command = file_get_contents($output);
        $payload = substr($command, strpos($command, "\n") + 1);
        $payload = substr($payload, 0, strrpos($payload, "\nCAESAR_CRM_BOOTSTRAP"));
        file_put_contents($this->home.'/payload.php', $payload);
        $lint = new Process([PHP_BINARY, '-l', $this->home.'/payload.php']);
        $lint->mustRun();
        // Same stdin execution as the generated shell heredoc (STDERR is not defined).
        $run = new Process([PHP_BINARY]);
        $run->setInput($payload);
        $run->run();

        self::assertStringStartsWith("/usr/local/bin/ea-php84 <<'CAESAR_CRM_BOOTSTRAP'\n<?php", $command);
        self::assertSame(78, $run->getExitCode());
        self::assertStringContainsString('Bootstrap refused:', $run->getErrorOutput());
    }

    public function test_symlinked_ssh_directory_is_rejected_without_modifying_link_destination(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Unix symlink/permission behavior is exercised in Linux CI, not Windows ACLs.');
        }
        rmdir($this->home.'/.ssh');
        mkdir($this->home.'/untouched', 0700);
        symlink($this->home.'/untouched', $this->home.'/.ssh');
        $this->expectExceptionMessage('Symlink');
        try {
            (new \BootstrapInstaller)->install($this->home, '/usr/local/bin/ea-php84', '<?php exit(64);', self::PUBLIC_KEY);
        } finally {
            self::assertFileDoesNotExist($this->home.'/untouched/authorized_keys');
        }
    }

    public function test_group_writable_authorized_keys_are_refused_without_authorizing(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Unix mode enforcement is exercised in Linux CI, not Windows ACLs.');
        }
        file_put_contents($this->home.'/.ssh/authorized_keys', 'keep');
        chmod($this->home.'/.ssh/authorized_keys', 0660);
        $this->expectExceptionMessage('write permissions');
        try {
            (new \BootstrapInstaller)->install($this->home, '/usr/local/bin/ea-php84', '<?php exit(64);', self::PUBLIC_KEY);
        } finally {
            self::assertSame('keep', file_get_contents($this->home.'/.ssh/authorized_keys'));
            self::assertFileDoesNotExist($this->home.'/.caesar-crm-deploy/staging-gate.php');
        }
    }
}
