<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerEmailDelivery;
use App\Identity\PasswordResetDelivery;
use App\Identity\PasswordResetRequests;
use App\Identity\PasswordResetToken;
use App\Identity\StaffEmailDelivery;
use App\Identity\StaffSessions;
use App\Organization\Departments;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;
use Tests\Support\StaffVerificationTransport;

class StaffPasswordResetDeliveryTest extends StaffSetupTestCase
{
    private StaffVerificationTransport $transport;

    private function queue(string $role = 'department_head'): void
    {
        $this->activeStaff($role);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $this->transport = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
        app(PasswordResetRequests::class)->request($this->staff['account_code']);
    }

    private function deliver(): array
    {
        return app(PasswordResetDelivery::class)->deliverDue();
    }

    private function event(): Builder
    {
        return $this->database->table('outbox_events')->where('event_type', PasswordResetRequests::EVENT);
    }

    private function request(): object
    {
        return $this->database->table('password_reset_tokens')->orderBy('id')->first();
    }

    public static function roles(): array
    {
        return [['employee'], ['department_head'], ['hr']];
    }

    #[DataProvider('roles')]
    public function test_claim_mints_bound_hash_only_token_and_sends_encoded_fragment_once(string $role): void
    {
        $this->queue($role);
        // Expiry starts at claim, not at the earlier request.
        $this->clock(1790800150);
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
        $message = $this->transport->messages[0];
        $this->assertSame('staff@example.test', $message->getTo()[0]->getAddress());
        $this->assertSame(trans('password_recovery.subject', [], 'ar'), $message->getSubject());
        $this->assertStringContainsString('https://crm.example.test/password/reset#token=', $message->getHtmlBody());
        $this->assertStringContainsString('src="cid:', $message->getHtmlBody());
        $this->assertSame(1, preg_match('~https://crm\.example\.test/password/reset#token=([^\s]+)~', $message->getTextBody(), $matches));
        $this->assertSame(1, preg_match('/\A[A-Za-z0-9%_.~-]+\z/', $matches[1]), 'The fragment must be URL-encoded.');
        $token = rawurldecode($matches[1]);
        $this->assertSame(rawurlencode($token), $matches[1]);
        $request = $this->request();
        $this->assertSame(hash('sha256', $token), $request->token_hash);
        $this->assertSame('2026-09-30 20:27:10.000000', $request->created_at);
        $this->assertSame('2026-09-30 20:44:10.000000', $request->expires_at);
        $this->assertNull($request->used_at);
        $this->assertNull($request->revoked_at);
        $event = $this->event()->sole();
        $this->assertSame('completed', $event->state);
        $this->assertSame(1, (int) $event->attempt_count);
        $this->assertNull($event->last_safe_error_code);
        $this->assertNull($event->locked_until);

        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $payload = json_decode(Crypt::decryptString($token), true, 2, JSON_THROW_ON_ERROR);
        $this->assertSame(['purpose', 'nonce', 'fingerprint'], array_keys($payload));
        $this->assertSame('staff', $payload['purpose']);
        $this->assertSame(hash('sha256', app(StaffSessions::class)->fingerprint($user)), $payload['fingerprint']);
        $this->assertTrue(app(PasswordResetToken::class)->matches($token, 'staff', app(StaffSessions::class)->fingerprint($user)));
        $this->assertFalse(app(PasswordResetToken::class)->matches($token, 'owner', app(StaffSessions::class)->fingerprint($user)));
        $persisted = json_encode([
            $this->database->table('password_reset_tokens')->get(), $this->database->table('outbox_events')->get(),
            $this->database->table('audit_events')->get(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([$token, $matches[1], $payload['nonce'], $payload['fingerprint'], 'staff@example.test', '/password/reset'] as $secret) {
            $this->assertStringNotContainsString($secret, $persisted);
        }
        // Delivery alone never changes credentials or grants a session.
        $this->assertSame(0, $this->database->table('user_sessions')->where('user_id', $this->staff['id'])->count());
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password_hash));

        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_existing_workers_ignore_reset_events_and_reset_worker_ignores_other_types(): void
    {
        $this->queue();
        foreach ([FirstOwnerEmailDelivery::class, StaffEmailDelivery::class] as $worker) {
            $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], app($worker)->deliverDue());
        }
        $this->event()->update(['event_type' => 'identity.staff_password_reset_other']);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame('queued', $this->database->table('outbox_events')->value('state'));
        $this->assertNull($this->request()->token_hash);
        $this->assertCount(0, $this->transport->messages);
    }

    public static function ineligibleAtClaim(): array
    {
        return array_map(fn ($case) => [$case], [
            'suspended', 'unverified-email', 'replaced-unverified-email', 'pending-email-change', 'out-of-scope',
            'revoked', 'already-minted', 'newer-request', 'wrong-kind', 'wrong-key', 'wrong-ref',
        ]);
    }

    #[DataProvider('ineligibleAtClaim')]
    public function test_ineligible_or_misrouted_request_is_cancelled_without_mint_or_send(string $case): void
    {
        $this->queue();
        $users = $this->database->table('users')->where('id', $this->staff['id']);
        $tokens = $this->database->table('password_reset_tokens');
        match ($case) {
            'suspended' => $users->update(['status' => 'suspended']),
            'unverified-email' => $users->update(['recovery_email_verified_at' => null]),
            'replaced-unverified-email' => $users->update(['recovery_email' => 'other@example.test', 'recovery_email_verified_at' => null]),
            'pending-email-change' => $this->database->table('recovery_email_changes')->insert([
                'user_id' => $this->staff['id'], 'old_email' => 'staff@example.test', 'pending_email' => 'new@example.test',
                'requested_by_user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]),
            'out-of-scope' => $users->update(['current_department_id' => null]),
            'revoked' => $tokens->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'already-minted' => $tokens->update(['token_hash' => hash('sha256', 'stale'), 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 900 SECOND')]),
            // A later row without revoking this one: only the latest request may ever send.
            'newer-request' => $tokens->insert(['user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'wrong-kind' => $this->event()->update(['aggregate_kind' => 'recovery_email_change']),
            'wrong-key' => $this->event()->update(['event_key' => 'identity.staff_password_reset:999999']),
            'wrong-ref' => $this->event()->update(['payload_ref' => 'recovery_email_changes:'.$this->request()->id]),
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], $this->deliver());
        $this->assertCount(0, $this->transport->messages);
        $event = $this->event()->sole();
        $this->assertSame('cancelled', $event->state);
        $this->assertSame('ineligible', $event->last_safe_error_code);
        $this->assertSame(0, (int) $event->attempt_count);
        $request = $this->request();
        $this->assertNotNull($request->revoked_at);
        $this->assertSame($case === 'already-minted' ? hash('sha256', 'stale') : null, $request->token_hash);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
    }

    public static function changedAfterClaim(): array
    {
        return array_map(fn ($case) => [$case], [
            // Token expiry (900 s) always follows lease expiry (300 s); see the lost-lease test.
            'email', 'status', 'password', 'department', 'pending-email-change', 'revoked', 'replacement',
        ]);
    }

    #[DataProvider('changedAfterClaim')]
    public function test_change_after_claim_cancels_before_transport(string $case): void
    {
        $this->queue();
        $changed = false;
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$changed, $case): void {
            if ($changed || $event->connectionName !== 'mariadb' || $event->connection->transactionLevel() !== 0
                || $this->event()->orderBy('id')->value('state') !== 'processing') {
                return;
            }
            $changed = true;
            $users = $this->database->table('users')->where('id', $this->staff['id']);
            match ($case) {
                // Still verified and eligible, but no longer the address bound at mint.
                'email' => $users->update(['recovery_email' => 'other@example.test']),
                'status' => $users->update(['status' => 'suspended']),
                'password' => $users->update(['password_hash' => Hash::make('Another permanent passphrase 2026!')]),
                // Still an eligible head, but of another department than the one bound at mint.
                'department' => $users->update(['current_department_id' => app(Departments::class)->createForOwner($this->session, [
                    'code' => 'OPS', 'name_ar' => 'عمليات', 'name_en' => 'Operations', 'display_order' => 2,
                ])]),
                'pending-email-change' => $this->database->table('recovery_email_changes')->insert([
                    'user_id' => $this->staff['id'], 'old_email' => 'staff@example.test', 'pending_email' => 'new@example.test',
                    'requested_by_user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
                ]),
                'revoked' => $this->database->table('password_reset_tokens')->update(['revoked_at' => DB::raw('UTC_TIMESTAMP(6)')]),
                'replacement' => $this->replace(),
            };
        });
        $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], $this->deliver());
        $this->assertTrue($changed);
        $this->assertCount(0, $this->transport->messages);
        $event = $this->event()->orderBy('id')->first();
        $this->assertSame('cancelled', $event->state);
        $this->assertSame('ineligible_before_send', $event->last_safe_error_code);
        $this->assertNull($event->locked_until);
        if ($case === 'replacement') {
            // The replacement is its own queued request; the cancelled claim never sends a revoked link.
            $this->assertSame(['cancelled', 'queued'], $this->event()->orderBy('id')->pluck('state')->all());
        }
    }

    private function replace(): void
    {
        $this->clock(1790800090);
        app(PasswordResetRequests::class)->request($this->staff['account_code']);
    }

    public function test_uncertain_smtp_outcome_is_redacted_and_never_retried(): void
    {
        $this->queue();
        $this->transport->duringSend = function (RawMessage $message): void {
            throw new RuntimeException('Secret staff@example.test '.$message->toString());
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->deliver());
        $event = $this->event()->sole();
        $this->assertSame('unknown', $event->state);
        $this->assertSame('smtp_outcome_unknown', $event->last_safe_error_code);
        $this->assertStringNotContainsString('staff@example.test', json_encode($event));
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_lease_lost_during_smtp_cannot_be_closed_by_the_late_worker(): void
    {
        $this->queue();
        $this->transport->duringSend = function (): void {
            // The SMTP call outlives the lease: the stale claimant may neither complete nor cancel.
            $this->clock(1790800030 + 300);
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $event = $this->event()->sole();
        $this->assertSame('processing', $event->state);
        $this->assertSame(1, (int) $event->attempt_count);
        $this->assertNull($event->completed_at);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->deliver());
        $event = $this->event()->sole();
        $this->assertSame('unknown', $event->state);
        $this->assertSame('lease_expired_after_mint', $event->last_safe_error_code);
        $this->assertSame(1, (int) $event->attempt_count);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_finalize_is_fenced_by_attempt_when_another_worker_closed_the_claim(): void
    {
        $this->queue();
        $this->transport->duringSend = function (): void {
            // Another run already closed this attempt; the original worker must not overwrite its outcome.
            $this->event()->update(['state' => 'unknown', 'locked_until' => null, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'last_safe_error_code' => 'lease_expired_after_mint']);
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $event = $this->event()->sole();
        $this->assertSame('unknown', $event->state);
        $this->assertSame('lease_expired_after_mint', $event->last_safe_error_code);
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_live_lease_is_skipped_and_expired_lease_is_unknown_without_send(): void
    {
        $this->queue();
        $this->database->table('password_reset_tokens')->update([
            'token_hash' => hash('sha256', 'lost-in-crash'), 'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 900 SECOND'),
        ]);
        $this->event()->update(['state' => 'processing', 'attempt_count' => 1, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 300 SECOND')]);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame('processing', $this->event()->value('state'));
        $this->clock(1790800330);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->deliver());
        $event = $this->event()->sole();
        $this->assertSame('unknown', $event->state);
        $this->assertSame('lease_expired_after_mint', $event->last_safe_error_code);
        $this->assertSame(1, (int) $event->attempt_count);
        $this->assertCount(0, $this->transport->messages);
        $this->assertSame(hash('sha256', 'lost-in-crash'), $this->request()->token_hash);
    }

    public function test_untrusted_transport_origin_or_limit_refuses_before_claim(): void
    {
        $this->queue();
        foreach ([
            'email_delivery_transport_not_allowed' => fn () => config()->set('mail.default', 'log'),
            'email_delivery_origin_invalid' => fn () => config()->set('app.url', 'https://crm.example.test/app'),
        ] as $expected => $misconfigure) {
            config()->set('mail.default', 'smtp');
            config()->set('app.url', 'https://crm.example.test');
            $misconfigure();
            try {
                $this->deliver();
                $this->fail('Untrusted delivery configuration must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame($expected, $error->getMessage());
            }
        }
        foreach ([0, 101] as $limit) {
            try {
                app(PasswordResetDelivery::class)->deliverDue($limit);
                $this->fail('An unbounded batch must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame('email_delivery_invalid_context', $error->getMessage());
            }
        }
        $this->assertSame('queued', $this->event()->value('state'));
        $this->assertNull($this->request()->token_hash);
        $this->assertCount(0, $this->transport->messages);
    }

    public function test_competing_workers_claim_and_send_exactly_once(): void
    {
        $this->queue();
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'), 'unix_socket' => '',
            ]));
            config()->set('mail.default', 'smtp');
            config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
            config()->set('app.url', 'https://crm.example.test');
            $transport = new Tests\Support\StaffVerificationTransport;
            Illuminate\Support\Facades\Mail::mailer('smtp')->setSymfonyTransport($transport);
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800030));
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800030');
            $counts = $app->make(App\Identity\PasswordResetDelivery::class)->deliverDue();
            echo json_encode([$counts['completed'], $counts['cancelled'], $counts['unknown'], count($transport->messages)]);
            PHP;
        $processes = [];
        $this->database->beginTransaction();
        $this->database->table('users')->where('id', $this->staff['id'])->lockForUpdate()->first();
        try {
            for ($index = 0; $index < 2; $index++) {
                $process = new Process([PHP_BINARY, '-r', $script], base_path(), ['APP_KEY' => config('app.key')], null, 20);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 10;
            while ((int) $this->database->selectOne("SELECT COUNT(*) AS waiting FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND DB = 'crm_ci_test' AND INFO LIKE '%for update%'")->waiting < 2) {
                if (microtime(true) >= $deadline) {
                    $this->fail('Both workers must reach the user lock.');
                }
                usleep(10000);
            }
            $this->database->rollBack();
            $outcomes = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $outcomes[] = json_decode($process->getOutput(), true, 2, JSON_THROW_ON_ERROR);
            }
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach ($processes as $process) {
                $process->stop();
            }
        }
        sort($outcomes);
        // The waiter sees the committed processing lease and neither mints nor sends again.
        $this->assertSame([[0, 0, 0, 0], [1, 0, 0, 1]], $outcomes);
        $event = $this->event()->sole();
        $this->assertSame('completed', $event->state);
        $this->assertSame(1, (int) $event->attempt_count);
        $this->assertNotNull($this->request()->token_hash);
    }
}
