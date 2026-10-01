<?php

namespace Tests\Feature;

use App\Identity\AccountCodeReservation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AccountCodeReservationTest extends TestCase
{
    private function ciDatabase(): ConnectionInterface
    {
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Account code reservation requires isolated MariaDB CI.');
        }

        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'), 'Refusing a non-CI database.');
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'), 'Migration and test must use the same database.');

        config()->set('database.connections.mariadb', array_merge(
            config('database.connections.mariadb'),
            [
                'url' => null,
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'),
                'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
        ));
        DB::purge('mariadb');

        return DB::connection('mariadb');
    }

    public function test_it_reserves_distinct_permanent_codes_in_each_namespace(): void
    {
        $database = $this->ciDatabase();
        $this->withResetCounters($database, function (): void {
            $reservation = new AccountCodeReservation;

            $this->assertSame('CR-0001', $reservation->reserve('CR'));
            $this->assertSame('CR-0002', $reservation->reserve('CR'));
            $this->assertSame('HR-0001', $reservation->reserve('HR'));
            $this->assertSame('OWN-0001', $reservation->reserve('OWN'));
        });
    }

    public function test_later_transaction_failure_cannot_reuse_a_reserved_code(): void
    {
        $database = $this->ciDatabase();
        $this->withResetCounters($database, function () use ($database): void {
            $reservation = new AccountCodeReservation;
            $this->assertSame('CR-0001', $reservation->reserve('CR'));

            try {
                $database->transaction(fn () => throw new RuntimeException('Account creation failed.'));
                $this->fail('Expected account creation to fail.');
            } catch (RuntimeException $error) {
                $this->assertSame('Account creation failed.', $error->getMessage());
            }

            $this->assertSame('CR-0002', $reservation->reserve('CR'));
        });
    }

    public function test_it_refuses_to_reserve_inside_an_existing_transaction(): void
    {
        $database = $this->ciDatabase();
        $database->beginTransaction();
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('before starting the account creation transaction');
            (new AccountCodeReservation)->reserve('CR');
        } finally {
            $database->rollBack();
        }
    }

    public function test_it_refuses_unknown_namespaces_without_advancing_a_counter(): void
    {
        $database = $this->ciDatabase();
        $before = (string) $database->table('account_code_sequences')->where('namespace', 'CR')->value('next_value');

        try {
            (new AccountCodeReservation)->reserve('cr');
            $this->fail('Expected an unknown namespace to be rejected.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Unknown account code namespace.', $error->getMessage());
        }

        $this->assertSame($before, (string) $database->table('account_code_sequences')->where('namespace', 'CR')->value('next_value'));
    }

    public function test_it_keeps_the_four_digit_minimum_and_refuses_signed_integer_overflow(): void
    {
        $database = $this->ciDatabase();
        $this->withResetCounters($database, function () use ($database): void {
            $database->table('account_code_sequences')->where('namespace', 'CR')->update(['next_value' => 9999]);
            $reservation = new AccountCodeReservation;
            $this->assertSame('CR-9999', $reservation->reserve('CR'));
            $this->assertSame('CR-10000', $reservation->reserve('CR'));

            $database->table('account_code_sequences')->where('namespace', 'CR')->update(['next_value' => PHP_INT_MAX - 1]);
            $this->assertSame('CR-'.(PHP_INT_MAX - 1), $reservation->reserve('CR'));
            try {
                $reservation->reserve('CR');
                $this->fail('Expected an overflow to be rejected.');
            } catch (OverflowException $error) {
                $this->assertSame('Account code sequence cannot be advanced safely.', $error->getMessage());
            }
            $this->assertSame((string) PHP_INT_MAX, (string) $database->table('account_code_sequences')->where('namespace', 'CR')->value('next_value'));
        });
    }

    public function test_two_independent_processes_never_receive_the_same_code(): void
    {
        $database = $this->ciDatabase();
        $this->withResetCounters($database, function () use ($database): void {
            $script = <<<'PHP'
                require getcwd().'/vendor/autoload.php';
                $app = require getcwd().'/bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                fwrite(STDERR, "READY\n");
                echo (new App\Identity\AccountCodeReservation)->reserve('CR');
                PHP;

            $first = new Process([PHP_BINARY, '-r', $script], base_path());
            $second = new Process([PHP_BINARY, '-r', $script], base_path());
            $database->beginTransaction();
            $database->table('account_code_sequences')->where('namespace', 'CR')->lockForUpdate()->first();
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
            $codes = [$first->getOutput(), $second->getOutput()];
            sort($codes);
            $this->assertSame(['CR-0001', 'CR-0002'], $codes);
        });
    }

    public function test_initialization_rollback_refuses_after_any_reservation(): void
    {
        $database = $this->ciDatabase();
        $this->withResetCounters($database, function () use ($database): void {
            (new AccountCodeReservation)->reserve('CR');
            $migration = require database_path('migrations/2026_09_30_000005_initialize_account_code_sequences.php');

            try {
                $migration->down();
                $this->fail('Expected rollback after a reservation to be refused.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Cannot roll back account code initialization', $error->getMessage());
            }

            $this->assertSame(3, $database->table('account_code_sequences')->count());
            $this->assertSame('2', (string) $database->table('account_code_sequences')->where('namespace', 'CR')->value('next_value'));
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

    private function withResetCounters(ConnectionInterface $database, callable $assertions): void
    {
        $before = $database->table('account_code_sequences')->pluck('next_value', 'namespace')->all();
        try {
            $assertions();
        } finally {
            foreach ($before as $namespace => $nextValue) {
                $database->table('account_code_sequences')->where('namespace', $namespace)->update(['next_value' => $nextValue]);
            }
        }
    }
}
