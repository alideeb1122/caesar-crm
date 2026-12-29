<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Finance\FinanceDeliveryReads;
use App\Finance\FinanceManualRetry;
use App\Finance\FinanceMessage;
use App\Reservations\GroundCreation;
use App\Reservations\GroundFinancePreparation;
use App\Reservations\TicketPendingUploads;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Support\GroundTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB ground transport creation notices (S-07-F1) through the shared finance sender, preparation, retry, alerts and
 * reads. Only the external SMTP server is scripted (the existing FinanceSmtpStream); no business service or database is mocked.
 */
class GroundFinanceTest extends GroundTestCase
{
    private ?EsmtpTransport $groundTransport = null;

    protected function tearDown(): void
    {
        $this->groundTransport?->stop();
        parent::tearDown();
    }

    private function smtp(): FinanceSmtpStream
    {
        require_once __DIR__.'/FinanceDeliveryTest.php';
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        config()->set('finance.delivery_delays', [0, 1, 1]);
        $smtp = new FinanceSmtpStream;
        $smtp->setTimeout(30);
        Mail::purge('smtp');
        $this->groundTransport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->groundTransport);

        return $smtp;
    }

    private function create(array $overrides = [], array $files = [], string $key = '1'): object
    {
        $result = app(GroundCreation::class)->create($this->staffSession, $this->key($key), $this->input($overrides), $files);

        return $this->database->table('finance_notifications')->where('ground_transport_order_id', $this->order($result['public_id'])->id)->sole();
    }

    /** Test fixture only: a future scanner's coherent state; the application has no command that marks a file clean. */
    private function available(): void
    {
        $this->database->table('reservation_attachments')->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function fresh(object $notice): object
    {
        return $this->database->table('finance_notifications')->where('id', $notice->id)->sole();
    }

    public function test_frozen_file_metadata_must_match_snapshot_rows_not_just_their_count(): void
    {
        $this->creator();
        $notice = $this->create([], [$this->upload()]);
        $this->available();
        $payload = json_decode($notice->payload_snapshot, true, 512, JSON_THROW_ON_ERROR);
        foreach (['id' => $payload['files'][0]['id'] + 1000, 'name' => 'different-file.pdf', 'sha256' => str_repeat('f', 64)] as $field => $changed) {
            $invalid = $payload;
            $invalid['files'][0][$field] = $changed;
            $this->database->table('finance_notifications')->where('id', $notice->id)->update(['payload_snapshot' => json_encode($invalid, JSON_THROW_ON_ERROR)]);
            $this->assertFalse(app(FinanceMessage::class)->groundFilesReady($notice), $field);
        }
        $this->database->table('finance_notifications')->where('id', $notice->id)->update(['payload_snapshot' => $notice->payload_snapshot]);
        $this->assertTrue(app(FinanceMessage::class)->groundFilesReady($notice));
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());
    }

    public function test_zero_file_notice_freezes_the_full_order_and_is_sent_at_once_without_attachments(): void
    {
        config()->set('finance.mail_locale', 'ar');
        $this->creator();
        $smtp = $this->smtp();
        $notice = $this->create(['notes' => 'Gate 2']);
        $order = $this->database->table('ground_transport_orders')->sole();
        $this->assertSame([$notice->created_at, null], [$notice->next_attempt_at, $notice->preparation_checked_at]);
        $payload = json_decode($notice->payload_snapshot, true);
        $this->assertSame([
            'passenger_name' => 'Ali Hassan', 'customer_type' => 'cash_customer', 'customer_name' => 'Ali Hassan', 'agent_rep_name' => null,
            'supplier_name_snapshot' => 'مورد النقل', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'cash_channel' => null, 'origin_location' => 'Erbil Airport',
            'destination_location' => 'Duhok', 'trip_at_utc' => '2026-11-01 11:30:00.000000', 'trip_at_local' => '2026-11-01 14:30', 'reminder_offset_hours' => 24,
            'currency_code' => 'USD', 'sale_amount' => '150.000', 'cost_amount' => '120.500', 'profit_amount' => '29.500', 'notes' => 'Gate 2',
            'supplier_name_ar_snapshot' => 'مورد النقل', 'supplier_name_en_snapshot' => 'Transport supplier',
        ], $payload['record']);
        $this->assertSame(['ground_transport', $order->public_id, 'request', 1, $this->staff['department'], $this->staff['id'], [], 'ar'],
            [$payload['module'], $payload['public_id'], $payload['event_type'], $payload['record_version'], $payload['department_id'], $payload['creator_user_id'], $payload['files'], $payload['locale']]);
        $names = $this->database->table('users')->where('id', $this->staff['id'])->first(['display_name_ar', 'display_name_en']);
        $this->assertSame(['ar' => $names->display_name_ar, 'en' => $names->display_name_en], $payload['display']['creator']);

        // Later edits of the order, supplier and creator never rewrite the frozen email.
        $this->database->table('ground_transport_orders')->update(['passenger_name' => 'Changed Passenger', 'destination_location' => 'Zakho']);
        $this->database->table('reservation_suppliers')->update(['name_en' => 'Renamed supplier']);
        $worker = app(FinanceDelivery::class);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(1, $smtp->accepted);
        [$address, $wire] = $smtp->accepted[0];
        $this->assertSame('finance@example.test', $address);
        $this->assertStringContainsString($order->public_id, $wire);
        $this->assertStringNotContainsString('Changed Passenger', $wire);
        $this->assertStringNotContainsString('Zakho', $wire);
        $this->assertStringNotContainsStringIgnoringCase('Content-Disposition: attachment', $wire, 'A notice without files carries no attachment.');
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(1, $smtp->accepted);
        $this->assertSame(['delivered', 1], [$this->fresh($notice)->status, $this->database->table('finance_delivery_attempts')->count()]);
        $this->assertSame(0, $this->database->table('notification_events')->count());
    }

    public static function locales(): array
    {
        return ['Arabic' => ['ar', 'نقل بري جديد', 'من', 'بتوقيت دمشق'], 'English' => ['en', 'New ground transport', 'From', 'Damascus time']];
    }

    #[DataProvider('locales')]
    public function test_frozen_notice_renders_branded_bilingual_copy_with_escaped_values(string $locale, string $title, string $from, string $zone): void
    {
        config()->set('finance.mail_locale', $locale);
        $this->creator();
        $notice = $this->create(['notes' => '<b>bold</b> & co', 'customer_type' => 'agent_representative', 'agent_rep_name' => 'وكيل <x>', 'customer_name' => null]);
        $content = app(FinanceMessage::class)->render(json_decode($notice->payload_snapshot, true), 1);
        $publicId = $this->database->table('ground_transport_orders')->value('public_id');

        $this->assertSame([$locale, trans('finance_mail.modules.reservations.tag', [], $locale).' '.$title.' '.$publicId], [$content['locale'], $content['subject']]);
        $this->assertStringContainsString(trans('finance_mail.ground.intro', [], $locale), $content['html']);
        $this->assertStringContainsString(trans('finance_mail.ground.no_files', [], $locale), $content['html']);
        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt; &amp; co', $content['html']);
        $this->assertStringContainsString('وكيل &lt;x&gt;', $content['html']);
        $this->assertStringNotContainsString('<b>bold', $content['html']);
        $this->assertStringContainsString('cid:caesar-logo', $content['html']);
        foreach ([$from.': Erbil Airport', '2026-11-01 14:30 ('.$zone.')', '29.500 USD', trans('finance_mail.ground.reminder', ['hours' => '24'], $locale), trans('finance_mail.ticket.customer_types.agent_representative', [], $locale)] as $text) {
            $this->assertStringContainsString($text, $content['text']);
        }
        $this->assertStringStartsWith(trans('finance_mail.resend_prefix', [], $locale), app(FinanceMessage::class)->render(json_decode($notice->payload_snapshot, true), 2)['subject']);
    }

    public function test_files_wait_until_genuinely_available_then_send_the_verified_bytes_without_using_attempts(): void
    {
        $this->creator();
        $smtp = $this->smtp();
        $notice = $this->create([], [$this->upload('ticket-a.png')]);
        $file = $this->database->table('reservation_attachments')->sole();
        $this->assertSame([null, 'pending_scan', null, (int) $notice->ground_transport_order_id], [$notice->next_attempt_at, $file->scan_status, $file->air_ticket_id, (int) $file->ground_transport_order_id]);
        $this->assertSame([[(int) $file->id, $file->safe_name, $file->sha256]], $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notice->id)
            ->get(['reservation_attachment_id', 'filename_snapshot', 'sha256_snapshot'])->map(fn (object $row): array => [(int) $row->reservation_attachment_id, $row->filename_snapshot, $row->sha256_snapshot])->all());
        $this->assertSame([['id' => (int) $file->id, 'name' => 'ticket-a.png', 'sha256' => $file->sha256]], json_decode($notice->payload_snapshot, true)['files']);

        $worker = app(FinanceDelivery::class);
        $preparation = app(GroundFinancePreparation::class);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        $this->assertNotNull($this->fresh($notice)->preparation_checked_at);
        $this->assertSame(['queued', null, 0], [$this->fresh($notice)->status, $this->fresh($notice)->next_attempt_at, $this->database->table('finance_delivery_attempts')->count()]);

        // Available rows with different bytes still wait; the sender's own spool check decides.
        $this->available();
        $original = Storage::disk(TicketPendingUploads::DISK)->get($file->storage_key);
        Storage::disk(TicketPendingUploads::DISK)->put($file->storage_key, $original.'x');
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        Storage::disk(TicketPendingUploads::DISK)->put($file->storage_key, $original);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(['prepared' => 0, 'waiting' => 0], $preparation->prepare(), 'A prepared notice is never inspected again.');
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count(), 'Waiting consumed no attempt budget.');

        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertStringContainsString(base64_encode(TicketPendingUploadsTest::bytes('png')), preg_replace('/\s+/', '', $smtp->accepted[0][1]));
        $this->assertSame([1, 'available'], [$this->database->table('finance_delivery_attempts')->count(), $this->database->table('reservation_attachments')->value('scan_status')]);
    }

    public static function unavailableFiles(): array
    {
        return [
            'quarantined' => [['scan_status' => 'quarantined']],
            'removed after availability' => [['scan_status' => 'removed', 'removed_at' => 'UTC_TIMESTAMP(6) + INTERVAL 1 SECOND']],
            'available in the future' => [['available_at' => 'UTC_TIMESTAMP(6) + INTERVAL 1 DAY', 'scanned_at' => 'UTC_TIMESTAMP(6)']],
            'missing bytes' => [[]],
        ];
    }

    #[DataProvider('unavailableFiles')]
    public function test_removed_quarantined_future_or_missing_ground_files_fail_closed(array $change): void
    {
        $this->creator();
        $smtp = $this->smtp();
        $notice = $this->create([], [$this->upload()]);
        $file = $this->database->table('reservation_attachments')->sole();
        $this->available();
        // Providers run before Laravel boots: construct the fixed fixture expressions only inside the test.
        foreach (['removed_at', 'available_at', 'scanned_at'] as $column) {
            if (isset($change[$column])) {
                $change[$column] = DB::raw($change[$column]);
            }
        }
        if ($change === []) {
            Storage::disk(TicketPendingUploads::DISK)->delete($file->storage_key);
        } else {
            $this->database->table('reservation_attachments')->update($change + (isset($change['removed_at']) ? ['removed_by_user_id' => $this->staff['id']] : []));
        }
        $this->assertSame(['prepared' => 0, 'waiting' => 1], app(GroundFinancePreparation::class)->prepare());

        // A notice released earlier and then losing its file is refused by the sender itself, never sent without it.
        $this->database->table('finance_notifications')->where('id', $notice->id)->update(['next_attempt_at' => DB::raw('created_at')]);
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue());
        $this->assertSame(0, $smtp->dataCount);
        $this->assertContains($this->database->table('finance_delivery_attempts')->value('safe_error_code'), ['attachment_unavailable', 'attachment_missing']);
    }

    public function test_snapshot_rows_must_match_the_frozen_file_count_and_owner(): void
    {
        $this->creator();
        $smtp = $this->smtp();
        $empty = $this->create();
        $other = $this->create([], [$this->upload()], '2');
        $this->available();
        $file = $this->database->table('reservation_attachments')->sole();
        // An extra snapshot row of another order on a notice that froze none: the notice is never sent bare or with that file.
        $this->database->table('finance_notification_attachments')->insert(['finance_notification_id' => $empty->id, 'visa_attachment_id' => null,
            'reservation_attachment_id' => $file->id, 'filename_snapshot' => $file->safe_name, 'sha256_snapshot' => $file->sha256]);
        $this->database->table('finance_notifications')->where('id', $other->id)->update(['next_attempt_at' => DB::raw('created_at')]);
        $this->assertSame(['delivered' => 1, 'failed' => 1, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue());
        $this->assertSame('attachment_unavailable', $this->database->table('finance_delivery_attempts as a')->join('finance_recipients as r', 'r.id', '=', 'a.finance_recipient_id')
            ->where('r.finance_notification_id', $empty->id)->value('a.safe_error_code'));
        $this->assertCount(1, $smtp->accepted);
        $this->assertStringContainsString($this->database->table('ground_transport_orders')->where('id', $other->ground_transport_order_id)->value('public_id'), $smtp->accepted[0][1]);
    }

    public function test_waiting_notices_beyond_the_batch_cannot_starve_a_later_ready_notice(): void
    {
        $this->creator();
        $first = $this->create([], [$this->upload()]);
        $second = $this->create([], [$this->upload('later.png')], '2');
        $this->database->table('reservation_attachments')->where('original_name', 'later.png')
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $preparation = app(GroundFinancePreparation::class);

        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare(1));
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare(1));
        $this->assertSame([null, true], [$this->fresh($first)->next_attempt_at, $this->fresh($second)->next_attempt_at !== null]);
        $this->assertSame(0, Artisan::call('finance:prepare-ground-notices', ['--limit' => '1']));
        $this->assertSame(1, Artisan::call('finance:prepare-ground-notices', ['--limit' => '101']));
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());
    }

    public function test_partial_failure_alerts_the_creator_refuses_employee_retry_and_owner_retry_needs_a_reason(): void
    {
        $this->creator();
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance-b@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $smtp = $this->smtp();
        $smtp->replies['RCPT'] = fn (FinanceSmtpStream $smtp): string => $smtp->recipient === 'finance-b@example.test' ? "550 5.1.1 mailbox unavailable\r\n" : "250 OK\r\n";
        $notice = $this->create();
        $publicId = $this->database->table('ground_transport_orders')->value('public_id');
        $worker = app(FinanceDelivery::class);
        $start = (int) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS now')->now;
        foreach (range(1, 3) as $round) {
            $worker->deliverDue();
            $this->clock($start + 2 * $round);
        }
        $this->assertSame('failed_attention', $this->fresh($notice)->status);
        $recipientStates = $this->database->table('finance_recipients')->where('finance_notification_id', $notice->id)->pluck('delivery_status', 'email_snapshot')->all();
        $this->assertCount(2, $recipientStates);
        $this->assertSame('delivered', $recipientStates['finance@example.test']);
        $this->assertSame('failed_attention', $recipientStates['finance-b@example.test']);
        $event = $this->database->table('notification_events')->sole();
        $this->assertSame(['reservations', 'open', (int) $notice->id], [$event->source_module, $event->state, (int) $event->finance_notification_id]);
        $inbox = $this->database->table('user_notifications')->sole();
        $this->assertSame([$this->staff['id'], route('staff.reservation-ground.show', ['publicId' => $publicId], false)], [(int) $inbox->recipient_user_id, $inbox->target_path]);
        $this->assertStringContainsString($publicId, $inbox->safe_summary);

        // D-186: the employee never resends; the Owner may only as an audited exception.
        try {
            app(FinanceManualRetry::class)->head($this->staffSession, 'ground-retry-employee-1', (int) $notice->id);
            $this->fail('An employee must not resend a ground finance notice.');
        } catch (AuthorizationException) {
        }
        try {
            app(FinanceManualRetry::class)->owner($this->session, 'ground-retry-owner-0001', (int) $notice->id, '  ');
            $this->fail('An Owner resend needs a reason.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reason', $error->errors());
        }
        $this->assertSame(0, $this->database->table('finance_manual_retries')->count());
        $this->assertFalse(app(FinanceManualRetry::class)->owner($this->session, 'ground-retry-owner-0001', (int) $notice->id, ' Finance asked again ')['replayed']);
        $audit = $this->database->table('audit_events')->where('event_type', 'finance_notification.manual_retry_requested')->sole();
        $this->assertSame(['Finance asked again', (int) $notice->id, $this->staff['department']], [$audit->reason, (int) $audit->subject_id, (int) $audit->department_id]);

        unset($smtp->replies['RCPT']);
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame(['finance@example.test' => 1, 'finance-b@example.test' => 1], array_count_values(array_column($smtp->accepted, 0)), 'Only the failed recipient was sent again.');
        $this->assertSame(['delivered', 1, 'resolved'], [$this->fresh($notice)->status, $this->database->table('finance_notifications')->count(), $this->database->table('notification_events')->value('state')]);
        $this->assertSame(1, $this->database->table('user_notifications')->count(), 'The Owner receives no personal alert.');
    }

    public function test_head_retry_reuses_the_same_event_and_reads_show_the_ground_reference(): void
    {
        $this->creator('department_head');
        $smtp = $this->smtp();
        $smtp->replies['.'] = "550 rejected\r\n";
        $notice = $this->create();
        $publicId = $this->database->table('ground_transport_orders')->value('public_id');
        $worker = app(FinanceDelivery::class);
        $start = (int) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS now')->now;
        foreach (range(1, 3) as $round) {
            $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $worker->deliverDue());
            $this->clock($start + 2 * $round);
        }
        $inbox = $this->database->table('user_notifications')->sole();
        $this->assertSame(route('staff.finance-delivery.show', ['id' => $notice->id], false), $inbox->target_path, 'A head of the original department opens the finance detail.');

        $reads = app(FinanceDeliveryReads::class);
        $detail = $reads->headDetail($this->staffSession, (int) $notice->id);
        $this->assertSame([$publicId, (int) $notice->ground_transport_order_id, 'eligible'], [$detail['notification']->public_id, (int) $detail['notification']->ground_transport_order_id, $detail['retry']['phase']]);
        $filters = FinanceDeliveryReads::filters(['q' => strtolower($publicId)]);
        $this->assertSame([$publicId], collect($reads->forOwner($this->session, $filters)->items())->pluck('public_id')->all());
        $this->assertSame([(int) $notice->id], collect($reads->forHead($this->staffSession, FinanceDeliveryReads::filters([]))->items())->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $retry = app(FinanceManualRetry::class);
        $this->assertFalse($retry->head($this->staffSession, 'ground-finance-manual-1', (int) $notice->id)['replayed']);
        $this->assertTrue($retry->head($this->staffSession, 'ground-finance-manual-1', (int) $notice->id)['replayed']);
        $smtp->replies['.'] = "250 accepted\r\n";
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame([1, 4, 'resolved'], [$this->database->table('finance_notifications')->count(), $this->database->table('finance_delivery_attempts')->count(), $this->database->table('notification_events')->sole()->state]);
        $this->assertSame('manual', $this->database->table('finance_delivery_attempts')->orderByDesc('attempt_number')->value('trigger_kind'));
    }

    public function test_unknown_ground_delivery_is_never_automatically_sent_again(): void
    {
        $this->creator();
        $smtp = $this->smtp();
        $smtp->replies['.'] = null;
        $notice = $this->create();
        $worker = app(FinanceDelivery::class);
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 1], $worker->deliverDue());
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame([1, 'unknown'], [$smtp->dataCount, $this->fresh($notice)->status]);
    }
}
