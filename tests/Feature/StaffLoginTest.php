<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;

class StaffLoginTest extends StaffSetupTestCase
{
    private function activated(): void
    {
        $this->prepareStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($this->staffSession);
    }

    public function test_fifth_wrong_password_locks_for_fifteen_minutes_then_valid_login_resets_counter(): void
    {
        $this->activated();
        $login = app(StaffLogin::class);
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->reject(fn () => $login->start($this->staffSession, $this->staff['account_code'], 'wrong password', $this->device()));
            $this->assertSame($attempt, (int) $this->database->table('users')->where('id', $this->staff['id'])->value('failed_login_attempts'));
        }
        $this->reject(fn () => $login->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->assertFalse($this->staffSession->has('staff_session'));
        $this->assertSame(1, $this->database->table('audit_events')->where('event_type', 'user.password_locked')->where('subject_id', $this->staff['id'])->count());
        $this->clock(1790800930);
        $this->assertSame('authenticated', $login->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $this->assertSame(0, (int) $user->failed_login_attempts);
        $this->assertNull($user->locked_until);
    }

    public static function invalidChoice(): array
    {
        return [['expired'], ['password_changed'], ['tampered']];
    }

    #[DataProvider('invalidChoice')]
    public function test_invalid_choice_proof_cannot_revoke_either_existing_device(string $case): void
    {
        $this->activated();
        $login = app(StaffLogin::class);
        foreach ([$this->store(), $this->store()] as $session) {
            $this->assertSame('authenticated', $login->start($session, $this->staff['account_code'], self::PASSWORD, $this->device()));
        }
        $this->assertSame('choice', $login->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $id = (int) $login->choices($this->staffSession)[0]['id'];
        match ($case) {
            'expired' => $this->clock(1790800330),
            'password_changed' => $this->database->table('users')->where('id', $this->staff['id'])->update(['password_hash' => Hash::make('A changed staff passphrase')]),
            'tampered' => $this->staffSession->put('staff_login.stamp', str_repeat('0', 64)),
        };
        $this->reject(fn () => $login->revokeForChoice($this->staffSession, $id));
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->whereNotNull('revoked_at')->count());
        $this->assertFalse($this->staffSession->has('staff_login'));
    }

    public function test_login_audit_failure_rolls_back_device_and_never_binds_browser(): void
    {
        $this->activated();
        $this->database->unprepared("CREATE TRIGGER crm_staff_login_fail BEFORE INSERT ON audit_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test login failure'");
        try {
            try {
                app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device());
                $this->fail('A device may not exist without its audit.');
            } catch (QueryException) {
                $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->count());
                $this->assertFalse($this->staffSession->has('staff_session'));
            }
        } finally {
            $this->database->statement('DROP TRIGGER crm_staff_login_fail');
        }
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
    }

    public function test_competing_suspension_at_user_lock_prevents_device_issuance(): void
    {
        $this->activated();
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('session.driver', 'file');
            config()->set('hashing.argon.memory', 1024);
            config()->set('hashing.argon.time', 1);
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800030));
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800030');
            $session = new Illuminate\Session\Store('staff', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, getenv('CRM_STAFF_TEST_DIR'), 120));
            $session->start();
            try {
                $app->make(App\Identity\StaffLogin::class)->start($session, getenv('CRM_STAFF_TEST_CODE'), getenv('CRM_STAFF_TEST_PASSWORD'), new App\Identity\LoginDevice(str_repeat('a', 64), 'Test', 'Test browser', '127.0.0.1'));
                echo 'accepted';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            }
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_KEY' => config('app.key'), 'CRM_STAFF_TEST_DIR' => $this->sessionDirectory,
            'CRM_STAFF_TEST_CODE' => $this->staff['account_code'], 'CRM_STAFF_TEST_PASSWORD' => self::PASSWORD,
        ], null, 20);
        $this->database->beginTransaction();
        $this->database->table('users')->where('id', $this->staff['id'])->lockForUpdate()->first();
        try {
            $process->start();
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 1) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Competing login must wait at the user lock.');
                }
                usleep(10000);
            }
            $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
            $this->database->commit();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertSame('rejected', $process->getOutput());
            $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->count());
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $process->stop();
        }
    }
}
