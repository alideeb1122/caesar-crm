<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/tools/deploy/BundleReceiver.php';

final class BundleReceiverTest extends TestCase
{
    private string $inbox;

    protected function setUp(): void
    {
        $this->inbox = str_replace('\\', '/', sys_get_temp_dir()).'/crm-inbox-test-'.bin2hex(random_bytes(8));
        mkdir($this->inbox, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->inbox);
    }

    public function test_verified_bytes_are_published_once_and_existing_bundle_is_preserved(): void
    {
        $payload = '<?php throw new Exception("never execute");';
        $this->receivePayload($payload, hash('sha256', $payload));
        self::assertSame($payload, file_get_contents($this->inbox.'/bundle.zip'));
        self::assertFileDoesNotExist($this->inbox.'/bundle.part');
        if (PHP_OS_FAMILY === 'Linux') {
            self::assertSame(0600, fileperms($this->inbox.'/bundle.zip') & 0777);
        }
        $this->expectExceptionMessage('already contains a bundle');
        $this->receivePayload('replacement', hash('sha256', 'replacement'));
    }

    #[DataProvider('invalidPayloads')]
    public function test_empty_corrupt_or_truncated_input_is_removed_without_publication(string $payload, string $expected): void
    {
        try {
            $this->receivePayload($payload, hash('sha256', $expected));
            self::fail('Invalid transport accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('mismatched bundle', $error->getMessage());
        }
        self::assertFileDoesNotExist($this->inbox.'/bundle.zip');
        self::assertFileDoesNotExist($this->inbox.'/bundle.part');
    }

    public static function invalidPayloads(): array
    {
        return ['empty' => ['', ''], 'corrupt' => ['wrong', 'right'], 'truncated' => ['par', 'partial']];
    }

    public function test_invalid_digest_is_rejected_before_creating_files(): void
    {
        $this->expectExceptionMessage('Invalid bundle SHA256');
        try {
            $this->receivePayload('payload', '../../escape');
        } finally {
            self::assertSame([], array_values(array_diff(scandir($this->inbox), ['.', '..'])));
        }
    }

    public function test_existing_partial_upload_is_not_changed_or_deleted(): void
    {
        file_put_contents($this->inbox.'/bundle.part', 'other upload');
        $this->expectExceptionMessage('Inbox busy');
        try {
            $this->receivePayload('new upload', hash('sha256', 'new upload'));
        } finally {
            self::assertSame('other upload', file_get_contents($this->inbox.'/bundle.part'));
            self::assertFileDoesNotExist($this->inbox.'/bundle.zip');
        }
    }

    #[DataProvider('sizes')]
    public function test_archive_size_boundary_is_enforced(int $extra, bool $accepted): void
    {
        $input = tmpfile();
        try {
            $chunk = str_repeat('a', 65536);
            for ($bytes = 0; $bytes < \BundleReceiver::MAX_BYTES; $bytes += strlen($chunk)) {
                fwrite($input, $chunk);
            }
            fwrite($input, str_repeat('b', $extra));
            rewind($input);
            $digest = hash_init('sha256');
            hash_update_stream($digest, $input);
            rewind($input);
            try {
                (new \BundleReceiver)->receive($input, $this->inbox, hash_final($digest), $this->deadline());
                self::assertTrue($accepted, 'Oversized input accepted.');
                self::assertSame(\BundleReceiver::MAX_BYTES, filesize($this->inbox.'/bundle.zip'));
            } catch (RuntimeException $error) {
                self::assertFalse($accepted, $error->getMessage());
                self::assertStringContainsString('exceeds 64 MiB', $error->getMessage());
                self::assertFileDoesNotExist($this->inbox.'/bundle.zip');
            }
            self::assertFileDoesNotExist($this->inbox.'/bundle.part');
        } finally {
            fclose($input);
        }
    }

    public static function sizes(): array
    {
        return ['exact cap' => [0, true], 'one byte over' => [1, false]];
    }

    #[DataProvider('stalledInputs')]
    public function test_stalled_socket_is_bounded_by_total_deadline_and_partial_is_removed(string $payload): void
    {
        $pair = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            self::fail('Cannot create real input socket pair.');
        }
        $started = hrtime(true) / 1e9;
        try {
            if ($payload !== '') {
                fwrite($pair[1], $payload);
            }
            (new \BundleReceiver)->receive($pair[0], $this->inbox, hash('sha256', $payload), $started + 0.15);
            self::fail('Stalled input accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('deadline exceeded', $error->getMessage());
            self::assertLessThan(2, hrtime(true) / 1e9 - $started);
            self::assertFileDoesNotExist($this->inbox.'/bundle.part');
            self::assertFileDoesNotExist($this->inbox.'/bundle.zip');
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public static function stalledInputs(): array
    {
        return ['no bytes' => [''], 'matching bytes without EOF' => ['payload']];
    }

    public function test_linux_cli_receives_pipe_bytes_and_reports_only_transport_success(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Deployment stdin pipe harness is Linux-only.');
        }
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/tools/deploy/receive-bundle.php', $this->inbox, hash('sha256', 'payload')]);
        $process->setInput('payload');
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('not extracted or activated', $process->getOutput());
        self::assertSame('payload', file_get_contents($this->inbox.'/bundle.zip'));
    }

    #[DataProvider('pipeOutcomes')]
    public function test_linux_multichunk_pipe_requires_eof_before_deadline(bool $stall): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Unix process pipes require Linux.');
        }
        $writer = 'for ($i=0;$i<5;$i++) { fwrite(STDOUT,str_repeat("a",30000)); usleep(10000); }';
        if ($stall) {
            $writer .= 'usleep(600000);';
        }
        $child = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $writer], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            $readable = [$pipes[1]];
            $writable = $exceptional = [];
            self::assertSame(1, stream_select($readable, $writable, $exceptional, 5), 'Writer did not start.');
            try {
                (new \BundleReceiver)->receive($pipes[1], $this->inbox, hash('sha256', str_repeat('a', 150000)), hrtime(true) / 1e9 + 0.3);
                self::assertFalse($stall, 'Pipe without EOF accepted.');
                self::assertSame(150000, filesize($this->inbox.'/bundle.zip'));
            } catch (RuntimeException $error) {
                self::assertTrue($stall, $error->getMessage());
                self::assertStringContainsString('deadline exceeded', $error->getMessage());
                self::assertFileDoesNotExist($this->inbox.'/bundle.zip');
            }
            self::assertFileDoesNotExist($this->inbox.'/bundle.part');
        } finally {
            fclose($pipes[1]);
            proc_close($child);
        }
    }

    public static function pipeOutcomes(): array
    {
        return ['writer exits' => [false], 'writer stalls after bytes' => [true]];
    }

    public function test_linux_concurrent_destination_is_not_replaced_during_publication(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Unix process pipes require Linux.');
        }
        $input = new InputStream;
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/tools/deploy/receive-bundle.php', $this->inbox, hash('sha256', 'payload')]);
        $process->setInput($input);
        $process->setTimeout(5);
        $process->start();
        $input->write('payload');
        try {
            $deadline = hrtime(true) / 1e9 + 2;
            while ($process->isRunning() && ! file_exists($this->inbox.'/bundle.part') && hrtime(true) / 1e9 < $deadline) {
                usleep(10000);
            }
            self::assertFileExists($this->inbox.'/bundle.part');
            file_put_contents($this->inbox.'/bundle.zip', 'other bundle');
            $input->close();
            $process->wait();
            self::assertSame(78, $process->getExitCode(), $process->getErrorOutput());
            self::assertSame('other bundle', file_get_contents($this->inbox.'/bundle.zip'));
            self::assertFileDoesNotExist($this->inbox.'/bundle.part');
        } finally {
            $input->close();
            $process->stop();
        }
    }

    public function test_linux_dangling_bundle_symlink_is_refused_before_receiving(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Unix symlinks require Linux.');
        }
        symlink($this->inbox.'/missing', $this->inbox.'/bundle.zip');
        $this->expectExceptionMessage('already contains a bundle');
        try {
            $this->receivePayload('payload', hash('sha256', 'payload'));
        } finally {
            self::assertTrue(is_link($this->inbox.'/bundle.zip'));
            self::assertFileDoesNotExist($this->inbox.'/bundle.part');
        }
    }

    public function test_linux_rejects_shared_directory_and_symlink_without_writing(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Unix ownership, modes and symlinks require Linux.');
        }
        chmod($this->inbox, 0755);
        try {
            $this->receivePayload('payload', hash('sha256', 'payload'));
            self::fail('Public directory accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('must be private', $error->getMessage());
        }
        chmod($this->inbox, 0700);
        symlink($this->inbox, $this->inbox.'-link');
        $input = tmpfile();
        try {
            $this->expectExceptionMessage('canonical private directory');
            (new \BundleReceiver)->receive($input, $this->inbox.'-link', hash('sha256', ''), $this->deadline());
        } finally {
            fclose($input);
            unlink($this->inbox.'-link');
            self::assertFileDoesNotExist($this->inbox.'/bundle.part');
        }
    }

    private function receivePayload(string $payload, string $digest): void
    {
        $input = tmpfile();
        try {
            fwrite($input, $payload);
            rewind($input);
            (new \BundleReceiver)->receive($input, $this->inbox, $digest, $this->deadline());
        } finally {
            fclose($input);
        }
    }

    private function deadline(): float
    {
        return hrtime(true) / 1e9 + \BundleReceiver::TIMEOUT_SECONDS;
    }
}
