<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerBootstrap;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FirstOwnerBootstrapTest extends TestCase
{
    private function ciDatabase(): ConnectionInterface
    {
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Owner bootstrap requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        DB::purge('mariadb');

        return DB::connection('mariadb');
    }

    private function createOwner(string $database = 'crm_ci_test'): array
    {
        return app(FirstOwnerBootstrap::class)->create($database, ' المالك ', ' Owner ', ' OWNER@example.test ', 'ar');
    }

    private function isolated(callable $assertions): void
    {
        $database = $this->ciDatabase();
        $this->assertSame(0, $database->table('users')->count(), 'Bootstrap tests require an empty disposable database.');
        $this->assertSame(0, $database->table('roles')->count());
        $before = $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        try {
            $assertions($database);
        } finally {
            while ($database->transactionLevel() > 0) {
                $database->rollBack();
            }
            $database->table('owner_bootstrap')->where('id', 1)->update(['owner_user_id' => null, 'completed_at' => null]);
            $database->table('users')->delete();
            $database->table('roles')->delete();
            $database->table('account_code_sequences')->where('namespace', 'OWN')->update(['next_value' => $before]);
        }
    }

    public function test_it_creates_a_pending_owner_and_permanently_closes_the_guard(): void
    {
        $this->isolated(function ($database): void {
            $credentials = $this->createOwner();
            $user = $database->table('users')->first();
            $guard = $database->table('owner_bootstrap')->first();
            $this->assertMatchesRegularExpression('/^OWN-[0-9]{4,}$/', $credentials['account_code']);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/', $credentials['temporary_password']);
            $this->assertSame($credentials['account_code'], $user->account_code);
            $this->assertTrue(Hash::check($credentials['temporary_password'], $user->password_hash));
            $this->assertNotSame($credentials['temporary_password'], $user->password_hash);
            $this->assertSame('pending_first_login', $user->status);
            $this->assertSame(1, (int) $user->must_change_password);
            $this->assertSame('owner@example.test', $user->recovery_email);
            $this->assertSame('المالك', $user->display_name_ar);
            $this->assertSame('Owner', $user->display_name_en);
            $this->assertSame('ar', $user->preferred_locale);
            foreach (['current_department_id', 'created_by_user_id', 'recovery_email_verified_at', 'password_changed_at', 'previous_user_id', 'locked_until'] as $field) {
                $this->assertNull($user->$field);
            }
            $this->assertSame(0, (int) $user->failed_login_attempts);
            $this->assertSame($user->id, $guard->owner_user_id);
            $this->assertNotNull($guard->completed_at);
            $this->assertSame('owner', $database->table('roles')->value('key'));
            $this->assertSame(1, (int) $database->table('roles')->value('is_system'));
            $seconds = $database->selectOne('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), temporary_password_expires_at) AS seconds FROM users')->seconds;
            $this->assertGreaterThan(86390, (int) $seconds);
            $this->assertLessThanOrEqual(86400, (int) $seconds);
            $counter = $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
            try {
                $this->createOwner();
                $this->fail('A completed bootstrap must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame('Owner bootstrap is closed.', $error->getMessage());
            }
            $this->assertSame($counter, $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value'));
            $this->assertSame(1, $database->table('users')->count());
        });
    }

    public function test_invalid_input_and_wrong_target_do_not_consume_a_code(): void
    {
        $this->isolated(function ($database): void {
            $counter = $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
            foreach ([['', 'Owner', 'a@example.test', 'ar'], ['مالك', str_repeat('x', 161), 'a@example.test', 'en'], ['مالك', 'Owner', 'invalid', 'ar'], ['مالك', 'Owner', 'a@example.test', 'fr']] as $input) {
                try {
                    app(FirstOwnerBootstrap::class)->create('crm_ci_test', ...$input);
                    $this->fail('Invalid identity must be refused.');
                } catch (InvalidArgumentException) {
                    $this->assertSame(0, $database->table('users')->count());
                }
            }
            try {
                $this->createOwner('another_database');
                $this->fail('Wrong target must be refused.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('explicitly confirmed', $error->getMessage());
            }
            $this->assertSame($counter, $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value'));
        });
    }

    public function test_existing_users_close_even_an_open_guard(): void
    {
        $this->isolated(function ($database): void {
            $this->createOwner();
            $database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
            $counter = $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
            try {
                $this->createOwner();
                $this->fail('Existing users must close bootstrap.');
            } catch (RuntimeException $error) {
                $this->assertSame('Owner bootstrap is closed.', $error->getMessage());
            }
            $this->assertSame($counter, $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value'));
        });
    }

    public function test_transaction_failure_leaves_the_guard_open_but_never_reuses_the_code(): void
    {
        $this->isolated(function ($database): void {
            $database->table('roles')->insert(['key' => 'owner', 'name_ar' => 'المالك', 'name_en' => 'Owner', 'is_system' => 0, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            $before = (int) $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
            try {
                $this->createOwner();
                $this->fail('A non-system role must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame('Owner role must be a system role.', $error->getMessage());
            }
            $this->assertSame(0, $database->table('users')->count());
            $this->assertNull($database->table('owner_bootstrap')->value('owner_user_id'));
            $this->assertNull($database->table('owner_bootstrap')->value('completed_at'));
            $this->assertSame($before + 1, (int) $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value'));
        });
    }

    public function test_completed_bootstrap_migration_cannot_be_rolled_back(): void
    {
        $this->isolated(function ($database): void {
            $this->createOwner();
            $migration = require database_path('migrations/2026_09_30_000006_create_owner_bootstrap_table.php');
            config()->set('database.default', 'mariadb');
            try {
                $migration->down();
                $this->fail('Completed bootstrap rollback must be refused.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Cannot roll back', $error->getMessage());
            }
            $this->assertSame(1, $database->table('owner_bootstrap')->count());
        });
    }

    public function test_failure_to_complete_guard_rolls_back_the_user_and_role(): void
    {
        $this->isolated(function ($database): void {
            $database->unprepared("CREATE TRIGGER reject_bootstrap_completion BEFORE UPDATE ON owner_bootstrap FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test completion failure'");
            try {
                try {
                    $this->createOwner();
                    $this->fail('Completion failure must roll back account creation.');
                } catch (QueryException $error) {
                    $this->assertSame('45000', $error->errorInfo[0]);
                }
                $this->assertSame(0, $database->table('users')->count());
                $this->assertSame(0, $database->table('roles')->count());
                $this->assertNull($database->table('owner_bootstrap')->value('owner_user_id'));
                $this->assertNull($database->table('owner_bootstrap')->value('completed_at'));
            } finally {
                $database->unprepared('DROP TRIGGER reject_bootstrap_completion');
            }
        });
    }

    public function test_guard_constraints_reject_second_row_and_partial_completion(): void
    {
        $this->isolated(function ($database): void {
            foreach ([fn () => $database->table('owner_bootstrap')->insert(['id' => 2]), fn () => $database->table('owner_bootstrap')->update(['completed_at' => DB::raw('UTC_TIMESTAMP(6)')])] as $invalidWrite) {
                try {
                    $invalidWrite();
                    $this->fail('Guard constraint must reject invalid state.');
                } catch (QueryException $error) {
                    $this->assertSame(4025, $error->errorInfo[1]);
                }
            }
            $this->assertSame(1, $database->table('owner_bootstrap')->count());
            $this->assertNull($database->table('owner_bootstrap')->value('completed_at'));
        });
    }

    public function test_concurrent_bootstraps_create_exactly_one_owner(): void
    {
        $this->isolated(function ($database): void {
            $script = <<<'PHP'
                require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                fwrite(STDERR, "READY\n");
                try {
                    $app->make(App\Identity\FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
                    echo 'CREATED';
                } catch (RuntimeException $error) {
                    if ($error->getMessage() !== 'Owner bootstrap is closed.') { throw $error; }
                    echo 'CLOSED';
                }
                PHP;
            $processes = [new Process([PHP_BINARY, '-r', $script], base_path()), new Process([PHP_BINARY, '-r', $script], base_path())];
            $before = (int) $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
            config()->set('database.connections.bootstrap_observer', config('database.connections.mariadb'));
            $observer = DB::connection('bootstrap_observer');
            $database->beginTransaction();
            $database->table('owner_bootstrap')->where('id', 1)->lockForUpdate()->first();
            try {
                foreach ($processes as $process) {
                    $process->setTimeout(20)->start();
                    $deadline = microtime(true) + 10;
                    while (! str_contains($process->getErrorOutput(), 'READY')) {
                        if (! $process->isRunning() || microtime(true) > $deadline) {
                            $this->fail('Bootstrap worker did not become ready.');
                        }
                        usleep(10000);
                    }
                }
                // Force both workers past durable reservation while the parent holds the guard lock.
                $deadline = microtime(true) + 10;
                while ((int) $observer->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value') < $before + 2) {
                    if (microtime(true) > $deadline) {
                        $this->fail('Both workers must reserve their codes before releasing the guard.');
                    }
                    usleep(10000);
                }
                $database->commit();
                $outputs = [];
                foreach ($processes as $process) {
                    $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                    $outputs[] = $process->getOutput();
                }
                sort($outputs);
                $this->assertSame(['CLOSED', 'CREATED'], $outputs);
                $this->assertSame(1, $database->table('users')->count());
                $this->assertSame($database->table('users')->value('id'), $database->table('owner_bootstrap')->value('owner_user_id'));
            } finally {
                DB::purge('bootstrap_observer');
                foreach ($processes as $process) {
                    if ($process->isRunning()) {
                        $process->stop();
                    }
                }
            }
        });
    }

    public function test_non_interactive_command_refuses_before_accessing_any_database(): void
    {
        $process = new Process([PHP_BINARY, 'artisan', 'crm:bootstrap-first-owner', '--no-interaction'], base_path());
        $process->run();
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('trusted interactive terminal', $process->getOutput());
        $this->assertStringNotContainsString('Temporary password:', $process->getOutput());
    }

    public function test_piped_input_refuses_even_without_no_interaction_option(): void
    {
        $process = new Process([PHP_BINARY, 'artisan', 'crm:bootstrap-first-owner'], base_path());
        $process->run();
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('redirected output is refused', $process->getOutput());
        $this->assertStringNotContainsString('Temporary password:', $process->getOutput());
    }

    public function test_terminal_input_with_piped_output_is_refused_before_database_access(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || ! Process::isPtySupported()) {
            $this->markTestSkipped('Pseudo-terminal output-redirection verification runs on Linux CI.');
        }
        $database = $this->ciDatabase();
        $counter = $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $process = Process::fromShellCommandline(escapeshellarg(PHP_BINARY).' artisan crm:bootstrap-first-owner | cat', base_path());
        $process->setPty(true)->setTimeout(10)->run();
        $this->assertStringContainsString('redirected output is refused', $process->getOutput());
        $this->assertStringNotContainsString('Temporary password:', $process->getOutput());
        $this->assertSame($counter, $database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value'));
        $this->assertSame(0, $database->table('users')->count());
    }

    public function test_real_terminal_reaches_database_confirmation_without_creating_an_account(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || ! Process::isPtySupported()) {
            $this->markTestSkipped('Interactive bootstrap verification runs on Linux CI.');
        }
        $database = $this->ciDatabase();
        $process = new Process([PHP_BINARY, 'artisan', 'crm:bootstrap-first-owner'], base_path());
        $process->setPty(true)->setTimeout(10)->start();
        try {
            $this->assertTrue($process->waitUntil(fn (string $type, string $output): bool => str_contains($process->getOutput(), 'Confirm the exact target MariaDB database name')));
        } finally {
            $process->stop(0);
        }
        $this->assertStringContainsString('Confirm the exact target MariaDB database name', $process->getOutput());
        $this->assertStringNotContainsString('Temporary password:', $process->getOutput());
        $this->assertSame(0, $database->table('users')->count());
    }
}
