<?php

namespace Tests\Feature;

use App\Identity\OwnerLogin;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\ActiveOwnerTestCase;

class RecoveryCodeLoginTest extends ActiveOwnerTestCase
{
    public function test_recovery_is_single_use_preserves_totp_step_and_uses_exact_safe_audit(): void
    {
        $login = app(OwnerLogin::class);
        $before = $this->database->table('user_totp_credentials')->sole();
        $login->start($this->session, $this->credentials['account_code'], $this->password);
        $this->assertSame('authenticated', $login->recover($this->session, $this->recoveryCodes[0], $this->device()));
        $after = $this->database->table('user_totp_credentials')->sole();
        $this->assertSame($before->last_used_timestep, $after->last_used_timestep);
        $this->assertSame($before->secret_ciphertext, $after->secret_ciphertext);
        $this->assertSame(1, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $other = $this->store();
        $login->start($other, $this->credentials['account_code'], $this->password);
        $this->reject(fn () => $login->recover($other, $this->recoveryCodes[0], $this->device()));
        $this->assertSame(1, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
        $this->assertSame(1, $this->database->table('user_sessions')->count());
        $audit = $this->database->table('audit_events')->where('event_type', 'user.logged_in')->sole();
        $this->assertSame(['issued' => true, 'revoked' => false], json_decode($audit->after_json, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($this->recoveryCodes[0], json_encode($audit));
    }

    public function test_recovery_is_consumed_at_cap_without_session_or_success_audit(): void
    {
        $this->login($this->session, 1790800030);
        $this->login($this->store(), 1790800060);
        $choice = $this->store();
        $login = app(OwnerLogin::class);
        $login->start($choice, $this->credentials['account_code'], $this->password);
        $this->database->table('user_totp_credentials')->update(['failed_attempts' => 3]);
        $this->assertSame('choice', $login->recover($choice, $this->recoveryCodes[0], $this->device()));
        $this->assertSame(1, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $this->assertSame(0, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
        $this->assertSame(2, $this->database->table('user_sessions')->count());
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', 'user.logged_in')->count());
    }

    public function test_wrong_recovery_shares_totp_lock_and_cannot_bypass_it(): void
    {
        $login = app(OwnerLogin::class);
        $login->start($this->session, $this->credentials['account_code'], $this->password);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->reject(fn () => $login->recover($this->session, str_repeat('a', 32), $this->device()));
        }
        $this->reject(fn () => $login->recover($this->session, $this->recoveryCodes[0], $this->device()));
        $this->assertSame(0, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.totp_locked')->count());
        $this->assertSame(5, (int) $this->database->table('user_totp_credentials')->value('failed_attempts'));
    }

    public function test_audit_failure_rolls_back_recovery_consumption_and_session(): void
    {
        $login = app(OwnerLogin::class);
        $login->start($this->session, $this->credentials['account_code'], $this->password);
        $this->database->unprepared("CREATE TRIGGER crm_recovery_audit_failure BEFORE INSERT ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected recovery audit failure'");
        try {
            try {
                $login->recover($this->session, $this->recoveryCodes[0], $this->device());
                $this->fail('Injected audit failure must abort login.');
            } catch (QueryException) {
                $this->assertSame(0, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
                $this->assertSame(0, $this->database->table('user_sessions')->count());
                $this->assertTrue($this->session->has('owner_login'));
            }
        } finally {
            $this->database->unprepared('DROP TRIGGER crm_recovery_audit_failure');
        }
        $this->assertSame('authenticated', $login->recover($this->session, $this->recoveryCodes[0], $this->device()));
    }

    public function test_remember_flag_is_bound_to_read_only_challenge_stamp(): void
    {
        $login = app(OwnerLogin::class);
        $login->start($this->session, $this->credentials['account_code'], $this->password, true);
        $before = $this->database->table('users')->sole();
        $this->assertTrue($login->challenge($this->session));
        $this->assertEquals($before, $this->database->table('users')->sole());
        $proof = $this->session->get('owner_login');
        $proof['remember'] = false;
        $this->session->put('owner_login', $proof);
        $this->reject(fn () => $login->challenge($this->session));
    }

    public static function recoveryRaces(): array
    {
        return [[false, 'authenticated'], [true, 'choice']];
    }

    #[DataProvider('recoveryRaces')]
    public function test_parallel_same_recovery_code_accepts_exactly_once_even_at_cap(bool $cap, string $accepted): void
    {
        if ($cap) {
            $this->login($this->session, 1790800030);
            $this->login($this->store(), 1790800060);
        }
        $processes = [];
        foreach ([1, 2] as $attempt) {
            $browser = $this->store();
            app(OwnerLogin::class)->start($browser, $this->credentials['account_code'], $this->password);
            $browser->save();
            $processes[] = $this->recoveryProcess($browser->getId());
        }
        $this->database->beginTransaction();
        $this->database->table('users')->lockForUpdate()->first();
        try {
            foreach ($processes as $process) {
                $process->start();
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both recovery attempts must reach the user lock.');
                }
                usleep(10000);
            }
            $this->database->commit();
            $outcomes = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $outcomes[] = $process->getOutput();
            }
            sort($outcomes);
            $this->assertSame([$accepted, 'rejected'], $outcomes);
            $this->assertSame(1, $this->database->table('recovery_codes')->whereNotNull('used_at')->count());
            $this->assertSame($cap ? 2 : 1, $this->database->table('user_sessions')->count());
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }

    private function recoveryProcess(string $sessionId): Process
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800060');
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800060));
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, getenv('CRM_LOGIN_SESSION_DIR'), 120), getenv('CRM_LOGIN_SESSION_ID'));
            $session->start();
            try {
                echo $app->make(App\Identity\OwnerLogin::class)->recover($session, getenv('CRM_RECOVERY_CODE'), new App\Identity\LoginDevice(bin2hex(random_bytes(32)), 'Concurrent recovery', 'Test', '127.0.0.1'));
            } catch (Illuminate\Validation\ValidationException) { echo 'rejected'; }
            PHP;

        return new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_KEY' => config('app.key'), 'CRM_LOGIN_SESSION_DIR' => $this->sessionDirectory,
            'CRM_LOGIN_SESSION_ID' => $sessionId, 'CRM_RECOVERY_CODE' => $this->recoveryCodes[0],
        ], null, 20);
    }
}
