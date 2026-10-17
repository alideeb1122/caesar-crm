<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerBootstrap;
use App\Identity\FirstOwnerCredentials;
use App\Identity\FirstOwnerPassword;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FirstOwnerCredentialsTest extends TestCase
{
    private ConnectionInterface $database;

    private array $credentials;

    private int $counterBefore;

    private string $wrongPassword;

    private string|false $previousExceptionArgs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousExceptionArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        Http::preventStrayRequests();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Credential persistence requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        config()->set('hashing.argon.memory', 1024);
        config()->set('hashing.argon.time', 1);
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        $this->assertSame(0, $this->database->table('users')->count());
        $this->assertSame(0, $this->database->table('roles')->count());
        $this->counterBefore = (int) $this->database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->wrongPassword = bin2hex(random_bytes(20));
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('owner_bootstrap')->where('id', 1)->update(['owner_user_id' => null, 'completed_at' => null]);
            $this->database->table('audit_events')->delete();
            $this->database->table('users')->delete();
            $this->database->table('roles')->delete();
            $this->database->table('account_code_sequences')->where('namespace', 'OWN')->update(['next_value' => $this->counterBefore]);
        }
        ini_set('zend.exception_ignore_args', $this->previousExceptionArgs);
        parent::tearDown();
    }

    private function verify(#[\SensitiveParameter] string $password, ?string $code = null): int
    {
        return app(FirstOwnerCredentials::class)->verify($code ?? $this->credentials['account_code'], $password);
    }

    private function reject(#[\SensitiveParameter] string $password, ?string $code = null): void
    {
        try {
            $this->verify($password, $code);
            $this->fail('Unsafe credentials must be rejected.');
        } catch (ValidationException $error) {
            $this->assertSame(['credentials' => [__('credentials.rejected')]], $error->errors());
            $this->assertSame([], $error->validator->getData());
            $frames = array_filter($error->getTrace(), fn ($frame) => ($frame['class'] ?? '') === FirstOwnerCredentials::class && $frame['function'] === 'verify');
            $this->assertNotEmpty($frames);
            foreach ($frames as $frame) {
                $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][1]);
            }
            foreach ($error->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    $this->assertNotSame($password, $argument);
                }
            }
            $this->assertStringNotContainsString($password, (string) $error);
        }
    }

    public function test_fifth_wrong_attempt_locks_without_extending_lock_on_later_attempts(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->reject($this->wrongPassword);
            $owner = $this->database->table('users')->first();
            $this->assertSame($attempt, (int) $owner->failed_login_attempts);
            if ($attempt < 5) {
                $this->assertNull($owner->locked_until);
            }
        }
        $remaining = $this->database->selectOne('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), locked_until) AS seconds FROM users')->seconds;
        $audit = $this->database->table('audit_events')->where('event_type', 'user.password_locked')->sole();
        $this->assertNull($audit->actor_user_id);
        $this->assertSame((int) $owner->id, (int) $audit->subject_id);
        $this->assertGreaterThanOrEqual(895, (int) $remaining);
        $this->assertLessThanOrEqual(900, (int) $remaining);
        foreach ([$this->wrongPassword, $this->credentials['temporary_password']] as $password) {
            $this->reject($password);
            $this->assertEquals($owner, $this->database->table('users')->first());
        }
        Http::assertNothingSent();
    }

    public function test_success_resets_failures_but_does_not_activate_or_consume_temporary_password(): void
    {
        $before = $this->database->table('users')->first();
        for ($i = 0; $i < 3; $i++) {
            $this->reject($this->wrongPassword);
        }
        $this->assertSame((int) $before->id, $this->verify($this->credentials['temporary_password']));
        $after = $this->database->table('users')->first();
        $this->assertSame(0, (int) $after->failed_login_attempts);
        $this->assertNull($after->locked_until);
        $this->assertSame($before->password_hash, $after->password_hash);
        $this->assertSame($before->temporary_password_expires_at, $after->temporary_password_expires_at);
        $this->assertSame('pending_first_login', $after->status);
        $this->assertSame(1, (int) $after->must_change_password);
        $this->assertGuest();
        Http::assertNothingSent();
    }

    #[DataProvider('expiredLockAttempts')]
    public function test_expired_lock_starts_a_new_cycle(bool $correct): void
    {
        $this->database->table('users')->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]);
        if ($correct) {
            $this->assertSame((int) $this->database->table('users')->value('id'), $this->verify($this->credentials['temporary_password']));
        } else {
            $this->reject($this->wrongPassword);
        }
        $this->assertSame($correct ? 0 : 1, (int) $this->database->table('users')->value('failed_login_attempts'));
        $this->assertNull($this->database->table('users')->value('locked_until'));
    }

    public static function expiredLockAttempts(): array
    {
        return ['wrong' => [false], 'correct' => [true]];
    }

    public function test_permanent_password_can_resume_pending_onboarding_without_hibp(): void
    {
        $permanent = ' كلمة عربية '.bin2hex(random_bytes(12)).' ';
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], $permanent);
        Http::fake();
        $this->assertSame((int) $this->database->table('users')->value('id'), $this->verify($permanent));
        $this->reject($this->credentials['temporary_password']);
        $this->assertSame('pending_first_login', $this->database->table('users')->value('status'));
        Http::assertNothingSent();
    }

    public function test_active_owner_password_needs_no_authenticator_and_pending_verifier_rejects_it(): void
    {
        $permanent = ' كلمة عربية '.bin2hex(random_bytes(12)).' ';
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], $permanent);
        $this->database->table('users')->update(['status' => 'active', 'recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertSame(0, $this->database->table('user_totp_credentials')->count());
        $this->assertSame((int) $this->database->table('users')->value('id'), app(FirstOwnerCredentials::class)->verifyActive($this->credentials['account_code'], $permanent));
        $this->reject($permanent);
        $this->assertSame('active', $this->database->table('users')->value('status'));
        $this->assertSame(0, $this->database->table('user_totp_credentials')->count());
    }

    #[DataProvider('ineligibleStates')]
    public function test_ineligible_identity_does_not_change_counters(string $state): void
    {
        $this->changeSecurityState($state);
        $before = $this->database->table('users')->first();
        $this->reject($this->credentials['temporary_password'], $state === 'unknown' ? 'OWN-9999' : null);
        $this->assertEquals($before, $this->database->table('users')->first());
    }

    public static function ineligibleStates(): array
    {
        return array_map(fn ($state) => [$state], array_combine(
            ['unknown', 'active', 'suspended', 'terminated', 'expiry', 'role', 'guard', 'unfinished-permanent'],
            ['unknown', 'active', 'suspended', 'terminated', 'expiry', 'role', 'guard', 'unfinished-permanent']
        ));
    }

    private function changeSecurityState(string $state): void
    {
        match ($state) {
            'unknown' => null,
            'active', 'suspended' => $this->database->table('users')->update(['status' => $state]),
            'terminated' => $this->database->table('users')->update(['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null]),
            'expiry' => $this->database->table('users')->update(['temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]),
            'role' => $this->database->table('roles')->update(['is_system' => 0]),
            'guard' => $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]),
            'unfinished-permanent' => $this->database->table('users')->update(['must_change_password' => 0, 'temporary_password_expires_at' => null]),
            'hash' => $this->database->table('users')->update(['password_hash' => Hash::make(bin2hex(random_bytes(24)))]),
            'lock' => $this->database->table('users')->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]),
        };
    }

    #[DataProvider('racingChanges')]
    public function test_security_change_after_snapshot_rejects_stale_password_without_counting(string $state): void
    {
        $changed = false;
        $racingRow = null;
        DB::listen(function (QueryExecuted $query) use (&$changed, &$racingRow, $state): void {
            if (! $changed && str_starts_with($query->sql, 'select * from `users`') && in_array($this->credentials['account_code'], $query->bindings, true)) {
                $changed = true;
                $this->changeSecurityState($state);
                $racingRow = $this->database->table('users')->first();
            }
        });
        $this->reject($this->credentials['temporary_password']);
        $this->assertTrue($changed, 'The security change must occur after reading the snapshot.');
        $this->assertNotNull($racingRow);
        $this->assertEquals($racingRow, $this->database->table('users')->first());
    }

    public static function racingChanges(): array
    {
        return ['hash' => ['hash'], 'status' => ['suspended'], 'expiry' => ['expiry'], 'role' => ['role'], 'guard' => ['guard'], 'lock' => ['lock']];
    }

    public function test_rejected_password_never_enters_database_bindings(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            foreach ($query->bindings as $binding) {
                $this->assertNotSame($this->wrongPassword, $binding);
                $this->assertNotSame($this->credentials['temporary_password'], $binding);
            }
        });
        $this->reject($this->wrongPassword);
    }

    public function test_surrounding_transaction_is_rejected_without_a_counter_write(): void
    {
        $before = $this->database->table('users')->first();
        $this->database->beginTransaction();
        try {
            $this->expectException(\RuntimeException::class);
            $this->verify($this->wrongPassword);
        } finally {
            $this->database->rollBack();
            $this->assertEquals($before, $this->database->table('users')->first());
        }
    }

    public function test_concurrent_wrong_attempts_are_both_counted(): void
    {
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('hashing.argon.memory', 1024);
            config()->set('hashing.argon.time', 1);
            fwrite(STDERR, "READY\n");
            try {
                app(App\Identity\FirstOwnerCredentials::class)->verify(getenv('TEST_OWNER_CODE'), bin2hex(random_bytes(24)));
                exit(2);
            } catch (Illuminate\Validation\ValidationException $error) {
                echo 'rejected';
            }
            PHP;
        $processes = [new Process([PHP_BINARY, '-r', $script], base_path(), ['TEST_OWNER_CODE' => $this->credentials['account_code']]),
            new Process([PHP_BINARY, '-r', $script], base_path(), ['TEST_OWNER_CODE' => $this->credentials['account_code']])];
        $this->database->beginTransaction();
        $this->database->table('users')->lockForUpdate()->first();
        try {
            foreach ($processes as $process) {
                $process->start();
            }
            foreach ($processes as $process) {
                $deadline = microtime(true) + 10;
                while (! str_contains($process->getErrorOutput(), 'READY')) {
                    if (! $process->isRunning() || microtime(true) >= $deadline) {
                        $this->fail('Credential process did not become ready: '.$process->getErrorOutput());
                    }
                    usleep(10000);
                }
            }
            $deadline = microtime(true) + 10;
            // Both workers must reach the locking read before the parent releases the row.
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both credential processes must be blocked on the row lock.');
                }
                usleep(10000);
            }
        } catch (\Throwable $error) {
            foreach ($processes as $process) {
                $process->stop();
            }
            throw $error;
        } finally {
            $this->database->rollBack();
        }
        try {
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $this->assertSame('rejected', $process->getOutput());
            }
            $this->assertSame(2, (int) $this->database->table('users')->value('failed_login_attempts'));
            $this->assertNull($this->database->table('users')->value('locked_until'));
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
