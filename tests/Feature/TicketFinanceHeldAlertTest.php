<?php

namespace Tests\Feature;

use App\Finance\FinanceAlerts;
use App\Finance\FinanceDelivery;
use App\Finance\FinanceDeliveryReads;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Reservations\TicketCorrection;
use App\Reservations\TicketCreation;
use App\Reservations\TicketFinancePreparation;
use App\Reservations\TicketPendingUploads;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB D-263 for air ticket notices waiting for their files: a frozen file that can never be sent (removed while
 * pending, quarantined, or with a changed stored hash) opens the one shared finance attention alert, once, without releasing,
 * sending, cancelling or replacing anything; missing copies get a distinct verification warning, not a permanent-damage claim.
 * A normal scan wait, an active usable Staging test file and a genuinely available file removed later with proof open nothing. Files and notices come from the real ticket commands;
 * scan results are written as fixtures because no scanner exists, and only the SMTP server is replaced.
 */
class TicketFinanceHeldAlertTest extends StaffSetupTestCase
{
    private const TABLES = ['ticket_attachment_test_releases', 'user_notifications', 'notification_events', 'finance_manual_retries', 'finance_delivery_attempts',
        'finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_revisions', 'reservation_attachments',
        'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private const TRIGGER = 'crm_ticket_held_alert_inbox_failure';

    private int $supplier;

    private string $files;

    private int $keys = 0;

    private ?EsmtpTransport $transport = null;

    private FinanceSmtpStream $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ticket-held-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);

        $this->activeStaff('department_head');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        foreach (['request', 'approved_change'] as $event) {
            $this->database->table('finance_routes')->insert([
                'department_id' => $this->staff['department'], 'event_type' => $event, 'email_address' => 'finance@example.test',
                'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
            ]);
        }
        $this->supplier = $this->database->table('reservation_suppliers')->insertGetId([
            'name_ar' => 'مورد الطيران', 'name_en' => null, 'normalized_name' => 'مورد الطيران', 'status' => 'active',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        require_once __DIR__.'/FinanceDeliveryTest.php';
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        $this->smtp = new FinanceSmtpStream;
        $this->smtp->setTimeout(30);
        Mail::purge('smtp');
        $this->transport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $this->smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);
    }

    protected function tearDown(): void
    {
        $this->transport?->stop();
        $this->app->instance('env', 'testing');
        if (isset($this->database)) {
            $this->database->unprepared('DROP TRIGGER IF EXISTS '.self::TRIGGER);
            $this->database->statement('SET timestamp = DEFAULT');
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                if ($table === 'finance_notifications') {
                    foreach ($this->database->table($table)->orderByDesc('id')->pluck('id') as $id) {
                        $this->database->table($table)->where('id', $id)->delete();
                    }
                } else {
                    $this->database->table($table)->delete();
                }
            }
            $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    private function exception(bool $flag, string $environment): void
    {
        $this->app->instance('env', $environment);
        config()->set('reservations.unscanned_test_release', $flag);
    }

    private function key(string $prefix): string
    {
        return $prefix.'-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT);
    }

    /** @param  array<string, string>  $files  type => name */
    private function uploads(array $files): array
    {
        $uploads = [];
        foreach ($files as $type => $name) {
            $path = $this->files.'/in/'.bin2hex(random_bytes(8));
            file_put_contents($path, TicketPendingUploadsTest::bytes($type));
            $uploads[] = new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
        }

        return $uploads;
    }

    /** A real ticket saved by the head; its creation notice is queued with no due time. */
    private function ticket(array $files, string $pnr = 'AB12CD'): string
    {
        return app(TicketCreation::class)->create($this->staffSession, $this->key('ticket-create'), [
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => 'Ali Hassan', 'passenger_name' => 'Ali Hassan', 'pnr' => $pnr, 'supplier_id' => (string) $this->supplier, 'currency' => 'USD',
            'flight_datetime' => '2026-11-01T14:30', 'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0',
            'total_sale_amount' => '100', 'total_cost_amount' => '90',
        ], $this->uploads($files))['public_id'];
    }

    /** The real correction, one second later by the database clock, removing $remove and adding $add. */
    private function correct(string $publicId, array $remove, array $add): void
    {
        $this->database->statement('SET timestamp = UNIX_TIMESTAMP(NOW(6)) + 5');
        app(TicketCorrection::class)->correct($this->staffSession, $publicId, 1, $this->key('ticket-correct'), [
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => 'Ali Hassan', 'passenger_name' => 'Ali Hassan', 'pnr' => 'ZZ99YY', 'supplier_id' => (string) $this->supplier, 'currency' => 'USD',
            'flight_datetime' => '2026-11-01T14:30', 'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0',
            'total_sale_amount' => '100', 'total_cost_amount' => '90',
        ], 'تعديل الملفات', ['remove' => $remove, 'attachments' => $this->uploads($add)]);
    }

    /** @return list<object> */
    private function filesOf(string $publicId): array
    {
        return $this->database->table('reservation_attachments as a')->join('air_tickets as t', 't.id', '=', 'a.air_ticket_id')->where('t.public_id', $publicId)
            ->orderBy('a.id')->get(['a.*'])->all();
    }

    private function notice(string $publicId, string $event): object
    {
        return $this->database->table('finance_notifications as n')->join('air_tickets as t', 't.id', '=', 'n.air_ticket_id')
            ->where('t.public_id', $publicId)->where('n.event_type', $event)->sole(['n.*']);
    }

    /** Scanner result fixture: no scanner exists, so a genuine availability is written the way a scan would record it. */
    private function scanAvailable(object $file): void
    {
        $this->database->table('reservation_attachments')->where('id', $file->id)
            ->update(['scan_status' => 'available', 'scanned_at' => DB::raw('NOW(6)'), 'available_at' => DB::raw('NOW(6)')]);
    }

    /** The delivery state an alert must never write: status, due time, recipients and attempts. */
    private function delivery(int $notification): array
    {
        $recipients = $this->database->table('finance_recipients')->where('finance_notification_id', $notification)->orderBy('id');

        return [
            $this->database->table('finance_notifications')->where('id', $notification)->first(['status', 'next_attempt_at', 'delivered_at', 'payload_snapshot']),
            (clone $recipients)->get()->all(),
            $this->database->table('finance_delivery_attempts')->whereIn('finance_recipient_id', (clone $recipients)->select('id'))->count(),
            $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notification)->orderBy('id')->get()->all(),
        ];
    }

    private function event(int $notification): ?object
    {
        return $this->database->table('notification_events')->where('finance_notification_id', $notification)->first();
    }

    private function attention(int $notification): array
    {
        return app(FinanceDeliveryReads::class)->headDetail($this->staffSession, $notification)['attention'];
    }

    public function test_a_file_removed_while_pending_holds_its_notice_with_one_alert_while_a_scan_wait_opens_nothing(): void
    {
        $this->exception(false, 'production');
        $publicId = $this->ticket(['png' => 'ticket.png', 'pdf' => 'receipt.pdf']);
        $creation = $this->notice($publicId, 'request');
        $preparation = app(TicketFinancePreparation::class);
        // A normal pending scan only waits: no alert, and the screen says scan wait.
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        $this->assertSame(['files' => 'waiting', 'alert' => null], $this->attention($creation->id));
        $this->assertSame(0, $this->database->table('notification_events')->count());

        // The receipt is removed before any scan: the creation notice can never send it; the correction notice only waits.
        [, $receipt] = $this->filesOf($publicId);
        $this->correct($publicId, [(int) $receipt->id], []);
        $correction = $this->notice($publicId, 'approved_change');
        $before = $this->delivery($creation->id);
        $this->assertSame(['prepared' => 0, 'waiting' => 2], $preparation->prepare());
        $event = $this->event($creation->id);
        $this->assertSame(['finance_delivery_failed:'.$creation->id, 'finance_delivery_failed', 'reservations', (int) $creation->department_id, 'open', null],
            [$event->event_key, $event->kind, $event->source_module, (int) $event->department_id, $event->state, $event->resolved_by_attempt_id]);
        $this->assertNull($this->event($correction->id));
        $row = $this->database->table('user_notifications')->sole();
        $this->assertSame([$this->staff['id'], 'finance_alerts.attachment_held', '/staff/finance/delivery/'.$creation->id, 'critical'],
            [(int) $row->recipient_user_id, $row->title_key, $row->target_path, $row->priority]);
        $this->assertSame(__('finance_alerts.attachment_held_summary', ['request' => $publicId], 'ar'), $row->safe_summary);
        foreach ([$receipt->storage_key, 'receipt', '@', $this->files] as $private) {
            $this->assertStringNotContainsString($private, $row->safe_summary);
        }
        $this->assertEquals($before, $this->delivery($creation->id), 'the held notice keeps waiting exactly as it was');
        $this->assertSame(['files' => 'held', 'alert' => 'open'], $this->attention($creation->id));
        $this->assertSame(['files' => 'waiting', 'alert' => null], $this->attention($correction->id));

        // Later runs and direct calls add nothing.
        $this->assertSame(['prepared' => 0, 'waiting' => 2], $preparation->prepare());
        $this->assertSame('exists', app(FinanceAlerts::class)->record($creation->id));
        $this->assertSame([1, 1], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);

        // With the Staging exception the active pending file is a test file again: the correction is sent, the held notice never.
        $this->exception(true, 'staging');
        $this->assertSame(['prepared' => 1, 'waiting' => 1], $preparation->prepare());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue());
        $this->assertCount(1, $this->smtp->accepted);
        $this->assertSame('delivered', $this->database->table('finance_notifications')->where('id', $correction->id)->value('status'));
        $this->assertEquals($before, $this->delivery($creation->id));
        $this->assertSame([1, 1], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);
    }

    public function test_quarantine_and_a_changed_hash_hold_but_a_proven_historical_removal_still_sends(): void
    {
        $this->exception(false, 'production');
        $preparation = app(TicketFinancePreparation::class);
        // A genuinely available file removed afterwards by a correction keeps serving the notice written before (D-194).
        $historical = $this->ticket(['png' => 'ticket.png']);
        $this->scanAvailable($this->filesOf($historical)[0]);
        $this->correct($historical, [(int) $this->filesOf($historical)[0]->id], ['pdf' => 'added.pdf']);
        $quarantined = $this->ticket(['png' => 'ticket.png'], 'QQ11RR');
        $this->database->table('reservation_attachments')->where('id', $this->filesOf($quarantined)[0]->id)->update(['scan_status' => 'quarantined']);
        $changed = $this->ticket(['pdf' => 'ticket.pdf'], 'HH22SS');
        $this->scanAvailable($this->filesOf($changed)[0]);
        $this->database->table('reservation_attachments')->where('id', $this->filesOf($changed)[0]->id)->update(['sha256' => str_repeat('0', 64)]);

        $this->assertSame(['prepared' => 1, 'waiting' => 3], $preparation->prepare());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue());
        $this->assertSame('delivered', $this->notice($historical, 'request')->status);
        $this->assertNull($this->event($this->notice($historical, 'request')->id));
        $this->assertNull($this->event($this->notice($historical, 'approved_change')->id), 'its pending added file only waits');
        foreach ([$quarantined, $changed] as $publicId) {
            $notice = $this->notice($publicId, 'request');
            $this->assertSame(['queued', null], [$notice->status, $notice->next_attempt_at]);
            $this->assertSame('attachment_held', explode('.', $this->database->table('user_notifications as u')->join('notification_events as e', 'e.id', '=', 'u.notification_event_id')
                ->where('e.finance_notification_id', $notice->id)->sole(['u.title_key'])->title_key)[1]);
            $this->assertSame(['files' => 'held', 'alert' => 'open'], $this->attention($notice->id));
        }
        $this->assertCount(1, $this->smtp->accepted);
        $this->assertSame(2, $this->database->table('notification_events')->count());
    }

    public function test_missing_private_copy_warns_once_without_claiming_permanent_damage_and_resolves_after_delivery(): void
    {
        $this->exception(true, 'staging');
        $preparation = app(TicketFinancePreparation::class);
        $missing = $this->ticket(['pdf' => 'ticket.pdf']);
        $file = $this->filesOf($missing)[0];
        $path = Storage::disk(TicketPendingUploads::DISK)->path($file->storage_key);
        $bytes = file_get_contents($path);
        unlink($path);
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        $notice = $this->notice($missing, 'request');
        $this->assertSame(['files' => 'usable', 'alert' => 'open'], $this->attention($notice->id), 'a storage outage does not relabel valid metadata as permanently held');
        $this->assertSame('finance_alerts.attachment_unavailable', $this->database->table('user_notifications')->sole()->title_key);
        $before = $this->delivery($notice->id);
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        $this->assertEquals($before, $this->delivery($notice->id));
        $this->assertSame(1, $this->database->table('notification_events')->count());
        file_put_contents($path, $bytes);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue());
        $this->assertSame('resolved', $this->event($notice->id)->state);
        $this->assertCount(1, $this->smtp->accepted);
    }

    public function test_an_alert_fault_never_blocks_a_ready_notice_or_leaves_a_partial_inbox(): void
    {
        $this->exception(true, 'staging');
        $preparation = app(TicketFinancePreparation::class);
        // A held notice and a ready one in the same batch: the alert fails, the release still commits and nothing half-written stays.
        $held = $this->ticket(['png' => 'ticket.png', 'pdf' => 'receipt.pdf'], 'FF33GG');
        $this->correct($held, [(int) $this->filesOf($held)[1]->id], []);
        $creation = $this->notice($held, 'request');
        $correction = $this->notice($held, 'approved_change');
        $this->database->unprepared('CREATE TRIGGER '.self::TRIGGER.' BEFORE INSERT ON user_notifications FOR EACH ROW BEGIN IF NEW.recipient_user_id = '
            .$this->staff['id']." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test inbox failure'; END IF; END");
        try {
            $preparation->prepare();
            $this->fail('An alert persistence failure is reported, not hidden.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('test inbox failure', $error->getMessage());
        }
        $this->assertNotNull($this->database->table('finance_notifications')->where('id', $correction->id)->value('next_attempt_at'));
        $this->assertSame(['queued', null], [$this->notice($held, 'request')->status, $this->notice($held, 'request')->next_attempt_at]);
        $this->assertSame([0, 0], [$this->database->table('notification_events')->count(), $this->database->table('user_notifications')->count()]);

        $this->database->unprepared('DROP TRIGGER '.self::TRIGGER);
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        $this->assertSame('open', $this->event($creation->id)->state);
        $this->assertSame(1, $this->database->table('user_notifications')->count());
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->whereIn('finance_recipient_id',
            $this->database->table('finance_recipients')->where('finance_notification_id', $creation->id)->select('id'))->count());
    }
}
