<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/tools/deploy/TrustedActivation.php';

final class TrustedActivationBootstrapTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = str_replace('\\', '/', sys_get_temp_dir()).'/crm-trusted-command-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
    }

    #[DataProvider('modes')]
    public function test_generated_public_source_is_pinned_compilable_and_never_uploads_or_executes_downloads(string $mode): void
    {
        $args = $this->arguments($mode);
        $process = new Process($args);
        $process->mustRun();
        $metadata = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $command = file_get_contents($this->directory.'/command.txt');
        self::assertSame(hash('sha256', $command), $metadata['command_sha256']);
        self::assertStringStartsWith("/usr/local/bin/ea-php84 <<'CAESAR_TRUSTED_INSTALL'\n<?php\n", $command);
        self::assertSame(1, substr_count($command, "\nCAESAR_TRUSTED_INSTALL\n"));
        self::assertStringContainsString('TrustedActivation::assertTrustedRuntime();', $command);
        self::assertStringContainsString('/home/caesar', $command);
        self::assertStringContainsString(\TrustedActivation::OLD_SHA, $command);
        self::assertStringNotContainsString('require_once __DIR__', $command);
        self::assertStringNotContainsString('eval(', $command);
        self::assertStringNotContainsString('curl ', $command);
        self::assertStringNotContainsString('DB_PASSWORD=', $command);
        self::assertStringNotContainsString('BEGIN OPENSSH PRIVATE KEY', $command);
        $lines = explode("\n", $command);
        array_shift($lines);
        array_pop($lines);
        self::assertSame('CAESAR_TRUSTED_INSTALL', array_pop($lines));
        $php = implode("\n", $lines);
        self::assertSame(hash('sha256', $php), $metadata['tool_sha256']);
        file_put_contents($this->directory.'/compiled.php', $php);
        (new Process([PHP_BINARY, '-l', $this->directory.'/compiled.php']))->mustRun();
        if ($mode === 'park-old') {
            self::assertStringContainsString('$tool->park(TrustedActivation::OLD_SHA);', $php);
            self::assertNull($metadata['manifest_sha256']);
        } else {
            self::assertSame(hash_file('sha256', $this->directory.'/manifest.json'), $metadata['manifest_sha256']);
            self::assertStringContainsString('$tool->'.$mode.'($manifest, ', $php);
        }
    }

    public static function modes(): array
    {
        return [['park-old'], ['install'], ['upgrade']];
    }

    public function test_existing_command_output_is_never_overwritten(): void
    {
        $args = $this->arguments('park-old');
        file_put_contents($this->directory.'/command.txt', 'keep');
        $process = new Process($args);
        $process->run();
        self::assertFalse($process->isSuccessful());
        self::assertSame('keep', file_get_contents($this->directory.'/command.txt'));
    }

    public function test_manifest_commit_mismatch_creates_no_command(): void
    {
        $args = $this->arguments('install');
        $args[4] = str_repeat('b', 40);
        $process = new Process($args);
        $process->run();
        self::assertFalse($process->isSuccessful());
        self::assertFileDoesNotExist($this->directory.'/command.txt');
    }

    #[DataProvider('badManifests')]
    public function test_invalid_or_historical_manifest_is_rejected_before_install(array $change): void
    {
        $data = array_replace($this->manifest(), $change);
        $this->expectException(RuntimeException::class);
        \TrustedActivation::manifest(json_encode($data, JSON_THROW_ON_ERROR), str_repeat('a', 40));
    }

    public static function badManifests(): array
    {
        return [
            'schema' => [['schema' => 'other']],
            'commit' => [['source_commit' => str_repeat('b', 40)]],
            'dev dependencies' => [['dependencies' => 'dev']],
            'bytes string' => [['bundle_bytes' => '123']],
            'oversized' => [['bundle_bytes' => 64 * 1024 * 1024 + 1]],
            'zero' => [['bundle_bytes' => 0]],
            'uppercase hash' => [['bundle_sha256' => str_repeat('A', 64)]],
            'non-string lock hash' => [['composer_lock_sha256' => []]],
            'historical' => [['bundle_sha256' => \TrustedActivation::OLD_SHA]],
        ];
    }

    public function test_entry_refuses_non_caesar_and_forced_ssh_without_touching_fixed_server_paths(): void
    {
        $previous = getenv('SSH_ORIGINAL_COMMAND');
        putenv('SSH_ORIGINAL_COMMAND=crm-staging-probe');
        try {
            $this->expectException(RuntimeException::class);
            \TrustedActivation::assertTrustedRuntime();
        } finally {
            putenv($previous === false ? 'SSH_ORIGINAL_COMMAND' : 'SSH_ORIGINAL_COMMAND='.$previous);
        }
    }

    private function arguments(string $mode): array
    {
        $args = [PHP_BINARY, dirname(__DIR__, 2).'/tools/deploy/build-trusted-bootstrap.php', $mode];
        if ($mode === 'install' || $mode === 'upgrade') {
            file_put_contents($this->directory.'/manifest.json', json_encode($this->manifest(), JSON_THROW_ON_ERROR));
            $args[] = $this->directory.'/manifest.json';
            $args[] = str_repeat('a', 40);
        }
        $args[] = $this->directory.'/command.txt';

        return $args;
    }

    private function manifest(): array
    {
        return [
            'schema' => 'caesar-crm-release.v1', 'source_commit' => str_repeat('a', 40),
            'dependencies' => 'locked-production-no-dev', 'bundle_bytes' => 123,
            'bundle_sha256' => str_repeat('b', 64), 'composer_lock_sha256' => str_repeat('c', 64),
        ];
    }
}
