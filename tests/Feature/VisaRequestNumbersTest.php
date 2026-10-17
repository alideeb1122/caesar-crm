<?php

namespace Tests\Feature;

use App\Visa\VisaRequestNumbers;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use OverflowException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class VisaRequestNumbersTest extends TestCase
{
    private function ciDatabase(): ConnectionInterface
    {
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Visa request numbers require isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'), 'Refusing a non-CI database.');
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'), 'Migration and test must use the same database.');
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        DB::purge('mariadb');

        return DB::connection('mariadb');
    }

    /** Reservations commit independently, so the isolated test sequence is restored afterwards for rollback gates. */
    private function withResetSequence(ConnectionInterface $database, callable $assertions): void
    {
        $before = (string) $database->table('visa_request_sequences')->where('id', 1)->value('next_value');
        $this->assertSame('1', $before, 'Tests start from the initialized sequence.');
        try {
            $assertions();
        } finally {
            while ($database->transactionLevel() > 0) {
                $database->rollBack();
            }
            $database->table('visa_request_sequences')->updateOrInsert(['id' => 1], ['next_value' => $before, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        }
    }

    public function test_numbers_are_global_sequential_and_padded_to_at_least_six_digits(): void
    {
        $database = $this->ciDatabase();
        $this->withResetSequence($database, function () use ($database): void {
            $numbers = new VisaRequestNumbers;
            $this->assertSame(['VIS-000001', 'VIS-000002'], [$numbers->reserve(), $numbers->reserve()]);
            $database->table('visa_request_sequences')->where('id', 1)->update(['next_value' => 999999]);
            $this->assertSame(['VIS-999999', 'VIS-1000000'], [$numbers->reserve(), $numbers->reserve()]);
        });
    }

    public function test_later_failure_leaves_a_gap_instead_of_reusing_a_number(): void
    {
        $database = $this->ciDatabase();
        $this->withResetSequence($database, function () use ($database): void {
            $numbers = new VisaRequestNumbers;
            $this->assertSame('VIS-000001', $numbers->reserve());
            try {
                $database->transaction(fn () => throw new RuntimeException('Request save failed.'));
                $this->fail('Expected the request save to fail.');
            } catch (RuntimeException $error) {
                $this->assertSame('Request save failed.', $error->getMessage());
            }
            $this->assertSame('VIS-000002', $numbers->reserve());
        });
    }

    public function test_it_refuses_to_reserve_inside_an_existing_transaction(): void
    {
        $database = $this->ciDatabase();
        $this->withResetSequence($database, function () use ($database): void {
            $database->beginTransaction();
            try {
                (new VisaRequestNumbers)->reserve();
                $this->fail('A nested reservation must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame('Reserve a visa request number before starting the request transaction.', $error->getMessage());
            }
            $database->rollBack();
            $this->assertSame('1', (string) $database->table('visa_request_sequences')->value('next_value'));
        });
    }

    public function test_missing_initialization_is_refused(): void
    {
        $database = $this->ciDatabase();
        $this->withResetSequence($database, function () use ($database): void {
            $database->table('visa_request_sequences')->delete();
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Visa request sequence has not been initialized.');
            (new VisaRequestNumbers)->reserve();
        });
    }

    public function test_it_refuses_signed_integer_overflow_without_advancing(): void
    {
        $database = $this->ciDatabase();
        $this->withResetSequence($database, function () use ($database): void {
            $database->table('visa_request_sequences')->where('id', 1)->update(['next_value' => PHP_INT_MAX - 1]);
            $numbers = new VisaRequestNumbers;
            $this->assertSame('VIS-'.(PHP_INT_MAX - 1), $numbers->reserve());
            try {
                $numbers->reserve();
                $this->fail('Expected an overflow to be rejected.');
            } catch (OverflowException $error) {
                $this->assertSame('Visa request sequence cannot be advanced safely.', $error->getMessage());
            }
            $this->assertSame((string) PHP_INT_MAX, (string) $database->table('visa_request_sequences')->value('next_value'));
        });
    }

    public function test_two_independent_processes_never_receive_the_same_number(): void
    {
        $database = $this->ciDatabase();
        $this->withResetSequence($database, function () use ($database): void {
            $script = <<<'PHP'
                require getcwd().'/vendor/autoload.php';
                $app = require getcwd().'/bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                fwrite(STDERR, "READY\n");
                echo (new App\Visa\VisaRequestNumbers)->reserve();
                PHP;
            $first = new Process([PHP_BINARY, '-r', $script], base_path());
            $second = new Process([PHP_BINARY, '-r', $script], base_path());
            $database->beginTransaction();
            $database->table('visa_request_sequences')->where('id', 1)->lockForUpdate()->first();
            try {
                $first->start();
                $second->start();
                $this->waitUntilReady($first);
                $this->waitUntilReady($second);
                usleep(400000);
                $this->assertTrue($first->isRunning(), $first->getErrorOutput());
                $this->assertTrue($second->isRunning(), $second->getErrorOutput());
            } finally {
                $database->rollBack();
            }
            $first->wait();
            $second->wait();
            $this->assertTrue($first->isSuccessful(), $first->getErrorOutput());
            $this->assertTrue($second->isSuccessful(), $second->getErrorOutput());
            $numbers = [$first->getOutput(), $second->getOutput()];
            sort($numbers);
            $this->assertSame(['VIS-000001', 'VIS-000002'], $numbers);
        });
    }

    private function waitUntilReady(Process $process): void
    {
        $deadline = microtime(true) + 10;
        while (! str_contains($process->getErrorOutput(), 'READY')) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Reservation process did not become ready: '.$process->getErrorOutput());
            }
            usleep(10000);
        }
    }
}
