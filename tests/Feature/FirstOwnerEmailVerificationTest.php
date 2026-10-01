<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerBootstrap;
use App\Identity\FirstOwnerEmailVerification;
use App\Identity\FirstOwnerOnboarding;
use App\Identity\FirstOwnerPassword;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FirstOwnerEmailVerificationTest extends TestCase
{
    private ConnectionInterface $database;

    private array $credentials;

    private int $counterBefore;

    private Store $session;

    private string $sessionDirectory;

    private FirstOwnerOnboarding $onboarding;

    private FirstOwnerEmailVerification $email;

    private string $permanentPassword;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Email challenge persistence requires isolated MariaDB CI.');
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
        config()->set('session.driver', 'file');
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        foreach (['users', 'roles', 'recovery_email_changes', 'outbox_events'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count());
        }
        // Freeze both clocks so 59/60 seconds and 3599/3600 seconds are exact boundaries.
        $this->database->statement('SET timestamp = 1790800000');
        Date::setTestNow(Date::createFromTimestampUTC(1790800000));
        $this->counterBefore = (int) $this->database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->permanentPassword = ' عبارة عربية '.bin2hex(random_bytes(12));
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        Mail::fake();
        app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], $this->permanentPassword);
        $this->sessionDirectory = sys_get_temp_dir().'/crm-email-'.bin2hex(random_bytes(12));
        mkdir($this->sessionDirectory, 0700);
        $this->session = new Store('onboarding', new FileSessionHandler(new Filesystem, $this->sessionDirectory, 120));
        $this->session->start();
        $this->onboarding = app(FirstOwnerOnboarding::class);
        $this->email = app(FirstOwnerEmailVerification::class);
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->permanentPassword);
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            $this->database->table('outbox_events')->delete();
            $this->database->table('recovery_email_changes')->delete();
            $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
            $this->database->table('users')->delete();
            $this->database->table('roles')->delete();
            $this->database->table('account_code_sequences')->where('namespace', 'OWN')->update(['next_value' => $this->counterBefore]);
            $this->database->statement('SET timestamp = 0');
        }
        if (isset($this->sessionDirectory)) {
            foreach (glob($this->sessionDirectory.'/*') as $file) {
                unlink($file);
            }
            rmdir($this->sessionDirectory);
        }
        Date::setTestNow();
        parent::tearDown();
    }

    private function reject(callable $attempt, string $field = 'email_verification'): void
    {
        try {
            $attempt();
            $this->fail('Unsafe email operation must reject.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
            $this->assertSame([], $error->validator->getData());
        }
    }

    private function seedMintedToken(): string
    {
        $this->email->request($this->session);
        $token = bin2hex(random_bytes(32));
        // Mint/send is a separate card; seed only its persisted hash contract, not a fake production sender.
        $this->database->table('recovery_email_changes')->update([
            'verification_token_hash' => hash('sha256', $token), 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'),
        ]);

        return $token;
    }

    public function test_request_commits_challenge_and_secret_free_outbox_without_sending_mail(): void
    {
        $this->email->request($this->session);
        $challenge = $this->database->table('recovery_email_changes')->first();
        $event = $this->database->table('outbox_events')->first();
        $this->assertNull($challenge->old_email);
        $this->assertNull($challenge->verification_token_hash);
        $this->assertNull($challenge->expires_at);
        $this->assertSame('owner@example.test', $challenge->pending_email);
        $this->assertSame('queued', $event->state);
        $this->assertSame('recovery_email_changes:'.$challenge->id, $event->payload_ref);
        $this->assertSame('identity.recovery_email_verification:'.$challenge->id, $event->event_key);
        $this->assertStringNotContainsString('owner@example.test', json_encode($event));
        $this->assertStringNotContainsString($this->permanentPassword, json_encode($event));
        $this->assertGuest();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_request_limit_keeps_session_and_replacement_cancels_only_previous_queued_event(): void
    {
        $this->email->request($this->session);
        $proof = $this->session->get('first_owner_onboarding');
        $this->database->statement('SET timestamp = 1790800059');
        $this->reject(fn () => $this->email->request($this->session));
        $this->assertSame($proof, $this->session->get('first_owner_onboarding'));
        $this->database->statement('SET timestamp = 1790800060');
        $this->email->request($this->session);
        $this->assertSame(2, $this->database->table('recovery_email_changes')->count());
        $this->assertSame(1, $this->database->table('recovery_email_changes')->whereNull('cancelled_at')->count());
        $this->assertSame(['cancelled', 'queued'], $this->database->table('outbox_events')->orderBy('id')->pluck('state')->all());
    }

    public function test_five_requests_include_cancelled_rows_and_hour_boundary_reopens_cap(): void
    {
        for ($index = 0; $index < 5; $index++) {
            $this->database->statement('SET timestamp = '.(1790800000 + $index * 60));
            Date::setTestNow(Date::now()->setTimestamp(1790800000 + $index * 60));
            $this->email->request($this->session);
        }
        $this->database->statement('SET timestamp = 1790803599');
        Date::setTestNow(Date::now()->setTimestamp(1790803599));
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->permanentPassword);
        $this->reject(fn () => $this->email->request($this->session));
        $this->assertSame(5, $this->database->table('recovery_email_changes')->count());
        $this->database->statement('SET timestamp = 1790803600');
        Date::setTestNow(Date::now()->setTimestamp(1790803600));
        $this->email->request($this->session);
        $this->assertSame(6, $this->database->table('recovery_email_changes')->count());
    }

    public function test_outbox_failure_rolls_back_challenge_and_previous_cancellation(): void
    {
        $this->email->request($this->session);
        $this->database->statement('SET timestamp = 1790800060');
        $injected = false;
        DB::listen(function (QueryExecuted $query) use (&$injected): void {
            if (! $injected && str_starts_with($query->sql, 'insert into `outbox_events`')) {
                $injected = true;
                throw new \RuntimeException('Injected persistence boundary failure.');
            }
        });
        try {
            $this->email->request($this->session);
            $this->fail('Outbox failure must roll back.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected persistence boundary failure.', $error->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame(1, $this->database->table('recovery_email_changes')->count());
        $this->assertNull($this->database->table('recovery_email_changes')->value('cancelled_at'));
        $this->assertSame('queued', $this->database->table('outbox_events')->value('state'));
    }

    public function test_success_consumes_once_and_rotates_session_without_extending_deadline_or_activating(): void
    {
        $token = $this->seedMintedToken();
        $before = $this->session->get('first_owner_onboarding');
        $oldId = $this->session->getId();
        $oldCsrf = $this->session->token();
        $this->session->save();
        $this->email->consume($this->session, $token);
        $after = $this->session->get('first_owner_onboarding');
        $this->assertSame($before['expires_at'], $after['expires_at']);
        $this->assertNotSame($oldId, $this->session->getId());
        $this->assertNotSame($oldCsrf, $this->session->token());
        $this->assertFileDoesNotExist($this->sessionDirectory.'/'.$oldId);
        $this->assertSame($before['user_id'], $this->onboarding->ownerId($this->session));
        $this->assertNotNull($this->database->table('users')->value('recovery_email_verified_at'));
        $this->assertNotNull($this->database->table('recovery_email_changes')->value('verified_at'));
        $this->assertSame('pending_first_login', $this->database->table('users')->value('status'));
        $this->reject(fn () => $this->email->consume($this->session, $token));
        $this->assertGuest();
        $this->session->save();
        $this->assertStringNotContainsString($token, file_get_contents($this->sessionDirectory.'/'.$this->session->getId()));
    }

    #[DataProvider('unsafeTokens')]
    public function test_invalid_challenge_cannot_verify_email_or_partially_consume(string $variant): void
    {
        $token = $this->seedMintedToken();
        match ($variant) {
            'wrong' => $token = bin2hex(random_bytes(32)),
            'expired' => $this->database->table('recovery_email_changes')->update(['expires_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'cancelled' => $this->database->table('recovery_email_changes')->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'changed-email' => $this->database->table('recovery_email_changes')->update(['pending_email' => 'other@example.test']),
            'collation-collision' => $this->database->table('recovery_email_changes')->update(['pending_email' => 'ównér@example.test']),
        };
        $this->reject(fn () => $this->email->consume($this->session, $token));
        $this->assertNull($this->database->table('users')->value('recovery_email_verified_at'));
        $this->assertNull($this->database->table('recovery_email_changes')->value('verified_at'));
        $this->assertNotNull($this->onboarding->ownerId($this->session));
    }

    public static function unsafeTokens(): array
    {
        return array_map(fn ($variant) => [$variant], ['wrong', 'expired', 'cancelled', 'changed-email', 'collation-collision']);
    }

    public function test_session_expiring_after_user_lock_prevents_request(): void
    {
        $deadline = $this->session->get('first_owner_onboarding')['expires_at'];
        $locked = false;
        DB::listen(function (QueryExecuted $query) use ($deadline, &$locked): void {
            if (! $locked && str_contains($query->sql, 'from `users`') && str_contains($query->sql, 'for update')) {
                $locked = true;
                Date::setTestNow(Date::now()->setTimestamp($deadline));
            }
        });
        $this->reject(fn () => $this->email->request($this->session), 'onboarding');
        $this->assertTrue($locked);
        $this->assertSame(0, $this->database->table('recovery_email_changes')->count());
        $this->assertSame(0, $this->database->table('outbox_events')->count());
        $this->assertFalse($this->session->has('first_owner_onboarding'));
    }

    public function test_session_expiring_after_user_lock_prevents_consume(): void
    {
        $token = $this->seedMintedToken();
        $deadline = $this->session->get('first_owner_onboarding')['expires_at'];
        $locked = false;
        DB::listen(function (QueryExecuted $query) use ($deadline, &$locked): void {
            if (! $locked && str_contains($query->sql, 'from `users`') && str_contains($query->sql, 'for update')) {
                $locked = true;
                Date::setTestNow(Date::now()->setTimestamp($deadline));
            }
        });
        $this->reject(fn () => $this->email->consume($this->session, $token), 'onboarding');
        $this->assertTrue($locked);
        $this->assertNull($this->database->table('users')->value('recovery_email_verified_at'));
        $this->assertNull($this->database->table('recovery_email_changes')->value('verified_at'));
        $this->assertFalse($this->session->has('first_owner_onboarding'));
    }

    #[DataProvider('schemaViolations')]
    public function test_schema_rejects_invalid_challenge_state(string $variant): void
    {
        $token = $this->seedMintedToken();
        $challenge = (array) $this->database->table('recovery_email_changes')->first();
        unset($challenge['id'], $challenge['active_user_id']);
        $challenge['verification_token_hash'] = null;
        $challenge['expires_at'] = null;
        $this->expectException(QueryException::class);
        match ($variant) {
            'active-duplicate' => $this->database->table('recovery_email_changes')->insert($challenge),
            'hash-without-expiry' => $this->database->table('recovery_email_changes')->update(['expires_at' => null]),
            'verified-with-cancellation' => $this->database->table('recovery_email_changes')->update(['verified_at' => DB::raw('UTC_TIMESTAMP(6)'), 'cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'uppercase-email' => $this->database->table('recovery_email_changes')->update(['pending_email' => 'OWNER@example.test']),
            'invalid-hash' => $this->database->table('recovery_email_changes')->update(['verification_token_hash' => 'not-a-token-hash']),
        };
    }

    public static function schemaViolations(): array
    {
        return array_map(fn ($variant) => [$variant], ['active-duplicate', 'hash-without-expiry', 'verified-with-cancellation', 'uppercase-email', 'invalid-hash']);
    }

    public function test_temporary_password_owner_cannot_request_verification(): void
    {
        $this->database->table('users')->update([
            'password_hash' => Hash::make($this->credentials['temporary_password']),
            'must_change_password' => 1, 'password_changed_at' => null,
            'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 24 HOUR'),
        ]);
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->credentials['temporary_password']);
        $this->reject(fn () => $this->email->request($this->session));
        $this->assertSame(0, $this->database->table('recovery_email_changes')->count());
        $this->assertSame(0, $this->database->table('outbox_events')->count());
    }

    public function test_expiry_after_commit_keeps_verified_progress_for_new_login(): void
    {
        $token = $this->seedMintedToken();
        $deadline = $this->session->get('first_owner_onboarding')['expires_at'];
        $committed = false;
        DB::listen(function (QueryExecuted $query) use ($deadline, &$committed): void {
            if (! $committed && $this->database->transactionLevel() === 0 && str_contains($query->sql, 'from `users`')) {
                $verified = $this->database->table('recovery_email_changes')->value('verified_at');
                if ($verified !== null) {
                    $committed = true;
                    Date::setTestNow(Date::now()->setTimestamp($deadline));
                }
            }
        });
        $this->reject(fn () => $this->email->consume($this->session, $token), 'onboarding');
        $this->assertTrue($committed);
        $this->assertNotNull($this->database->table('users')->value('recovery_email_verified_at'));
        $this->assertFalse($this->session->has('first_owner_onboarding'));
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->permanentPassword);
        $this->assertSame((int) $this->database->table('users')->value('id'), $this->onboarding->ownerId($this->session));
        $this->assertGuest();
    }

    public function test_token_is_redacted_from_actual_exception_arguments(): void
    {
        $this->seedMintedToken();
        $token = bin2hex(random_bytes(32));
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $this->email->consume($this->session, $token);
                $this->fail('Wrong token must reject.');
            } catch (ValidationException $error) {
                $this->assertSame([], $error->validator->getData());
                $this->assertStringNotContainsString($token, (string) $error);
                $frames = array_filter($error->getTrace(), fn ($frame) => ($frame['class'] ?? '') === FirstOwnerEmailVerification::class && $frame['function'] === 'consume');
                $this->assertNotEmpty($frames);
                foreach ($frames as $frame) {
                    $this->assertInstanceOf(\SensitiveParameterValue::class, $frame['args'][1]);
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public function test_two_blocked_consumers_of_the_same_link_have_exactly_one_success(): void
    {
        $token = $this->seedMintedToken();
        $this->session->save();
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800000));
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800000');
            $session = new Illuminate\Session\Store('onboarding', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, getenv('CRM_EMAIL_SESSION_DIR'), 120), getenv('CRM_EMAIL_SESSION_ID'));
            $session->start();
            try {
                $app->make(App\Identity\FirstOwnerEmailVerification::class)->consume($session, getenv('CRM_EMAIL_TOKEN'));
                $session->save();
                echo 'accepted';
            } catch (Illuminate\Validation\ValidationException $error) {
                echo 'rejected';
            }
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('users')->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
                    'APP_KEY' => config('app.key'), 'CRM_EMAIL_TOKEN' => $token,
                    'CRM_EMAIL_SESSION_DIR' => $this->sessionDirectory, 'CRM_EMAIL_SESSION_ID' => $this->session->getId(),
                ], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both email consumers must reach the user lock before release.');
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
            $outcomes = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $outcomes[] = $process->getOutput();
            }
            sort($outcomes);
            $this->assertSame(['accepted', 'rejected'], $outcomes);
            $this->assertSame(1, $this->database->table('recovery_email_changes')->whereNotNull('verified_at')->count());
            $this->assertNotNull($this->database->table('users')->value('recovery_email_verified_at'));
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
