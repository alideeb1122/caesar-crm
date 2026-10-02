<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerBootstrap;
use App\Identity\FirstOwnerOnboarding;
use App\Identity\FirstOwnerPassword;
use App\Identity\FirstOwnerTotp;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FirstOwnerTotpTest extends TestCase
{
    private ConnectionInterface $database;

    private array $credentials;

    private int $counterBefore;

    private string $password;

    private string $sessionDirectory;

    private Store $session;

    private FirstOwnerOnboarding $onboarding;

    private FirstOwnerTotp $totp;

    private string $databaseTimezone;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('TOTP enrollment persistence requires isolated MariaDB CI.');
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
        $this->databaseTimezone = $this->database->selectOne('SELECT @@session.time_zone AS zone')->zone;
        foreach (['users', 'roles', 'user_totp_credentials', 'recovery_codes'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count());
        }
        $this->clock(1790800000);
        $this->counterBefore = (int) $this->database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->password = ' عبارة عربية '.bin2hex(random_bytes(12));
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], $this->password);
        $this->database->table('users')->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->sessionDirectory = sys_get_temp_dir().'/crm-totp-'.bin2hex(random_bytes(12));
        mkdir($this->sessionDirectory, 0700);
        $this->session = new Store('onboarding', new FileSessionHandler(new Filesystem, $this->sessionDirectory, 120));
        $this->session->start();
        $this->onboarding = app(FirstOwnerOnboarding::class);
        $this->totp = app(FirstOwnerTotp::class);
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->password);
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            $this->database->table('audit_events')->delete();
            $this->database->table('recovery_codes')->delete();
            $this->database->table('user_totp_credentials')->delete();
            $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
            $this->database->table('users')->delete();
            $this->database->table('roles')->delete();
            $this->database->table('account_code_sequences')->where('namespace', 'OWN')->update(['next_value' => $this->counterBefore]);
            $this->database->statement('SET timestamp = 0');
            $this->database->statement('SET time_zone = ?', [$this->databaseTimezone]);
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

    private function clock(int $seconds): void
    {
        $this->database->statement('SET timestamp = '.$seconds);
        Date::setTestNow(Date::createFromTimestampUTC($seconds));
    }

    private function code(string $secret, int $offset = 0): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv(Date::now()->getTimestamp(), 30) + $offset);
    }

    private function reject(callable $attempt, string $field = 'totp'): void
    {
        try {
            $attempt();
            $this->fail('Unsafe enrollment operation must reject.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
            $this->assertSame([], $error->validator->getData());
        }
    }

    private function credential(): object
    {
        return $this->database->table('user_totp_credentials')->first();
    }

    public function test_secret_is_encrypted_not_in_session_and_restart_preserves_failures_and_deadline(): void
    {
        $first = $this->totp->begin($this->session);
        $stored = $this->credential();
        $this->assertSame($first['secret'], Crypt::decryptString($stored->secret_ciphertext));
        $this->assertStringNotContainsString($first['secret'], $stored->secret_ciphertext);
        $this->assertStringStartsWith('otpauth://totp/', $first['uri']);
        $this->assertStringNotContainsString($first['secret'], json_encode($this->session->all()));
        $this->reject(fn () => $this->totp->confirm($this->session, 'invalid'));
        $this->clock(1790800030);
        $second = $this->totp->begin($this->session);
        $this->assertNotSame($first['secret'], $second['secret']);
        $this->assertSame(1, (int) $this->credential()->failed_attempts);
        $this->assertSame($stored->enrollment_expires_at, $this->credential()->enrollment_expires_at);
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
    }

    public function test_confirmation_generates_ten_hash_only_codes_without_activation_or_secret_redisplay(): void
    {
        $enrollment = $this->totp->begin($this->session);
        $result = $this->totp->confirm($this->session, $this->code($enrollment['secret']));
        $this->assertSame(1, $result['set_version']);
        $this->assertCount(10, array_unique($result['codes']));
        $hashes = $this->database->table('recovery_codes')->pluck('code_hash')->all();
        foreach ($result['codes'] as $raw) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $raw);
            $this->assertContains(hash('sha256', $raw), $hashes);
            $this->assertNotContains($raw, $hashes);
            $this->assertStringNotContainsString($raw, json_encode($this->session->all()));
        }
        $this->assertNotNull($this->credential()->confirmed_at);
        $this->assertNull($this->credential()->enrollment_expires_at);
        $this->assertSame(intdiv(1790800000, 30), (int) $this->credential()->last_used_timestep);
        $this->reject(fn () => $this->totp->begin($this->session));
        $this->reject(fn () => $this->totp->confirm($this->session, $this->code($enrollment['secret'])));
        $this->assertSame('pending_first_login', $this->database->table('users')->value('status'));
        $this->assertGuest();
    }

    public function test_failures_commit_and_exact_lock_expiry_allows_valid_code(): void
    {
        $enrollment = $this->totp->begin($this->session);
        for ($index = 1; $index <= 5; $index++) {
            $this->reject(fn () => $this->totp->confirm($this->session, 'bad-code'));
            $this->assertSame($index, (int) $this->credential()->failed_attempts);
        }
        $audit = $this->database->table('audit_events')->where('event_type', 'user.totp_locked')->sole();
        $this->assertNull($audit->actor_user_id);
        $this->assertNull($audit->actor_role_id);
        $this->assertNull($audit->actor_department_id);
        $this->assertSame('user', $audit->subject_type);
        $this->assertSame((int) $this->credential()->user_id, (int) $audit->subject_id);
        $this->assertSame('failure', $audit->result);
        $this->assertSame(['locked' => false], json_decode($audit->before_json, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(['locked' => true], json_decode($audit->after_json, true, flags: JSON_THROW_ON_ERROR));
        $this->reject(fn () => $this->totp->begin($this->session));
        $this->reject(fn () => $this->totp->confirm($this->session, $this->code($enrollment['secret'])));
        $this->clock(1790800899);
        $this->reject(fn () => $this->totp->confirm($this->session, $this->code($enrollment['secret'])));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.totp_locked')->count());
        $this->clock(1790800900);
        $this->reject(fn () => $this->totp->confirm($this->session, $this->code($enrollment['secret'])), 'onboarding');
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->password);
        $enrollment = $this->totp->begin($this->session);
        $this->assertSame(5, (int) $this->credential()->failed_attempts);
        $this->totp->confirm($this->session, $this->code($enrollment['secret']));
        $this->assertSame(0, (int) $this->credential()->failed_attempts);
        $this->assertNull($this->credential()->locked_until);
    }

    public function test_reissue_requires_fresh_password_unused_step_and_current_version_acknowledgement(): void
    {
        $enrollment = $this->totp->begin($this->session);
        $first = $this->totp->confirm($this->session, $this->code($enrollment['secret']));
        $ciphertext = $this->credential()->secret_ciphertext;
        $this->reject(fn () => $this->totp->reissueRecoveryCodes($this->session, 'wrong', $this->code($enrollment['secret'])), 'credentials');
        $this->reject(fn () => $this->totp->reissueRecoveryCodes($this->session, $this->password, $this->code($enrollment['secret'])));
        $this->assertSame(1, (int) $this->credential()->failed_attempts);
        $this->clock(1790800030);
        $second = $this->totp->reissueRecoveryCodes($this->session, $this->password, $this->code($enrollment['secret']));
        $this->assertSame(2, $second['set_version']);
        $this->assertSame($ciphertext, $this->credential()->secret_ciphertext);
        $this->assertSame(10, $this->database->table('recovery_codes')->where('set_version', 1)->whereNotNull('revoked_at')->count());
        $this->assertSame(10, $this->database->table('recovery_codes')->where('set_version', 2)->whereNull('revoked_at')->count());
        $this->assertSame([], array_intersect($first['codes'], $second['codes']));
        $this->reject(fn () => $this->totp->acknowledgeRecoveryCodes($this->session, 1));
        $this->assertNull($this->credential()->recovery_codes_acknowledged_at);
        $this->totp->acknowledgeRecoveryCodes($this->session, 2);
        $this->assertNotNull($this->credential()->recovery_codes_acknowledged_at);
        $this->clock(1790800060);
        $this->reject(fn () => $this->totp->reissueRecoveryCodes($this->session, $this->password, $this->code($enrollment['secret'])));
        $this->assertSame(20, $this->database->table('recovery_codes')->count());
    }

    public function test_missing_verification_changed_identity_or_cookie_proof_cannot_enroll(): void
    {
        $this->database->table('users')->update(['recovery_email_verified_at' => null]);
        $this->reject(fn () => $this->totp->begin($this->session), 'onboarding');
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->password);
        $this->reject(fn () => $this->totp->begin($this->session));
        $this->assertSame(0, $this->database->table('user_totp_credentials')->count());
        config()->set('session.driver', 'cookie');
        $this->expectException(\RuntimeException::class);
        $this->totp->begin($this->session);
    }

    public function test_corrupt_ciphertext_fails_closed_without_counting_as_a_bad_code(): void
    {
        $this->totp->begin($this->session);
        $this->database->table('user_totp_credentials')->update(['secret_ciphertext' => 'corrupt']);
        $this->reject(fn () => $this->totp->confirm($this->session, '123456'));
        $this->assertSame(0, (int) $this->credential()->failed_attempts);
        $this->assertNull($this->credential()->confirmed_at);
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
    }

    public function test_db_epoch_clock_is_correct_in_non_utc_session_timezone(): void
    {
        $this->database->statement("SET time_zone = '+03:00'");
        $enrollment = $this->totp->begin($this->session);
        $this->totp->confirm($this->session, $this->code($enrollment['secret']));
        $this->assertSame(intdiv(1790800000, 30), (int) $this->credential()->last_used_timestep);
        $this->assertNotNull($this->credential()->confirmed_at);
    }

    public function test_new_proof_does_not_revive_old_expired_unconfirmed_secret(): void
    {
        $enrollment = $this->totp->begin($this->session);
        $this->clock(1790800900);
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->password);
        $this->reject(fn () => $this->totp->confirm($this->session, $this->code($enrollment['secret'])));
        $this->assertNull($this->credential()->confirmed_at);
        $this->assertSame(0, (int) $this->credential()->failed_attempts);
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
    }

    public function test_first_bad_attempt_after_lock_expiry_starts_a_new_failure_cycle(): void
    {
        $this->totp->begin($this->session);
        for ($index = 0; $index < 5; $index++) {
            $this->reject(fn () => $this->totp->confirm($this->session, 'bad'));
        }
        $this->clock(1790800900);
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->password);
        $this->totp->begin($this->session);
        $this->reject(fn () => $this->totp->confirm($this->session, 'bad'));
        $this->assertSame(1, (int) $this->credential()->failed_attempts);
        $this->assertNull($this->credential()->locked_until);
    }

    #[DataProvider('stepOffsets')]
    public function test_service_enforces_window_and_records_actual_matched_step(int $offset, bool $accepted): void
    {
        $enrollment = $this->totp->begin($this->session);
        if (! $accepted) {
            $this->reject(fn () => $this->totp->confirm($this->session, $this->code($enrollment['secret'], $offset)));
            $this->assertSame(1, (int) $this->credential()->failed_attempts);
            $this->assertNull($this->credential()->confirmed_at);

            return;
        }
        $this->totp->confirm($this->session, $this->code($enrollment['secret'], $offset));
        $this->assertSame(intdiv(1790800000, 30) + $offset, (int) $this->credential()->last_used_timestep);
        if ($offset === 1) {
            $this->reject(fn () => $this->totp->reissueRecoveryCodes($this->session, $this->password, $this->code($enrollment['secret'])));
            $this->assertSame(1, (int) $this->credential()->failed_attempts);
        }
    }

    public static function stepOffsets(): array
    {
        return [[-2, false], [-1, true], [0, true], [1, true], [2, false]];
    }

    public function test_expiry_after_credential_lock_prevents_confirmation(): void
    {
        $enrollment = $this->totp->begin($this->session);
        $deadline = $this->session->get('first_owner_onboarding')['expires_at'];
        $observed = false;
        DB::listen(function (QueryExecuted $query) use ($deadline, &$observed): void {
            if (! $observed && str_contains($query->sql, 'from `user_totp_credentials`') && str_contains($query->sql, 'for update')) {
                $observed = true;
                Date::setTestNow(Date::createFromTimestampUTC($deadline));
            }
        });
        $this->reject(fn () => $this->totp->confirm($this->session, $this->code($enrollment['secret'])), 'onboarding');
        $this->assertTrue($observed);
        $this->assertNull($this->credential()->confirmed_at);
        $this->assertSame(0, $this->database->table('recovery_codes')->count());
    }

    public function test_recovery_insert_failure_rolls_back_confirmation_and_code_set(): void
    {
        $enrollment = $this->totp->begin($this->session);
        $this->database->statement("CREATE TRIGGER crm_totp_fail BEFORE INSERT ON recovery_codes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test rejection'");
        try {
            try {
                $this->totp->confirm($this->session, $this->code($enrollment['secret']));
                $this->fail('Recovery insert failure must abort confirmation.');
            } catch (QueryException) {
                $this->assertNull($this->credential()->confirmed_at);
                $this->assertSame(0, $this->database->table('recovery_codes')->count());
                $this->assertNull($this->credential()->last_used_timestep);
            }
        } finally {
            $this->database->statement('DROP TRIGGER crm_totp_fail');
        }
    }

    public function test_two_blocked_confirmations_have_only_one_success_and_one_code_set(): void
    {
        $enrollment = $this->totp->begin($this->session);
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
            $session = new Illuminate\Session\Store('onboarding', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, getenv('CRM_TOTP_SESSION_DIR'), 120), getenv('CRM_TOTP_SESSION_ID'));
            $session->start();
            try {
                $app->make(App\Identity\FirstOwnerTotp::class)->confirm($session, getenv('CRM_TOTP_CODE'));
                echo 'accepted';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            }
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('users')->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
                    'APP_KEY' => config('app.key'), 'CRM_TOTP_CODE' => $this->code($enrollment['secret']),
                    'CRM_TOTP_SESSION_DIR' => $this->sessionDirectory, 'CRM_TOTP_SESSION_ID' => $this->session->getId(),
                ], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both TOTP confirmations must reach the user lock before release.');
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
            $this->assertSame(10, $this->database->table('recovery_codes')->count());
            $this->assertSame(1, (int) $this->credential()->recovery_set_version);
            $this->assertSame(0, (int) $this->credential()->failed_attempts);
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
