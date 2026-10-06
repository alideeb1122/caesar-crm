<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerEmailDelivery;
use App\Identity\FirstOwnerEmailVerification;
use App\Identity\StaffEmailVerification;
use App\Identity\StaffFirstLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\ActiveOwnerTestCase;

class StaffEmailVerificationTest extends ActiveOwnerTestCase
{
    private array $staff;

    private Store $staffSession;

    private const PASSWORD = 'A permanent staff passphrase 2026!';

    protected function tearDown(): void
    {
        if (isset($this->staff)) {
            $this->database->table('outbox_events')->delete();
            $this->database->table('recovery_email_changes')->delete();
        }
        parent::tearDown();
    }

    private function prepareStaff(string $role = 'department_head'): void
    {
        $this->login($this->session, 1790800030);
        $department = app(Departments::class)->createForOwner($this->session, [
            'code' => $role === 'hr' ? 'HR' : 'VISA', 'name_ar' => 'قسم', 'name_en' => 'Department', 'display_order' => 1,
        ]);
        if ($role === 'employee') {
            $this->database->table('departments')->where('id', $department)->update(['status' => 'active']);
        }
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'موظف', 'display_name_en' => 'Staff', 'recovery_email' => 'staff@example.test',
            'department_id' => $department, 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $this->staff = $handoff + ['id' => (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id'), 'department' => $department];
        $this->staffSession = $this->store();
        app(StaffFirstLogin::class)->start($this->staffSession, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($this->staffSession, $handoff['temporary_password'], self::PASSWORD);
    }

    private function request(): void
    {
        app(StaffEmailVerification::class)->request($this->staffSession);
    }

    private function mintedToken(): string
    {
        $this->request();
        $token = bin2hex(random_bytes(32));
        // Delivery is a separate slice; this fixture represents a committed minted challenge.
        $this->database->table('recovery_email_changes')->where('user_id', $this->staff['id'])->update([
            'verification_token_hash' => hash('sha256', $token), 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'),
        ]);

        return $token;
    }

    #[DataProvider('roles')]
    public function test_verified_staff_keeps_restricted_proof_without_activation_or_totp(string $role): void
    {
        $this->prepareStaff($role);
        $token = $this->mintedToken();
        $deadline = $this->staffSession->get('staff_first_login')['expires_at'];
        $oldId = $this->staffSession->getId();
        $oldCsrf = $this->staffSession->token();
        app(StaffEmailVerification::class)->consume($this->staffSession, $token);
        $user = app(StaffFirstLogin::class)->current($this->staffSession);
        $this->assertSame($deadline, $this->staffSession->get('staff_first_login')['expires_at']);
        $this->assertNotSame($oldId, $this->staffSession->getId());
        $this->assertNotSame($oldCsrf, $this->staffSession->token());
        $this->assertNotNull($user->recovery_email_verified_at);
        $this->assertSame('pending_first_login', $user->status);
        foreach (['user_sessions', 'user_totp_credentials', 'recovery_codes'] as $table) {
            $this->assertSame(0, $this->database->table($table)->where('user_id', $user->id)->count());
        }
        $this->reject(fn () => app(StaffEmailVerification::class)->consume($this->staffSession, $token));
        $this->reject(fn () => $this->request());
        $this->assertSame(1, $this->database->table('recovery_email_changes')->count());
        $this->staffSession->save();
        $saved = file_get_contents($this->sessionDirectory.'/'.$this->staffSession->getId());
        $this->assertStringNotContainsString($token, $saved);
        $this->assertStringNotContainsString(self::PASSWORD, $saved);
    }

    public static function roles(): array
    {
        return [['employee'], ['department_head'], ['hr']];
    }

    public function test_request_is_secret_free_and_owner_worker_does_not_pick_it_up(): void
    {
        $this->prepareStaff();
        $this->request();
        $challenge = $this->database->table('recovery_email_changes')->first();
        $event = $this->database->table('outbox_events')->first();
        $this->assertNull($challenge->verification_token_hash);
        $this->assertNull($challenge->expires_at);
        $this->assertSame(StaffEmailVerification::EVENT, $event->event_type);
        $this->assertSame(StaffEmailVerification::EVENT.':'.$challenge->id, $event->event_key);
        $this->assertSame('recovery_email_changes:'.$challenge->id, $event->payload_ref);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => 'smtp.example.test', 'port' => 465, 'timeout' => 10]);
        config()->set('mail.from.address', 'sender@example.test');
        config()->set('app.url', 'https://staging.crm.caesar-road.com');
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], app(FirstOwnerEmailDelivery::class)->deliverDue());
        $this->assertSame('queued', $this->database->table('outbox_events')->value('state'));
        $this->assertSame(0, (int) $this->database->table('outbox_events')->value('attempt_count'));
        $this->assertNull($this->database->table('recovery_email_changes')->value('cancelled_at'));
    }

    public function test_minute_hour_boundaries_and_cancelled_requests_count(): void
    {
        $this->prepareStaff();
        $this->request();
        $firstId = $this->database->table('recovery_email_changes')->value('id');
        $this->clock(1790800089);
        $this->reject(fn () => $this->request());
        for ($index = 1; $index < 5; $index++) {
            $this->clock(1790800030 + $index * 60);
            $this->request();
        }
        $this->assertSame(5, $this->database->table('recovery_email_changes')->count());
        $this->assertNotNull($this->database->table('recovery_email_changes')->where('id', $firstId)->value('cancelled_at'));
        $this->assertSame('cancelled', $this->database->table('outbox_events')->where('aggregate_id', $firstId)->value('state'));
        $this->clock(1790803629);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD);
        $this->reject(fn () => $this->request());
        $this->clock(1790803630);
        $this->request();
        $this->assertSame(6, $this->database->table('recovery_email_changes')->count());
    }

    #[DataProvider('invalidChallenges')]
    public function test_invalid_token_or_wrong_event_cannot_mark_email_verified(string $variant): void
    {
        $this->prepareStaff();
        $token = $this->mintedToken();
        match ($variant) {
            'wrong' => $token = bin2hex(random_bytes(32)),
            'expired' => $this->database->table('recovery_email_changes')->update(['expires_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'cancelled' => $this->database->table('recovery_email_changes')->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'email' => $this->database->table('recovery_email_changes')->update(['pending_email' => 'other@example.test']),
            'owner-event' => $this->database->table('outbox_events')->update(['event_type' => 'identity.recovery_email_verification']),
            'other-user' => $this->database->table('recovery_email_changes')->update(['user_id' => $this->database->table('users')->where('account_code', $this->credentials['account_code'])->value('id')]),
        };
        $this->reject(fn () => app(StaffEmailVerification::class)->consume($this->staffSession, $token));
        $this->assertNull($this->database->table('users')->where('id', $this->staff['id'])->value('recovery_email_verified_at'));
        $this->assertNull($this->database->table('recovery_email_changes')->value('verified_at'));
        $this->assertSame($this->staff['id'], (int) app(StaffFirstLogin::class)->current($this->staffSession)->id);
    }

    public static function invalidChallenges(): array
    {
        return array_map(fn ($variant) => [$variant], ['wrong', 'expired', 'cancelled', 'email', 'owner-event', 'other-user']);
    }

    #[DataProvider('securityChanges')]
    public function test_changed_security_state_prevents_consume_and_verification(array $changes): void
    {
        $this->prepareStaff();
        $token = $this->mintedToken();
        $this->database->table('users')->where('id', $this->staff['id'])->update($changes);
        $this->reject(fn () => app(StaffEmailVerification::class)->consume($this->staffSession, $token));
        $this->assertFalse($this->staffSession->has('staff_first_login'));
        $this->assertNull($this->database->table('recovery_email_changes')->value('verified_at'));
    }

    public static function securityChanges(): array
    {
        return [[['recovery_email' => 'changed@example.test']], [['status' => 'suspended']], [['locked_until' => '2099-01-01 00:00:00']], [['current_department_id' => null]]];
    }

    public function test_owner_and_staff_sessions_cannot_use_each_others_email_service(): void
    {
        $this->prepareStaff();
        $this->reject(fn () => app(StaffEmailVerification::class)->request($this->session));
        $this->reject(fn () => app(FirstOwnerEmailVerification::class)->request($this->staffSession));
        $this->assertSame(0, $this->database->table('recovery_email_changes')->count());
    }

    #[DataProvider('operations')]
    public function test_expiry_after_user_lock_prevents_any_write(string $operation): void
    {
        $this->prepareStaff();
        $token = $operation === 'consume' ? $this->mintedToken() : '';
        $deadline = $this->staffSession->get('staff_first_login')['expires_at'];
        $locked = false;
        DB::listen(function (QueryExecuted $query) use ($deadline, &$locked): void {
            if (! $locked && str_contains($query->sql, 'from `users`') && str_contains($query->sql, 'for update')) {
                $locked = true;
                Date::setTestNow(Date::createFromTimestampUTC($deadline));
            }
        });
        $this->reject(fn () => $operation === 'consume'
            ? app(StaffEmailVerification::class)->consume($this->staffSession, $token) : $this->request());
        $this->assertTrue($locked);
        $this->assertFalse($this->staffSession->has('staff_first_login'));
        $this->assertSame($operation === 'consume' ? 1 : 0, $this->database->table('recovery_email_changes')->count());
        $this->assertSame(0, $this->database->table('recovery_email_changes')->whereNotNull('verified_at')->count());
    }

    public static function operations(): array
    {
        return [['request'], ['consume']];
    }

    #[DataProvider('postCommitChanges')]
    public function test_post_commit_change_discards_proof_but_keeps_verified_progress(string $change): void
    {
        $this->prepareStaff();
        $token = $this->mintedToken();
        $deadline = $this->staffSession->get('staff_first_login')['expires_at'];
        $injected = false;
        $this->database->beforeExecuting(function (string $query) use ($change, $deadline, &$injected): void {
            if ($injected || $this->database->transactionLevel() !== 0
                || ! str_contains($query, 'from `users`')
                || $this->database->table('recovery_email_changes')->value('verified_at') === null) {
                return;
            }
            $injected = true;
            if ($change === 'deadline') {
                Date::setTestNow(Date::createFromTimestampUTC($deadline));
            } else {
                $this->database->table('users')->where('id', $this->staff['id'])->update([
                    'recovery_email' => 'changed@example.test',
                ]);
            }
        });
        try {
            app(StaffEmailVerification::class)->consume($this->staffSession, $token);
            $this->fail('Changed or expired setup proof must be discarded after commit.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('staff_first_login', $error->errors());
        }
        $this->assertTrue($injected);
        $this->assertFalse($this->staffSession->has('staff_first_login'));
        $this->assertNotNull($this->database->table('recovery_email_changes')->value('verified_at'));
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $this->assertNotNull($user->recovery_email_verified_at);
        $this->assertSame('pending_first_login', $user->status);
        foreach (['user_sessions', 'user_totp_credentials', 'recovery_codes'] as $table) {
            $this->assertSame(0, $this->database->table($table)->where('user_id', $user->id)->count());
        }
    }

    public static function postCommitChanges(): array
    {
        return [['deadline'], ['email']];
    }

    public function test_outbox_failure_rolls_back_replacement_cancellation(): void
    {
        $this->prepareStaff();
        $this->request();
        $this->clock(1790800090);
        $injected = false;
        $this->database->beforeExecuting(function (string $query) use (&$injected): void {
            if (! $injected && str_starts_with($query, 'insert into `outbox_events`')) {
                $injected = true;
                throw new \RuntimeException('Injected outbox failure.');
            }
        });
        try {
            $this->request();
            $this->fail('Persistence failure must propagate.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected outbox failure.', $error->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame(1, $this->database->table('recovery_email_changes')->count());
        $this->assertNull($this->database->table('recovery_email_changes')->value('cancelled_at'));
        $this->assertSame('queued', $this->database->table('outbox_events')->value('state'));
    }

    public function test_temporary_password_cannot_request_email_before_replacement(): void
    {
        $this->prepareStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update([
            'password_hash' => Hash::make($this->staff['temporary_password']), 'must_change_password' => 1,
            'password_changed_at' => null, 'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 24 HOUR'),
        ]);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], $this->staff['temporary_password']);
        $this->reject(fn () => $this->request());
        $this->assertSame(0, $this->database->table('recovery_email_changes')->count());
        $this->assertSame(1, (int) app(StaffFirstLogin::class)->current($this->staffSession)->must_change_password);
    }

    #[DataProvider('operations')]
    public function test_two_blocked_operations_have_exactly_one_success(string $operation): void
    {
        $this->prepareStaff();
        $token = $operation === 'consume' ? $this->mintedToken() : '';
        $this->staffSession->save();
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800030));
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800030');
            $session = new Illuminate\Session\Store('staff', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, getenv('CRM_EMAIL_SESSION_DIR'), 120), getenv('CRM_EMAIL_SESSION_ID'));
            $session->start();
            try {
                $email = $app->make(App\Identity\StaffEmailVerification::class);
                if (getenv('CRM_EMAIL_OPERATION') === 'consume') {
                    $email->consume($session, getenv('CRM_EMAIL_TOKEN'));
                } else {
                    $email->request($session);
                }
                $session->save();
                echo 'accepted';
            } catch (Illuminate\Validation\ValidationException) {
                echo 'rejected';
            }
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('users')->where('id', $this->staff['id'])->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
                    'APP_KEY' => config('app.key'), 'CRM_EMAIL_TOKEN' => $token, 'CRM_EMAIL_OPERATION' => $operation,
                    'CRM_EMAIL_SESSION_DIR' => $this->sessionDirectory, 'CRM_EMAIL_SESSION_ID' => $this->staffSession->getId(),
                ], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both staff operations must reach the user lock.');
                }
                usleep(10000);
            }
            $this->database->rollBack();
            $outcomes = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $outcomes[] = $process->getOutput();
            }
            sort($outcomes);
            $this->assertSame(['accepted', 'rejected'], $outcomes);
            $this->assertSame(1, $this->database->table('recovery_email_changes')->count());
            $this->assertSame($operation === 'consume' ? 1 : 0, $this->database->table('recovery_email_changes')->whereNotNull('verified_at')->count());
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    }
}
