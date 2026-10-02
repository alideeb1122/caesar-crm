<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerActivation;
use App\Identity\FirstOwnerBootstrap;
use App\Identity\FirstOwnerCredentials;
use App\Identity\FirstOwnerOnboarding;
use App\Identity\FirstOwnerPassword;
use App\Identity\FirstOwnerTotp;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FirstOwnerActivationTest extends TestCase
{
    private ConnectionInterface $database;

    private Store $session;

    private FirstOwnerOnboarding $onboarding;

    private array $credentials;

    private int $counterBefore;

    private string $sessionDirectory;

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Owner activation persistence requires isolated MariaDB CI.');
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
        foreach (['users', 'roles', 'audit_events', 'user_status_changes', 'user_sessions'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count());
        }
        $this->database->statement('SET timestamp = 1790800000');
        Date::setTestNow(Date::createFromTimestampUTC(1790800000));
        $this->counterBefore = (int) $this->database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->password = ' عبارة عربية '.bin2hex(random_bytes(12));
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        app(FirstOwnerPassword::class)->replace($this->credentials['account_code'], $this->credentials['temporary_password'], $this->password);
        $this->database->table('users')->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->sessionDirectory = sys_get_temp_dir().'/crm-activation-'.bin2hex(random_bytes(12));
        mkdir($this->sessionDirectory, 0700);
        $this->session = new Store('onboarding', new FileSessionHandler(new Filesystem, $this->sessionDirectory, 120));
        $this->session->start();
        $this->onboarding = app(FirstOwnerOnboarding::class);
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->password);
        $totp = app(FirstOwnerTotp::class);
        $enrollment = $totp->begin($this->session);
        $code = (new Google2FA)->oathTotp($enrollment['secret'], intdiv(1790800000, 30));
        $recovery = $totp->confirm($this->session, $code);
        $totp->acknowledgeRecoveryCodes($this->session, $recovery['set_version']);
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            foreach (['audit_events', 'user_status_changes', 'user_sessions', 'recovery_codes', 'user_totp_credentials'] as $table) {
                $this->database->table($table)->delete();
            }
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

    private function owner(): object
    {
        return $this->database->table('users')->first();
    }

    private function assertNoActivation(): void
    {
        $this->assertSame(0, $this->database->table('audit_events')->count());
        $this->assertSame(0, $this->database->table('user_status_changes')->count());
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    private function reject(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Ineligible or stale activation must reject.');
        } catch (ValidationException $error) {
            $this->assertSame([], $error->validator->getData());
        }
    }

    public function test_ready_owner_activates_with_atomic_allowlisted_history_without_a_session(): void
    {
        $before = $this->owner();
        $bootstrap = $this->database->table('owner_bootstrap')->first();
        $credential = $this->database->table('user_totp_credentials')->first();
        $codes = $this->database->table('recovery_codes')->orderBy('id')->get()->all();
        $oldSessionId = $this->session->getId();
        app(FirstOwnerActivation::class)->activate($this->session);
        $after = $this->owner();
        $this->assertSame('active', $after->status);
        $this->assertSame(1, $this->database->table('user_status_changes')->count());
        $history = $this->database->table('user_status_changes')->first();
        $this->assertSame((int) $after->id, (int) $history->user_id);
        $this->assertSame((int) $after->id, (int) $history->changed_by_user_id);
        $this->assertSame('pending_first_login', $history->from_status);
        $this->assertSame('active', $history->to_status);
        $this->assertNull($history->reason);
        $this->assertSame($after->updated_at, $history->effective_at);
        $this->assertSame($after->updated_at, $history->created_at);
        $this->assertSame(1, $this->database->table('audit_events')->count());
        $audit = $this->database->table('audit_events')->first();
        $this->assertSame('user.activated', $audit->event_type);
        $this->assertSame((int) $after->id, (int) $audit->actor_user_id);
        $this->assertSame((int) $before->current_role_id, (int) $audit->actor_role_id);
        $this->assertNull($audit->actor_department_id);
        $this->assertSame('user', $audit->subject_type);
        $this->assertSame((int) $after->id, (int) $audit->subject_id);
        $this->assertSame('success', $audit->result);
        $this->assertSame($after->updated_at, $audit->occurred_at);
        $this->assertSame(['status' => 'pending_first_login'], json_decode($audit->before_json, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(['status' => 'active'], json_decode($audit->after_json, true, flags: JSON_THROW_ON_ERROR));
        foreach (['department_id', 'reason', 'request_id', 'error_reference', 'ip_address', 'user_agent_summary'] as $column) {
            $this->assertNull($audit->$column);
        }
        $this->assertEquals($bootstrap, $this->database->table('owner_bootstrap')->first());
        $this->assertEquals($credential, $this->database->table('user_totp_credentials')->first());
        $this->assertEquals($codes, $this->database->table('recovery_codes')->orderBy('id')->get()->all());
        unset($before->status, $before->updated_at, $after->status, $after->updated_at);
        $this->assertEquals($before, $after);
        $this->assertFalse($this->session->has('first_owner_onboarding'));
        $this->assertNotSame($oldSessionId, $this->session->getId());
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    // Cases: missing prerequisites, active/suspended/terminated status, future locks, stale/expired/swapped proof.
    public static function ineligibleStates(): array
    {
        return array_map(fn (string $state) => [$state], [
            'temporary_password', 'unchanged_password', 'missing_email', 'unverified_email', 'no_totp',
            'unconfirmed_totp', 'disabled_totp', 'locked_totp', 'unacknowledged_codes', 'locked_user',
            'bootstrap_incomplete', 'wrong_role', 'non_system_role', 'active', 'suspended', 'terminated',
            'expired_proof', 'swapped_session', 'changed_password',
        ]);
    }

    #[DataProvider('ineligibleStates')]
    public function test_ineligible_or_stale_activation_writes_nothing(string $state): void
    {
        $users = $this->database->table('users');
        $totp = $this->database->table('user_totp_credentials');
        switch ($state) {
            case 'temporary_password': $users->update(['must_change_password' => 1, 'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]);
                break;
            case 'unchanged_password': $users->update(['password_changed_at' => null]);
                break;
            case 'missing_email': $users->update(['recovery_email' => null, 'recovery_email_verified_at' => null]);
                break;
            case 'unverified_email': $users->update(['recovery_email_verified_at' => null]);
                break;
            case 'no_totp': $this->database->table('recovery_codes')->delete();
                $totp->delete();
                break;
            case 'unconfirmed_totp': $totp->update(['confirmed_at' => null, 'last_used_timestep' => null, 'recovery_set_version' => 0, 'recovery_codes_acknowledged_at' => null, 'enrollment_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]);
                break;
            case 'disabled_totp': $totp->update(['disabled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                break;
            case 'locked_totp': $totp->update(['failed_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]);
                break;
            case 'unacknowledged_codes': $totp->update(['recovery_codes_acknowledged_at' => null]);
                break;
            case 'locked_user': $users->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]);
                break;
            case 'bootstrap_incomplete': $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
                break;
            case 'wrong_role': $this->database->table('roles')->update(['key' => 'employee']);
                break;
            case 'non_system_role': $this->database->table('roles')->update(['is_system' => 0]);
                break;
            case 'active': case 'suspended': $users->update(['status' => $state]);
                break;
            case 'terminated': $users->update(['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null, 'recovery_email_verified_at' => null]);
                break;
            case 'expired_proof': Date::setTestNow(Date::createFromTimestampUTC($this->session->get('first_owner_onboarding')['expires_at']));
                break;
            case 'swapped_session': $this->session->setId(null);
                break;
            case 'changed_password': $users->update(['password_hash' => 'changed-credential']);
                break;
        }
        // Valid new restricted proofs distinguish incomplete prerequisites from stale-proof rejection.
        if (in_array($state, ['temporary_password', 'missing_email', 'unverified_email'], true)) {
            $this->onboarding->start($this->session, $this->credentials['account_code'], $this->password);
        }
        $before = $this->owner();
        $this->reject(fn () => app(FirstOwnerActivation::class)->activate($this->session));
        $this->assertEquals($before, $this->owner());
        $this->assertNoActivation();
    }

    public function test_expired_locks_allow_activation_without_resetting_security_state(): void
    {
        $this->database->table('users')->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->database->table('user_totp_credentials')->update(['failed_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6)')]);
        $credential = $this->database->table('user_totp_credentials')->first();
        app(FirstOwnerActivation::class)->activate($this->session);
        $this->assertSame('active', $this->owner()->status);
        $this->assertSame(5, (int) $this->owner()->failed_login_attempts);
        $this->assertNotNull($this->owner()->locked_until);
        $this->assertEquals($credential, $this->database->table('user_totp_credentials')->first());
    }

    public function test_proof_expiring_at_credential_lock_prevents_all_activation_writes(): void
    {
        $deadline = $this->session->get('first_owner_onboarding')['expires_at'];
        $observed = false;
        DB::listen(function (QueryExecuted $query) use ($deadline, &$observed): void {
            if (! $observed && str_contains($query->sql, 'from `user_totp_credentials`') && str_contains($query->sql, 'for update')) {
                $observed = true;
                Date::setTestNow(Date::createFromTimestampUTC($deadline));
            }
        });
        $this->reject(fn () => app(FirstOwnerActivation::class)->activate($this->session));
        $this->assertTrue($observed);
        $this->assertSame('pending_first_login', $this->owner()->status);
        $this->assertNoActivation();
    }

    public static function failingTables(): array
    {
        return [['audit_events'], ['user_status_changes']];
    }

    #[DataProvider('failingTables')]
    public function test_persistence_failure_rolls_back_status_and_history_and_keeps_retry_proof(string $table): void
    {
        $before = $this->owner();
        $proof = $this->session->get('first_owner_onboarding');
        // Trigger DDL must occur outside a transaction because MariaDB implicitly commits DDL.
        $this->assertSame(0, $this->database->transactionLevel());
        $this->database->statement("CREATE TRIGGER crm_activation_fail BEFORE INSERT ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test rejection'");
        try {
            try {
                app(FirstOwnerActivation::class)->activate($this->session);
                $this->fail('Persistence failure must abort activation.');
            } catch (QueryException $error) {
                $this->assertSame('45000', $error->errorInfo[0]);
            }
            $this->assertEquals($before, $this->owner());
            $this->assertNoActivation();
            $this->assertSame($proof, $this->session->get('first_owner_onboarding'));
            $this->assertSame((int) $before->id, $this->onboarding->ownerId($this->session));
        } finally {
            $this->database->statement('DROP TRIGGER crm_activation_fail');
        }
        app(FirstOwnerActivation::class)->activate($this->session);
        $this->assertSame('active', $this->owner()->status);
        $this->assertSame(1, $this->database->table('audit_events')->count());
    }

    public function test_repeated_activation_and_old_proof_cannot_reenter_pending_only_services(): void
    {
        $proof = $this->session->get('first_owner_onboarding');
        $sessionId = $this->session->getId();
        app(FirstOwnerActivation::class)->activate($this->session);
        $this->reject(fn () => app(FirstOwnerActivation::class)->activate($this->session));
        $this->session->setId($sessionId);
        $this->session->put('first_owner_onboarding', $proof);
        $this->reject(fn () => app(FirstOwnerActivation::class)->activate($this->session));
        $this->reject(fn () => app(FirstOwnerCredentials::class)->verify($this->credentials['account_code'], $this->password));
        $this->reject(fn () => $this->onboarding->start($this->session, $this->credentials['account_code'], $this->password));
        $this->reject(fn () => app(FirstOwnerTotp::class)->begin($this->session));
        $this->reject(fn () => app(FirstOwnerTotp::class)->confirm($this->session, '123456'));
        $this->assertSame(1, $this->database->table('audit_events')->count());
        $this->assertSame(1, $this->database->table('user_status_changes')->count());
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public function test_surrounding_transaction_is_rejected_without_writes(): void
    {
        $this->database->beginTransaction();
        try {
            try {
                app(FirstOwnerActivation::class)->activate($this->session);
                $this->fail('Activation must not accept a surrounding transaction.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('without a surrounding transaction', $error->getMessage());
            }
            $this->assertNoActivation();
            $this->assertSame('pending_first_login', $this->owner()->status);
        } finally {
            $this->database->rollBack();
        }
    }

    public function test_waiting_activation_rechecks_status_changed_by_competing_connection(): void
    {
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
            $session = new Illuminate\Session\Store('onboarding', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, getenv('CRM_ACTIVATION_SESSION_DIR'), 120), getenv('CRM_ACTIVATION_SESSION_ID'));
            $session->start();
            try {
                $app->make(App\Identity\FirstOwnerActivation::class)->activate($session);
                echo 'accepted';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            }
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_KEY' => config('app.key'), 'CRM_ACTIVATION_SESSION_DIR' => $this->sessionDirectory,
            'CRM_ACTIVATION_SESSION_ID' => $this->session->getId(),
        ], null, 20);
        $this->database->beginTransaction();
        $this->database->table('users')->lockForUpdate()->first();
        try {
            $process->start();
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 1) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Competing activation must reach the user lock before release.');
                }
                usleep(10000);
            }
            $this->database->table('users')->update(['status' => 'active']);
            $this->database->commit();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $this->assertSame('rejected', $process->getOutput());
            $this->assertSame('active', $this->owner()->status);
            $this->assertNoActivation();
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $process->stop();
        }
    }
}
