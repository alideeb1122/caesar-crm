<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerActivationProgress;
use App\Identity\FirstOwnerBootstrap;
use App\Identity\FirstOwnerOnboarding;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FirstOwnerOnboardingTest extends TestCase
{
    private ConnectionInterface $database;

    private array $credentials;

    private int $counterBefore;

    private Store $session;

    private FirstOwnerOnboarding $onboarding;

    private string $sessionDirectory;

    private string|false $previousExceptionArgs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousExceptionArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        Http::preventStrayRequests();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Onboarding persistence requires isolated MariaDB CI.');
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
        $this->assertSame(0, $this->database->table('users')->count());
        $this->assertSame(0, $this->database->table('roles')->count());
        $this->assertSame(0, $this->database->table('departments')->count());
        $this->counterBefore = (int) $this->database->table('account_code_sequences')->where('namespace', 'OWN')->value('next_value');
        $this->credentials = app(FirstOwnerBootstrap::class)->create('crm_ci_test', 'مالك', 'Owner', 'owner@example.test', 'ar');
        $this->sessionDirectory = sys_get_temp_dir().'/crm-onboarding-'.bin2hex(random_bytes(12));
        mkdir($this->sessionDirectory, 0700);
        $this->session = $this->store();
        $this->session->start();
        $this->onboarding = app(FirstOwnerOnboarding::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->credentials)) {
            $this->database->table('audit_events')->delete();
            $this->database->table('owner_bootstrap')->where('id', 1)->update(['owner_user_id' => null, 'completed_at' => null]);
            $this->database->table('users')->delete();
            $this->database->table('roles')->delete();
            $this->database->table('departments')->delete();
            $this->database->table('account_code_sequences')->where('namespace', 'OWN')->update(['next_value' => $this->counterBefore]);
        }
        if (isset($this->sessionDirectory)) {
            // Only remove files created in this test's validated random directory, never a shared temp root.
            foreach (glob($this->sessionDirectory.'/*') as $file) {
                unlink($file);
            }
            rmdir($this->sessionDirectory);
        }
        Date::setTestNow();
        ini_set('zend.exception_ignore_args', $this->previousExceptionArgs);
        parent::tearDown();
    }

    private function store(?string $id = null): Store
    {
        return new Store('onboarding', new FileSessionHandler(new Filesystem, $this->sessionDirectory, 120), $id);
    }

    private function start(): void
    {
        $this->onboarding->start($this->session, $this->credentials['account_code'], $this->credentials['temporary_password']);
    }

    private function rejected(callable $attempt, string $field = 'onboarding'): void
    {
        try {
            $attempt();
            $this->fail('Unsafe onboarding must be rejected.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
            $this->assertSame([], $error->validator->getData());
        }
    }

    public function test_issuance_rotates_id_csrf_and_persists_only_a_restricted_proof(): void
    {
        $oldId = $this->session->getId();
        $oldToken = $this->session->token();
        $this->session->put('previous-user-data', 'must disappear');
        $this->session->save();
        $this->start();
        $this->assertNotSame($oldId, $this->session->getId());
        $this->assertNotSame($oldToken, $this->session->token());
        $this->assertFalse($this->session->has('previous-user-data'));
        $this->assertFileDoesNotExist($this->sessionDirectory.'/'.$oldId);
        $payload = $this->session->get('first_owner_onboarding');
        $this->assertSame(['user_id', 'expires_at', 'stamp'], array_keys($payload));
        $this->assertSame((int) $this->database->table('users')->value('id'), $this->onboarding->ownerId($this->session));
        $this->session->save();
        $saved = file_get_contents($this->sessionDirectory.'/'.$this->session->getId());
        foreach ([$this->credentials['temporary_password'], $this->database->table('users')->value('password_hash'), 'owner@example.test'] as $secret) {
            $this->assertStringNotContainsString($secret, $saved);
        }
        $restored = $this->store($this->session->getId());
        $restored->start();
        $this->assertSame($payload['user_id'], $this->onboarding->ownerId($restored));
        $this->assertGuest();
        $this->assertSame('pending_first_login', $this->database->table('users')->value('status'));
        Http::assertNothingSent();
    }

    public function test_progress_is_password_then_email_then_complete_without_authenticator_step(): void
    {
        $progress = app(FirstOwnerActivationProgress::class);
        $this->start();
        $this->assertSame('password', $progress->phase($this->session));
        $permanent = ' كلمة عربية '.bin2hex(random_bytes(12)).' ';
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        $this->onboarding->changePassword($this->session, $this->credentials['temporary_password'], $permanent);
        $this->assertSame('email', $progress->phase($this->session));
        $this->database->table('users')->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->rejected(fn () => $progress->phase($this->session));
        $this->onboarding->start($this->session, $this->credentials['account_code'], $permanent);
        $this->assertSame('complete', $progress->phase($this->session));
        $this->assertSame(0, $this->database->table('user_totp_credentials')->count());
        $this->assertSame('pending_first_login', $this->database->table('users')->value('status'));
    }

    public function test_read_at_899_seconds_does_not_extend_absolute_expiry_at_900(): void
    {
        Date::setTestNow(Date::now()->startOfSecond());
        $startedAt = Date::now();
        $this->start();
        $before = $this->database->table('users')->first();
        $payload = $this->session->get('first_owner_onboarding');
        Date::setTestNow($startedAt->copy()->addSeconds(899));
        $this->assertSame($payload['user_id'], $this->onboarding->ownerId($this->session));
        $this->assertSame($payload, $this->session->get('first_owner_onboarding'));
        Date::setTestNow($startedAt->copy()->addSeconds(900));
        $this->rejected(fn () => $this->onboarding->ownerId($this->session));
        $this->assertFalse($this->session->has('first_owner_onboarding'));
        $this->assertEquals($before, $this->database->table('users')->first());
    }

    #[DataProvider('tamperedSessions')]
    public function test_tampered_or_transplanted_proof_is_rejected(string $variant): void
    {
        $this->start();
        $payload = $this->session->get('first_owner_onboarding');
        if ($variant === 'session-id') {
            $this->session->regenerate(true);
        } else {
            $payload[$variant] = match ($variant) {
                'stamp' => str_repeat('0', 64), 'expires_at' => $payload['expires_at'] + 900, 'user_id' => $payload['user_id'] + 1,
            };
            $this->session->put('first_owner_onboarding', $payload);
        }
        $this->rejected(fn () => $this->onboarding->ownerId($this->session));
        $this->assertFalse($this->session->has('first_owner_onboarding'));
    }

    public static function tamperedSessions(): array
    {
        return array_map(fn ($variant) => [$variant], ['stamp', 'expires_at', 'user_id', 'session-id']);
    }

    #[DataProvider('securityChanges')]
    public function test_security_change_invalidates_the_restricted_session(string $variant): void
    {
        $this->start();
        $this->changeSecurity($variant);
        $this->rejected(fn () => $this->onboarding->ownerId($this->session));
        $this->assertFalse($this->session->has('first_owner_onboarding'));
    }

    public static function securityChanges(): array
    {
        return array_map(fn ($variant) => [$variant], ['hash', 'code', 'status', 'must-change', 'expiry', 'changed-at', 'role', 'department', 'email', 'verified-email', 'guard-time', 'guard-link', 'lock']);
    }

    private function changeSecurity(string $variant): void
    {
        switch ($variant) {
            case 'hash': $this->database->table('users')->update(['password_hash' => Hash::make(bin2hex(random_bytes(24)))]);
                break;
            case 'code': $this->database->table('users')->update(['account_code' => 'OWN-9999']);
                break;
            case 'status': $this->database->table('users')->update(['status' => 'suspended']);
                break;
            case 'must-change': $this->database->table('users')->update(['must_change_password' => 0]);
                break;
            case 'expiry': $this->database->table('users')->update(['temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 12 HOUR')]);
                break;
            case 'changed-at': $this->database->table('users')->update(['password_changed_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                break;
            case 'role':
                $roleId = $this->database->table('roles')->insertGetId(['key' => 'hr', 'name_ar' => 'موارد', 'name_en' => 'HR', 'is_system' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                $this->database->table('users')->update(['current_role_id' => $roleId]);
                break;
            case 'department':
                $departmentId = $this->database->table('departments')->insertGetId(['code' => 'RES', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations', 'status' => 'active', 'display_order' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                $this->database->table('users')->update(['current_department_id' => $departmentId]);
                break;
            case 'email': $this->database->table('users')->update(['recovery_email' => 'changed@example.test']);
                break;
            case 'verified-email': $this->database->table('users')->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                break;
            case 'guard-time': $this->database->table('owner_bootstrap')->update(['completed_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]);
                break;
            case 'guard-link': $this->database->table('owner_bootstrap')->update(['owner_user_id' => null, 'completed_at' => null]);
                break;
            case 'lock': $this->database->table('users')->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
                break;
        }
    }

    public function test_security_change_between_proof_and_issue_cannot_rebind_old_credentials(): void
    {
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed): void {
            if (! $changed && str_starts_with($query->sql, 'update `users` set `failed_login_attempts`')) {
                $changed = true;
                $this->changeSecurity('hash');
            }
        });
        $this->rejected(fn () => $this->start());
        $this->assertTrue($changed);
        $this->assertFalse($this->session->has('first_owner_onboarding'));
    }

    public function test_failed_new_start_clears_previous_session_and_counts_failure(): void
    {
        $this->start();
        $oldId = $this->session->getId();
        $this->session->save();
        $this->rejected(fn () => $this->onboarding->start($this->session, $this->credentials['account_code'], bin2hex(random_bytes(24))), 'credentials');
        $this->assertFalse($this->session->has('first_owner_onboarding'));
        $this->assertFileDoesNotExist($this->sessionDirectory.'/'.$oldId);
        $this->assertSame(1, (int) $this->database->table('users')->value('failed_login_attempts'));
    }

    private function newPassword(): string
    {
        return ' عبارة عربية '.bin2hex(random_bytes(12)).' ';
    }

    public function test_password_change_reissues_proof_with_the_same_deadline_and_rotates_old_storage(): void
    {
        Date::setTestNow(Date::now()->startOfSecond());
        $this->start();
        $before = $this->session->get('first_owner_onboarding');
        $oldId = $this->session->getId();
        $oldToken = $this->session->token();
        $this->session->save();
        Date::setTestNow(Date::now()->addMinutes(3));
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        $newPassword = $this->newPassword();
        $this->onboarding->changePassword($this->session, $this->credentials['temporary_password'], $newPassword);
        $after = $this->session->get('first_owner_onboarding');
        $this->assertSame($before['expires_at'], $after['expires_at']);
        $this->assertNotSame($before['stamp'], $after['stamp']);
        $this->assertNotSame($oldId, $this->session->getId());
        $this->assertNotSame($oldToken, $this->session->token());
        $this->assertFileDoesNotExist($this->sessionDirectory.'/'.$oldId);
        $owner = $this->database->table('users')->first();
        $this->assertTrue(Hash::check($newPassword, $owner->password_hash));
        $this->assertSame(0, (int) $owner->must_change_password);
        $this->assertSame('pending_first_login', $owner->status);
        $this->assertSame($after['user_id'], $this->onboarding->ownerId($this->session));
        $this->assertGuest();
        Http::assertSentCount(1);
        Date::setTestNow(Date::now()->setTimestamp($after['expires_at']));
        $this->rejected(fn () => $this->onboarding->ownerId($this->session));
        $this->onboarding->start($this->session, $this->credentials['account_code'], $newPassword);
        $this->assertSame($after['user_id'], $this->onboarding->ownerId($this->session));
        $this->assertSame(Date::now()->getTimestamp() + 900, $this->session->get('first_owner_onboarding')['expires_at']);
        $this->assertSame(0, (int) $this->database->table('users')->value('must_change_password'));
        Http::assertSentCount(1);
    }

    public function test_breach_check_failure_preserves_existing_proof_and_password(): void
    {
        $this->start();
        $before = $this->session->get('first_owner_onboarding');
        $hash = $this->database->table('users')->value('password_hash');
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 503)]);
        $this->rejected(fn () => $this->onboarding->changePassword($this->session, $this->credentials['temporary_password'], $this->newPassword()), 'password');
        $this->assertSame($before, $this->session->get('first_owner_onboarding'));
        $this->assertSame($hash, $this->database->table('users')->value('password_hash'));
        $this->assertSame($before['user_id'], $this->onboarding->ownerId($this->session));
    }

    public function test_expiry_after_password_commit_preserves_new_credential_for_reauthentication(): void
    {
        Date::setTestNow(Date::now()->startOfSecond());
        $this->start();
        $deadline = $this->session->get('first_owner_onboarding')['expires_at'];
        $committed = false;
        DB::listen(function (QueryExecuted $query) use ($deadline, &$committed): void {
            if (! $committed && str_starts_with($query->sql, 'update `users` set `password_hash`')) {
                $committed = true;
                Date::setTestNow(Date::now()->setTimestamp($deadline));
            }
        });
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':0')]);
        $newPassword = $this->newPassword();
        $this->rejected(fn () => $this->onboarding->changePassword($this->session, $this->credentials['temporary_password'], $newPassword));
        $this->assertTrue($committed);
        $this->assertTrue(Hash::check($newPassword, $this->database->table('users')->value('password_hash')));
        $this->assertSame(0, (int) $this->database->table('users')->value('must_change_password'));
        $this->assertFalse($this->session->has('first_owner_onboarding'));
        $this->onboarding->start($this->session, $this->credentials['account_code'], $newPassword);
        $this->assertSame((int) $this->database->table('users')->value('id'), $this->onboarding->ownerId($this->session));
        $this->assertGuest();
        Http::assertSentCount(1);
    }

    public function test_expiry_during_hibp_aborts_before_password_commit_without_losing_progress(): void
    {
        Date::setTestNow(Date::now()->startOfSecond());
        $this->start();
        $deadline = $this->session->get('first_owner_onboarding')['expires_at'];
        $hash = $this->database->table('users')->value('password_hash');
        Http::fake(function () use ($deadline) {
            Date::setTestNow(Date::now()->setTimestamp($deadline));

            return Http::response(str_repeat('A', 35).':0');
        });
        $this->rejected(fn () => $this->onboarding->changePassword($this->session, $this->credentials['temporary_password'], $this->newPassword()));
        $this->assertSame($hash, $this->database->table('users')->value('password_hash'));
        $this->assertSame(1, (int) $this->database->table('users')->value('must_change_password'));
        $this->assertFalse($this->session->has('first_owner_onboarding'));
    }

    public function test_wrong_temporary_password_cannot_bypass_attempt_counter(): void
    {
        $this->start();
        $hash = $this->database->table('users')->value('password_hash');
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->rejected(fn () => $this->onboarding->changePassword($this->session, bin2hex(random_bytes(24)), $this->newPassword()), 'credentials');
        }
        $this->assertSame(5, (int) $this->database->table('users')->value('failed_login_attempts'));
        $this->rejected(fn () => $this->onboarding->ownerId($this->session));
        $this->assertSame($hash, $this->database->table('users')->value('password_hash'));
        Http::assertNothingSent();
    }
}
