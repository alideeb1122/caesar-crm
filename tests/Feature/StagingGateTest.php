<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class StagingGateTest extends TestCase
{
    #[DataProvider('deniedCommands')]
    public function test_unapproved_ssh_commands_are_denied_without_echoing_input(string|false $command): void
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/tools/deploy/staging-gate.php'], env: ['SSH_ORIGINAL_COMMAND' => $command]);
        $process->run();

        self::assertSame(64, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertSame("Deployment command denied.\n", $process->getErrorOutput());
    }

    public static function deniedCommands(): array
    {
        return [
            'interactive shell' => [false],
            'empty command' => [''],
            'arbitrary shell' => ['sh'],
            'command injection' => ['crm-staging-probe; echo secret'],
            'newline injection' => ["crm-staging-probe\nwhoami"],
            'arguments' => ['crm-staging-probe --deploy'],
            'padded command' => [' crm-staging-probe'],
            'trailing newline' => ["crm-staging-probe\n"],
            'tab' => ["crm-staging-probe\t"],
            'different case' => ['CRM-STAGING-PROBE'],
            'file upload' => ['scp -t /home/caesar/public_html'],
            'subsystem' => ['internal-sftp'],
            'rsync' => ['rsync --server . /home/caesar'],
        ];
    }

    public function test_probe_reports_actual_runtime_readiness_without_booting_laravel(): void
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/tools/deploy/staging-gate.php'], env: ['SSH_ORIGINAL_COMMAND' => 'crm-staging-probe']);
        $process->run();
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(1, $report['protocol']);
        self::assertSame('probe-only', $report['mode']);
        self::assertSame(PHP_VERSION, $report['php']);
        self::assertSame($report['ready'] ? 0 : 78, $process->getExitCode());
        self::assertSame(PHP_VERSION_ID >= 80400 && $report['missing_extensions'] === [], $report['ready']);
        self::assertSame('', $process->getErrorOutput());
    }

    public function test_missing_cli_extensions_report_failure_instead_of_readiness(): void
    {
        // No php.ini/extension loading: exercise a real deficient interpreter.
        $process = new Process([PHP_BINARY, '-n', dirname(__DIR__, 2).'/tools/deploy/staging-gate.php'], env: ['SSH_ORIGINAL_COMMAND' => 'crm-staging-probe']);
        $process->run();
        $report = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(78, $process->getExitCode());
        self::assertFalse($report['ready']);
        self::assertContains('pdo_mysql', $report['missing_extensions']);
        self::assertSame('', $process->getErrorOutput());
    }
}
