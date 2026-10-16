<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerEmailDelivery;
use App\Identity\PasswordResetRequests;
use App\Identity\StaffActivation;
use App\Identity\StaffEmailDelivery;
use App\Identity\StaffFirstLogin;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;

class PasswordResetRequestsTest extends StaffSetupTestCase
{
    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('outbox_events')->delete();
            $this->database->table('password_reset_tokens')->delete();
        }
        parent::tearDown();
    }

    private function activated(string $role = 'department_head'): void
    {
        $this->prepareStaff($role);
        $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($this->staffSession);
    }

    private function request(?string $accountCode = null): void
    {
        app(PasswordResetRequests::class)->request($accountCode ?? $this->staff['account_code']);
    }

    private function resetEvents(): Builder
    {
        return $this->database->table('outbox_events')->where('event_type', PasswordResetRequests::EVENT);
    }

    public static function roles(): array
    {
        return [['employee'], ['department_head'], ['hr']];
    }

    #[DataProvider('roles')]
    public function test_eligible_staff_request_queues_reference_only_event_without_credential_changes(string $role): void
    {
        $this->activated($role);
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $audits = $this->database->table('audit_events')->count();
        $this->assertNull(app(PasswordResetRequests::class)->request($this->staff['account_code']));
        $token = $this->database->table('password_reset_tokens')->sole();
        $this->assertSame($this->staff['id'], (int) $token->user_id);
        foreach (['token_hash', 'expires_at', 'used_at', 'revoked_at'] as $column) {
            $this->assertNull($token->{$column}, $column);
        }
        $this->assertSame('2026-09-30 20:27:10.000000', $token->created_at);
        $event = $this->resetEvents()->sole();
        $this->assertSame(PasswordResetRequests::EVENT.':'.$token->id, $event->event_key);
        $this->assertSame('password_reset_token', $event->aggregate_kind);
        $this->assertSame((int) $token->id, (int) $event->aggregate_id);
        $this->assertSame('password_reset_tokens:'.$token->id, $event->payload_ref);
        $this->assertSame('queued', $event->state);
        $this->assertSame($token->created_at, $event->available_at);
        $persisted = json_encode([$token, $event], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['staff@example.test', $this->staff['account_code'], self::PASSWORD, $this->staff['temporary_password']] as $secret) {
            $this->assertStringNotContainsString($secret, $persisted);
        }
        // Request alone never changes credentials, sessions, audit or the verified email.
        $this->assertEquals($user, $this->database->table('users')->where('id', $this->staff['id'])->first());
        $this->assertSame($audits, $this->database->table('audit_events')->count());
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->count());
        $this->assertSame(0, $this->database->table('recovery_email_changes')->count());
    }

    public function test_existing_email_workers_never_claim_reset_events(): void
    {
        $this->activated();
        $this->request();
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => 'smtp.example.test', 'port' => 465, 'timeout' => 10]);
        config()->set('mail.from.address', 'sender@example.test');
        config()->set('app.url', 'https://staging.crm.caesar-road.com');
        foreach ([FirstOwnerEmailDelivery::class, StaffEmailDelivery::class] as $worker) {
            $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], app($worker)->deliverDue());
        }
        $event = $this->resetEvents()->sole();
        $this->assertSame('queued', $event->state);
        $this->assertSame(0, (int) $event->attempt_count);
        $this->assertNull($this->database->table('password_reset_tokens')->value('token_hash'));
    }

    public static function ineligible(): array
    {
        return array_map(fn ($variant) => [$variant], [
            'unknown', 'lowercase-code', 'owner', 'pending', 'suspended', 'terminated', 'forced-change',
            'no-permanent-password', 'unverified-email', 'pending-email-change', 'wrong-role-scope',
        ]);
    }

    #[DataProvider('ineligible')]
    public function test_ineligible_or_unknown_accounts_get_the_same_void_without_writes(string $variant): void
    {
        $variant === 'pending' ? $this->prepareStaff() : $this->activated($variant === 'wrong-role-scope' ? 'hr' : 'department_head');
        $users = $this->database->table('users')->where('id', $this->staff['id']);
        $code = $this->staff['account_code'];
        match ($variant) {
            'unknown' => $code = 'CR-9999',
            'lowercase-code' => $code = strtolower($code),
            'owner' => $code = $this->credentials['account_code'],
            'pending' => null,
            'suspended' => $users->update(['status' => 'suspended']),
            'terminated' => $users->update(['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null, 'recovery_email_verified_at' => null]),
            'forced-change' => $users->update(['must_change_password' => 1, 'temporary_password_expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 24 HOUR')]),
            'no-permanent-password' => $users->update(['password_changed_at' => null]),
            'unverified-email' => $users->update(['recovery_email_verified_at' => null]),
            'pending-email-change' => $this->database->table('recovery_email_changes')->insert([
                'user_id' => $this->staff['id'], 'old_email' => 'staff@example.test', 'pending_email' => 'new@example.test',
                'requested_by_user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]),
            // HR outside the HR department is not a staff role in scope.
            'wrong-role-scope' => $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'OPS']),
        };
        $outbox = $this->database->table('outbox_events')->count();
        $this->assertNull(app(PasswordResetRequests::class)->request($code));
        $this->assertSame(0, $this->database->table('password_reset_tokens')->count());
        $this->assertSame($outbox, $this->database->table('outbox_events')->count());
    }

    public function test_security_lock_does_not_block_recovery_request(): void
    {
        $this->activated();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE')]);
        $this->request();
        $this->assertSame(1, $this->database->table('password_reset_tokens')->count());
    }

    public function test_replacement_revokes_unused_requests_and_cancels_only_queued_events(): void
    {
        $this->activated();
        $this->request();
        $queued = (int) $this->database->table('password_reset_tokens')->value('id');
        $this->clock(1790800090);
        $this->request();
        $inFlight = (int) $this->database->table('password_reset_tokens')->max('id');
        // Fixture: two unused rows (one queued, one mid-delivery) plus used history must all be handled by one replacement.
        $this->database->table('password_reset_tokens')->where('id', $queued)->update(['revoked_at' => null]);
        $this->database->table('password_reset_tokens')->insert([
            'user_id' => $this->staff['id'], 'token_hash' => hash('sha256', 'used'), 'expires_at' => '2026-09-30 20:40:00.000000',
            'used_at' => '2026-09-30 20:27:00.000000', 'created_at' => '2026-09-30 20:26:00.000000',
        ]);
        $used = (int) $this->database->table('password_reset_tokens')->whereNotNull('used_at')->value('id');
        $this->database->table('outbox_events')->where('aggregate_id', $queued)->update(['state' => 'queued', 'completed_at' => null]);
        $this->database->table('outbox_events')->where('aggregate_id', $inFlight)->update([
            'state' => 'processing', 'attempt_count' => 1, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 300 SECOND'),
        ]);
        $this->clock(1790800150);
        $this->request();
        $latest = (int) $this->database->table('password_reset_tokens')->max('id');
        $tokens = $this->database->table('password_reset_tokens')->get()->keyBy('id');
        $this->assertSame('2026-09-30 20:29:10.000000', $tokens[$queued]->revoked_at);
        $this->assertSame('2026-09-30 20:29:10.000000', $tokens[$inFlight]->revoked_at);
        $this->assertNull($tokens[$used]->revoked_at);
        $this->assertNull($tokens[$latest]->revoked_at);
        $events = $this->resetEvents()->get()->keyBy('aggregate_id');
        $this->assertSame('cancelled', $events[$queued]->state);
        $this->assertSame('2026-09-30 20:29:10.000000', $events[$queued]->completed_at);
        // Processing stays for the delivery slice to recheck revocation; this slice never fakes its outcome.
        $this->assertSame('processing', $events[$inFlight]->state);
        $this->assertSame('queued', $events[$latest]->state);
        $this->assertSame(1, $this->database->table('password_reset_tokens')->whereNull('used_at')->whereNull('revoked_at')->count());
    }

    public function test_minute_and_hour_caps_silently_count_revoked_requests(): void
    {
        $this->activated();
        $this->request();
        $first = (int) $this->database->table('password_reset_tokens')->value('id');
        $this->clock(1790800089);
        $this->request();
        $this->assertSame(1, $this->database->table('password_reset_tokens')->count());
        $this->assertNull($this->database->table('password_reset_tokens')->where('id', $first)->value('revoked_at'));
        $this->assertSame('queued', $this->resetEvents()->value('state'));
        for ($index = 1; $index < 5; $index++) {
            $this->clock(1790800030 + $index * 60);
            $this->request();
        }
        $this->assertSame(5, $this->database->table('password_reset_tokens')->count());
        $this->assertSame(4, $this->database->table('password_reset_tokens')->whereNotNull('revoked_at')->count());
        $this->clock(1790803629);
        $this->request();
        $this->assertSame(5, $this->database->table('password_reset_tokens')->count());
        $this->assertSame(1, $this->resetEvents()->where('state', 'queued')->count());
        $this->clock(1790803630);
        $this->request();
        $this->assertSame(6, $this->database->table('password_reset_tokens')->count());
        $this->assertSame(1, $this->resetEvents()->where('state', 'queued')->count());
    }

    public function test_outbox_failure_rolls_back_revocation_and_new_request(): void
    {
        $this->activated();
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
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertSame(1, $this->database->table('password_reset_tokens')->count());
        $this->assertNull($this->database->table('password_reset_tokens')->value('revoked_at'));
        $this->assertSame('queued', $this->resetEvents()->sole()->state);
    }

    public function test_request_refuses_a_surrounding_transaction(): void
    {
        $this->activated();
        $this->database->beginTransaction();
        try {
            $this->request();
            $this->fail('A surrounding transaction must be refused.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Staff login requires MariaDB without a surrounding transaction.', $error->getMessage());
        } finally {
            $this->database->rollBack();
        }
        $this->assertSame(0, $this->database->table('password_reset_tokens')->count());
    }

    public function test_two_blocked_requests_serialize_on_the_user_and_replace_once(): void
    {
        $this->activated();
        $this->request();
        $first = (int) $this->database->table('password_reset_tokens')->value('id');
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800090));
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800090');
            $app->make(App\Identity\PasswordResetRequests::class)->request(getenv('CRM_RESET_ACCOUNT_CODE'));
            echo 'void';
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('users')->where('id', $this->staff['id'])->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
                    'APP_KEY' => config('app.key'), 'CRM_RESET_ACCOUNT_CODE' => $this->staff['account_code'],
                ], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both reset requests must reach the user lock.');
                }
                usleep(10000);
            }
            $this->database->rollBack();
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $this->assertSame('void', $process->getOutput());
            }
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach ($processes as $process) {
                $process->stop();
            }
        }
        // The second waiter sees the first's committed row and is held by the 60-second cap.
        $this->assertSame(2, $this->database->table('password_reset_tokens')->count());
        $this->assertNotNull($this->database->table('password_reset_tokens')->where('id', $first)->value('revoked_at'));
        $this->assertSame(1, $this->database->table('password_reset_tokens')->whereNull('revoked_at')->count());
        $this->assertSame(['cancelled', 'queued'], $this->resetEvents()->orderBy('id')->pluck('state')->all());
    }
}
