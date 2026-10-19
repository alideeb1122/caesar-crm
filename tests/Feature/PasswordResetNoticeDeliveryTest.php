<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerEmailDelivery;
use App\Identity\PasswordResetConsumption;
use App\Identity\PasswordResetDelivery;
use App\Identity\PasswordResetNoticeDelivery;
use App\Identity\PasswordResetRequests;
use App\Identity\StaffEmailDelivery;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;
use Tests\Support\StaffVerificationTransport;

class PasswordResetNoticeDeliveryTest extends StaffSetupTestCase
{
    private const NEW_PASSWORD = 'A recovered staff passphrase 2026!';

    private StaffVerificationTransport $transport;

    private string $token;

    /** A used reset and its queued notice, through the real request, delivery and consume services. */
    private function reset(string $locale = 'ar'): void
    {
        $this->activeStaff();
        $this->database->table('users')->where('id', $this->staff['id'])->update(['preferred_locale' => $locale]);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $link = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($link);
        app(PasswordResetRequests::class)->request($this->staff['account_code']);
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], app(PasswordResetDelivery::class)->deliverDue());
        $this->assertSame(1, preg_match('/#token=([^\s]+)/', $link->messages[0]->getTextBody(), $matches));
        $this->token = rawurldecode($matches[1]);
        // Nothing is queued or sent before the password actually changes.
        $this->assertSame(0, $this->notice()->count());
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        app(PasswordResetConsumption::class)->consume($this->token, self::NEW_PASSWORD);
        $this->transport = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
    }

    private function deliver(): array
    {
        return app(PasswordResetNoticeDelivery::class)->deliverDue();
    }

    private function notice(): Builder
    {
        return $this->database->table('outbox_events')->where('event_type', PasswordResetConsumption::NOTICE_EVENT);
    }

    private function usedId(): int
    {
        return (int) $this->database->table('password_reset_tokens')->whereNotNull('used_at')->sole()->id;
    }

    private function sentTo(): array
    {
        return array_map(fn (RawMessage $message) => $message->getTo()[0]->getAddress(), $this->transport->messages);
    }

    public static function locales(): array
    {
        return [['ar'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_used_reset_sends_one_localized_notice_without_secrets(string $locale): void
    {
        $this->reset($locale);
        $id = $this->usedId();
        $event = $this->notice()->sole();
        $this->assertSame([PasswordResetConsumption::NOTICE_EVENT.':'.$id, 'password_reset_token', $id, 'password_reset_tokens:'.$id, 'queued'],
            [$event->event_key, $event->aggregate_kind, (int) $event->aggregate_id, $event->payload_ref, $event->state]);

        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame(['staff@example.test'], $this->sentTo());
        $message = $this->transport->messages[0];
        $this->assertSame(trans('password_recovery.notice_subject', [], $locale), $message->getSubject());
        $this->assertSame(trans('password_recovery.notice_message', [], $locale), $message->getTextBody());
        $this->assertStringContainsString(trans('identity_mail.notice.title', [], $locale), $message->getHtmlBody());
        $this->assertStringNotContainsString('href=', $message->getHtmlBody());
        $this->assertStringNotContainsString('#token=', $message->getHtmlBody());
        foreach ([$this->token, rawurlencode($this->token), self::NEW_PASSWORD, self::PASSWORD, 'token', 'http', '/password'] as $secret) {
            $this->assertStringNotContainsString($secret, $message->getSubject().$message->getTextBody());
        }
        $event = $this->notice()->sole();
        $this->assertSame(['completed', 1, null, null], [$event->state, (int) $event->attempt_count, $event->locked_until, $event->last_safe_error_code]);
        $persisted = json_encode([$this->database->table('outbox_events')->get(), $this->database->table('audit_events')->get()], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('staff@example.test', $persisted);

        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
    }

    public static function stillNotified(): array
    {
        return [['suspended'], ['login-locked'], ['pending-email-change']];
    }

    /** A security notice is not a sign-in link: it goes to the retained verified address, never to pending_email. */
    #[DataProvider('stillNotified')]
    public function test_notice_reaches_retained_verified_address_without_requiring_login_eligibility(string $case): void
    {
        $this->reset();
        $users = $this->database->table('users')->where('id', $this->staff['id']);
        match ($case) {
            'suspended' => $users->update(['status' => 'suspended']),
            'login-locked' => $users->update(['failed_login_attempts' => 5, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 HOUR')]),
            'pending-email-change' => $this->database->table('recovery_email_changes')->insert([
                'user_id' => $this->staff['id'], 'old_email' => 'staff@example.test', 'pending_email' => 'new@example.test',
                'requested_by_user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]),
        };
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame(['staff@example.test'], $this->sentTo());
    }

    public function test_existing_workers_ignore_the_notice_and_notice_worker_ignores_other_types(): void
    {
        $this->reset();
        foreach ([FirstOwnerEmailDelivery::class, StaffEmailDelivery::class, PasswordResetDelivery::class] as $worker) {
            $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], app($worker)->deliverDue());
        }
        $this->assertSame('queued', $this->notice()->value('state'));
        $this->notice()->update(['event_type' => 'identity.staff_password_reset_notice_other']);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame('queued', $this->database->table('outbox_events')->where('event_type', 'identity.staff_password_reset_notice_other')->value('state'));
        $this->assertCount(0, $this->transport->messages);
    }

    public static function ineligibleAtClaim(): array
    {
        return array_map(fn ($case) => [$case], [
            'wrong-key', 'wrong-kind', 'wrong-ref', 'unused-source', 'missing-source',
            'unverified', 'terminated', 'verified-after-reset',
        ]);
    }

    #[DataProvider('ineligibleAtClaim')]
    public function test_misrouted_or_unaddressable_notice_is_cancelled_without_send(string $case): void
    {
        $this->reset();
        $users = $this->database->table('users')->where('id', $this->staff['id']);
        $retarget = fn (int $id) => $this->notice()->update([
            'aggregate_id' => $id, 'event_key' => PasswordResetConsumption::NOTICE_EVENT.':'.$id, 'payload_ref' => 'password_reset_tokens:'.$id,
        ]);
        match ($case) {
            'wrong-key' => $this->notice()->update(['event_key' => PasswordResetConsumption::NOTICE_EVENT.':999999']),
            'wrong-kind' => $this->notice()->update(['aggregate_kind' => 'recovery_email_change']),
            'wrong-ref' => $this->notice()->update(['payload_ref' => 'recovery_email_changes:'.$this->usedId()]),
            // A forged notice for a reset that never changed a password.
            'unused-source' => $retarget($this->database->table('password_reset_tokens')->insertGetId([
                'user_id' => $this->staff['id'], 'created_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ])),
            'missing-source' => $retarget(999999),
            'unverified' => $users->update(['recovery_email_verified_at' => null]),
            // Termination clears the address by policy.
            'terminated' => $users->update(['status' => 'terminated', 'password_hash' => null, 'recovery_email' => null, 'recovery_email_verified_at' => null]),
            // Only an address already verified when the password changed may be told about it.
            'verified-after-reset' => $users->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 SECOND')]),
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], $this->deliver());
        $this->assertCount(0, $this->transport->messages);
        $event = $this->notice()->sole();
        $this->assertSame(['cancelled', 'ineligible', 0], [$event->state, $event->last_safe_error_code, (int) $event->attempt_count]);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
    }

    public static function changedAfterClaim(): array
    {
        return [['email'], ['accent-equivalent-email'], ['unverified'], ['source-unused']];
    }

    #[DataProvider('changedAfterClaim')]
    public function test_recipient_or_source_change_after_claim_cancels_before_transport(string $case): void
    {
        $this->reset();
        $changed = false;
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$changed, $case): void {
            if ($changed || $event->connectionName !== 'mariadb' || $event->connection->transactionLevel() !== 0
                || $this->notice()->value('state') !== 'processing') {
                return;
            }
            $changed = true;
            $users = $this->database->table('users')->where('id', $this->staff['id']);
            match ($case) {
                // Still verified, but not the address read at claim.
                'email' => $users->update(['recovery_email' => 'other@example.test']),
                // Same verification timestamp; equal to the claimed address only under an accent-insensitive collation.
                'accent-equivalent-email' => $users->update(['recovery_email' => 'staff@exámple.test']),
                'unverified' => $users->update(['recovery_email_verified_at' => null]),
                'source-unused' => $this->database->table('password_reset_tokens')->where('id', $this->usedId())->update(['used_at' => null]),
            };
        });
        $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], $this->deliver());
        $this->assertTrue($changed);
        $this->assertCount(0, $this->transport->messages);
        $event = $this->notice()->sole();
        $this->assertSame(['cancelled', 'ineligible_before_send', null], [$event->state, $event->last_safe_error_code, $event->locked_until]);
        if ($case === 'accent-equivalent-email') {
            // The fixture is a real trap: equal under the tables' default collation, different bytes.
            $pair = ['staff@exámple.test', 'staff@example.test'];
            $this->assertSame(1, (int) $this->database->selectOne('SELECT ? = ? COLLATE utf8mb4_unicode_ci AS same', $pair)->same);
            $this->assertSame(0, (int) $this->database->selectOne('SELECT BINARY ? = BINARY ? AS same', $pair)->same);
            $this->assertNotNull($this->database->table('users')->where('id', $this->staff['id'])->value('recovery_email_verified_at'));
        }
    }

    public function test_uncertain_smtp_outcome_is_redacted_and_never_retried(): void
    {
        $this->reset();
        $this->transport->duringSend = function (RawMessage $message): void {
            throw new RuntimeException('Secret staff@example.test '.$message->toString());
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->deliver());
        $event = $this->notice()->sole();
        $this->assertSame(['unknown', 'smtp_outcome_unknown'], [$event->state, $event->last_safe_error_code]);
        $this->assertStringNotContainsString('staff@example.test', json_encode($event));
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_lease_lost_during_smtp_cannot_be_closed_by_the_late_worker(): void
    {
        $this->reset();
        $this->transport->duringSend = function (): void {
            $this->clock(1790800030 + 300);
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $event = $this->notice()->sole();
        $this->assertSame(['processing', 1, null], [$event->state, (int) $event->attempt_count, $event->completed_at]);
        // Possibly accepted by SMTP, but outside the lease: recorded as unknown, never resent.
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->deliver());
        $event = $this->notice()->sole();
        $this->assertSame(['unknown', 'lease_expired_after_claim', 1], [$event->state, $event->last_safe_error_code, (int) $event->attempt_count]);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_finalize_is_fenced_by_attempt_when_another_worker_closed_the_claim(): void
    {
        $this->reset();
        $this->transport->duringSend = function (): void {
            $this->notice()->update(['state' => 'unknown', 'locked_until' => null, 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'), 'last_safe_error_code' => 'lease_expired_after_claim']);
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $event = $this->notice()->sole();
        $this->assertSame(['unknown', 'lease_expired_after_claim'], [$event->state, $event->last_safe_error_code]);
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_live_lease_is_skipped_and_expired_lease_is_unknown_without_send(): void
    {
        $this->reset();
        $this->notice()->update(['state' => 'processing', 'attempt_count' => 1, 'locked_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 300 SECOND')]);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertSame('processing', $this->notice()->value('state'));
        $this->clock(1790800330);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->deliver());
        $event = $this->notice()->sole();
        $this->assertSame(['unknown', 'lease_expired_after_claim', 1], [$event->state, $event->last_safe_error_code, (int) $event->attempt_count]);
        $this->assertCount(0, $this->transport->messages);
    }

    public function test_untrusted_transport_or_limit_refuses_before_claim(): void
    {
        $this->reset();
        config()->set('mail.default', 'log');
        foreach ([['email_delivery_transport_not_allowed', 10], ['email_delivery_invalid_context', 0], ['email_delivery_invalid_context', 101]] as [$expected, $limit]) {
            try {
                app(PasswordResetNoticeDelivery::class)->deliverDue($limit);
                $this->fail('Untrusted delivery configuration or an unbounded batch must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame($expected, $error->getMessage());
            }
            config()->set('mail.default', 'smtp');
        }
        $this->assertSame(['queued', 0], [$this->notice()->value('state'), (int) $this->notice()->value('attempt_count')]);
        $this->assertCount(0, $this->transport->messages);
    }

    public function test_competing_workers_claim_and_send_exactly_once(): void
    {
        $this->reset();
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
            $transport = new Tests\Support\StaffVerificationTransport;
            Illuminate\Support\Facades\Mail::mailer('smtp')->setSymfonyTransport($transport);
            Illuminate\Support\Facades\Date::setTestNow(Illuminate\Support\Facades\Date::createFromTimestampUTC(1790800030));
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = 1790800030');
            $counts = $app->make(App\Identity\PasswordResetNoticeDelivery::class)->deliverDue();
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
        // The waiter sees the committed processing lease and sends nothing.
        $this->assertSame([[0, 0, 0, 0], [1, 0, 0, 1]], $outcomes);
        $event = $this->notice()->sole();
        $this->assertSame(['completed', 1], [$event->state, (int) $event->attempt_count]);
    }
}
