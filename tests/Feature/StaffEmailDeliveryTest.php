<?php

namespace Tests\Feature;

use App\Identity\FirstOwnerEmailDelivery;
use App\Identity\StaffEmailDelivery;
use App\Identity\StaffEmailVerification;
use Closure;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\RawMessage;
use Tests\Support\StaffSetupTestCase;

class StaffEmailDeliveryTest extends StaffSetupTestCase
{
    private StaffVerificationTransport $transport;

    private function queue(string $role = 'department_head'): void
    {
        $this->prepareStaff($role);
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('app.url', 'https://crm.example.test');
        $this->transport = new StaffVerificationTransport;
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
        app(StaffEmailVerification::class)->request($this->staffSession);
    }

    private function deliver(): array
    {
        return app(StaffEmailDelivery::class)->deliverDue();
    }

    #[DataProvider('roles')]
    public function test_real_delivery_routes_staff_link_and_consumer_without_activation(string $role): void
    {
        $this->queue($role);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], app(FirstOwnerEmailDelivery::class)->deliverDue());
        $this->assertSame(['completed' => 1, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
        $message = $this->transport->messages[0];
        $this->assertSame('staff@example.test', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('https://crm.example.test/staff/first-login/email/verify#token=', $message->getTextBody());
        $this->assertStringNotContainsString('/onboarding/email/verify', $message->getTextBody());
        $this->assertSame(1, preg_match('/#token=([a-f0-9]{64})/', $message->getTextBody(), $matches));
        $challenge = $this->database->table('recovery_email_changes')->first();
        $event = $this->database->table('outbox_events')->first();
        $this->assertSame(hash('sha256', $matches[1]), $challenge->verification_token_hash);
        $this->assertSame(900, (int) $this->database->selectOne('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), expires_at) AS remaining FROM recovery_email_changes')->remaining);
        $this->assertSame('completed', $event->state);
        $this->assertSame(1, (int) $event->attempt_count);
        $this->assertStringNotContainsString($matches[1], json_encode([$challenge, $event]));
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
        app(StaffEmailVerification::class)->consume($this->staffSession, $matches[1]);
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $this->assertNotNull($user->recovery_email_verified_at);
        $this->assertSame('pending_first_login', $user->status);
        foreach (['user_sessions', 'user_totp_credentials', 'recovery_codes'] as $table) {
            $this->assertSame(0, $this->database->table($table)->where('user_id', $user->id)->count());
        }
    }

    public static function roles(): array
    {
        return [['employee'], ['department_head'], ['hr']];
    }

    #[DataProvider('ineligible')]
    public function test_ineligible_or_cross_routed_challenge_cannot_send(string $change): void
    {
        $this->queue();
        match ($change) {
            'email' => $this->database->table('users')->where('id', $this->staff['id'])->update(['recovery_email' => 'other@example.test']),
            'status' => $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']),
            'department' => $this->database->table('users')->where('id', $this->staff['id'])->update(['current_department_id' => null]),
            'cancelled' => $this->database->table('recovery_email_changes')->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]),
            'owner-event' => $this->database->table('outbox_events')->update(['event_type' => 'identity.recovery_email_verification']),
        };
        $this->assertSame(['completed' => 0, 'cancelled' => $change === 'owner-event' ? 0 : 1, 'unknown' => 0], $this->deliver());
        $this->assertCount(0, $this->transport->messages);
        $this->assertNull($this->database->table('recovery_email_changes')->value('verification_token_hash'));
        if ($change === 'owner-event') {
            $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], app(FirstOwnerEmailDelivery::class)->deliverDue());
            $this->assertCount(0, $this->transport->messages);
        }
    }

    public static function ineligible(): array
    {
        return array_map(fn ($case) => [$case], ['email', 'status', 'department', 'cancelled', 'owner-event']);
    }

    public function test_cancellation_after_claim_prevents_transport(): void
    {
        $this->queue();
        $changed = false;
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$changed): void {
            if (! $changed && $event->connectionName === 'mariadb' && $event->connection->transactionLevel() === 0
                && $this->database->table('outbox_events')->value('state') === 'processing') {
                $changed = true;
                $this->database->table('recovery_email_changes')->update(['cancelled_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            }
        });
        $this->assertSame(['completed' => 0, 'cancelled' => 1, 'unknown' => 0], $this->deliver());
        $this->assertTrue($changed);
        $this->assertCount(0, $this->transport->messages);
    }

    public function test_uncertain_smtp_outcome_is_redacted_and_never_retried(): void
    {
        $this->queue();
        $this->transport->duringSend = function (RawMessage $message): void {
            throw new RuntimeException('Secret staff@example.test '.$message->toString());
        };
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->deliver());
        $event = $this->database->table('outbox_events')->first();
        $this->assertSame('smtp_outcome_unknown', $event->last_safe_error_code);
        $this->assertStringNotContainsString('staff@example.test', json_encode($event));
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 0], $this->deliver());
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_expired_claim_is_unknown_without_another_send(): void
    {
        $this->queue();
        $this->database->table('recovery_email_changes')->update([
            'verification_token_hash' => hash('sha256', bin2hex(random_bytes(32))),
            'expires_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE'),
        ]);
        $this->database->table('outbox_events')->update([
            'state' => 'processing', 'attempt_count' => 1, 'locked_until' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $this->assertSame(['completed' => 0, 'cancelled' => 0, 'unknown' => 1], $this->deliver());
        $this->assertSame('lease_expired_after_mint', $this->database->table('outbox_events')->value('last_safe_error_code'));
        $this->assertCount(0, $this->transport->messages);
    }

    public function test_worker_command_and_disallowed_transport_preserve_queued_work(): void
    {
        $this->queue();
        config()->set('mail.default', 'log');
        $this->artisan('identity:deliver-staff-email-verifications')->expectsOutputToContain('email_delivery_unavailable')->assertExitCode(1);
        $this->artisan('identity:deliver-staff-email-verifications', ['--limit' => 0])->expectsOutputToContain('email_delivery_invalid_limit')->assertExitCode(1);
        $this->assertSame('queued', $this->database->table('outbox_events')->value('state'));
        $this->assertNull($this->database->table('recovery_email_changes')->value('verification_token_hash'));
        config()->set('mail.default', 'smtp');
        $this->artisan('identity:deliver-staff-email-verifications', ['--limit' => 1])->expectsOutputToContain('"completed":1')->assertExitCode(0);
        $this->assertCount(1, $this->transport->messages);
    }
}

class StaffVerificationTransport extends EsmtpTransport
{
    public array $messages = [];

    public ?Closure $duringSend = null;

    public function __construct()
    {
        parent::__construct('127.0.0.1', 2525);
        $this->getStream()->setTimeout(30);
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (DB::connection('mariadb')->transactionLevel() !== 0) {
            throw new RuntimeException('SMTP inside transaction is forbidden.');
        }
        $this->messages[] = $message;
        if ($this->duringSend !== null) {
            ($this->duringSend)($message);
        }

        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }
}
