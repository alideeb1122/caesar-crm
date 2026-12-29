<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Reservations\TicketCorrection;
use App\Reservations\TicketCreation;
use App\Reservations\TicketFinancePreparation;
use App\Reservations\TicketPendingUploads;
use App\Reservations\TicketRequests;
use App\Reservations\TicketTestRelease;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB D-262: on Staging with the reservations flag, saved air ticket files (creation or correction) reach finance
 * asynchronously labelled unscanned with no head release, only after the actual bytes are proven; off Staging, without the
 * flag, or with missing or changed bytes they never do. Nothing is marked scanned and nothing accepted is resent.
 */
class TicketAutomaticTestFilesTest extends StaffSetupTestCase
{
    private const TABLES = ['ticket_attachment_test_releases', 'user_notifications', 'notification_events', 'finance_manual_retries', 'finance_delivery_attempts',
        'finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_revisions', 'reservation_attachments',
        'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private int $supplier;

    private string $files;

    private ?EsmtpTransport $transport = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ticket-auto-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
    }

    protected function tearDown(): void
    {
        $this->transport?->stop();
        $this->app->instance('env', 'testing');
        if (isset($this->database)) {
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

    /** Active RESERVATIONS staff with request and approved_change finance recipients, one supplier and the fake SMTP stream. */
    private function staffOf(string $role): FinanceSmtpStream
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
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
        $smtp = new FinanceSmtpStream;
        $smtp->setTimeout(30);
        Mail::purge('smtp');
        $this->transport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->transport);

        return $smtp;
    }

    private function exception(bool $flag = true, string $environment = 'staging'): void
    {
        $this->app->instance('env', $environment);
        config()->set('reservations.unscanned_test_release', $flag);
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => 'Ali Hassan', 'passenger_name' => 'Ali Hassan', 'pnr' => 'AB12CD', 'supplier_id' => (string) $this->supplier, 'currency' => 'USD',
            'flight_datetime' => '2026-11-01T14:30', 'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0',
            'total_sale_amount' => '100', 'total_cost_amount' => '90',
        ], $overrides);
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

    /** @return list<object> */
    private function filesOf(string $publicId): array
    {
        return $this->database->table('reservation_attachments as a')->join('air_tickets as t', 't.id', '=', 'a.air_ticket_id')->where('t.public_id', $publicId)
            ->orderBy('a.id')->get(['a.*'])->all();
    }

    private function path(object $file): string
    {
        return Storage::disk(TicketPendingUploads::DISK)->path($file->storage_key);
    }

    private function label(object $notice): string
    {
        $locale = json_decode($notice->payload_snapshot, true)['locale'] ?? 'ar';
        $names = $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notice->id)->orderBy('id')->pluck('filename_snapshot')->all();

        return trans('finance_mail.unscanned', ['files' => implode(', ', $names)], $locale);
    }

    /** No release row, no release audit, no head actor and no scan state written by the automatic path. */
    private function assertNoReleaseOrScan(): void
    {
        $this->assertSame(0, $this->database->table('ticket_attachment_test_releases')->count());
        $this->assertSame(0, $this->database->table('audit_events')->where('event_type', TicketTestRelease::EVENT)->count());
        $this->assertSame(0, $this->database->table('reservation_attachments')->where(fn ($where) => $where->whereNotNull('scanned_at')->orWhereNotNull('available_at')
            ->orWhere('scan_status', 'available'))->count());
    }

    public function test_employee_saved_files_reach_finance_once_labelled_unscanned_without_any_head_release(): void
    {
        $smtp = $this->staffOf('employee');
        $this->exception();
        $key = 'ticket-create-'.bin2hex(random_bytes(6));
        $files = ['png' => 'ticket.png', 'pdf' => 'ticket.pdf'];
        $publicId = app(TicketCreation::class)->create($this->staffSession, $key, $this->input(), $this->uploads($files))['public_id'];
        // A replayed save is the same ticket and the same single notice.
        $replay = app(TicketCreation::class)->create($this->staffSession, $key, $this->input(), $this->uploads($files));
        $this->assertSame(['public_id' => $publicId, 'replayed' => true], $replay);
        $this->assertSame(1, $this->database->table('finance_notifications')->count());
        $this->assertCount(2, $this->filesOf($publicId));

        // The employee's own detail: both files labelled unscanned test files with links, and nothing private.
        $detail = app(TicketRequests::class)->detail($this->staffSession, $publicId);
        $this->assertTrue($detail->unscanned_test_mode);
        foreach ($detail->attachments as $file) {
            $this->assertSame(['pending_scan', true, true], [$file->scan_status, $file->unscanned_test, $file->downloadable]);
            $this->assertFalse(isset($file->sha256) || isset($file->storage_key) || isset($file->released_sha256) || isset($file->air_ticket_id));
        }

        // Saving does not send: the HTTP-side save only stores a queued notice with no due time and no attempt.
        $notice = $this->database->table('finance_notifications')->sole();
        $this->assertSame(['queued', null], [$notice->status, $notice->next_attempt_at]);
        $this->assertSame(0, $this->database->table('finance_delivery_attempts')->count());
        $this->assertSame([], $smtp->accepted);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], app(TicketFinancePreparation::class)->prepare());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue());
        $this->assertCount(1, $smtp->accepted);
        $message = quoted_printable_decode($smtp->accepted[0][1]);
        $this->assertStringContainsString($this->label($notice), $message);
        foreach ($this->filesOf($publicId) as $file) {
            $this->assertStringNotContainsString($file->storage_key, $message);
        }

        // Nothing accepted is resent, and nothing was released or scanned on anyone's behalf.
        $this->assertSame(['prepared' => 0, 'waiting' => 0], app(TicketFinancePreparation::class)->prepare());
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue());
        $this->assertCount(1, $smtp->accepted);
        $this->assertSame('delivered', $this->database->table('finance_notifications')->where('id', $notice->id)->value('status'));
        $this->assertNoReleaseOrScan();
    }

    public function test_off_staging_missing_or_changed_bytes_never_send_and_the_screen_claims_nothing(): void
    {
        $smtp = $this->staffOf('employee');
        $this->exception();
        $publicId = app(TicketCreation::class)->create($this->staffSession, 'ticket-create-'.bin2hex(random_bytes(6)), $this->input(), $this->uploads(['pdf' => 'ticket.pdf']))['public_id'];
        $file = $this->filesOf($publicId)[0];
        $preparation = app(TicketFinancePreparation::class);

        foreach ([[true, 'production'], [true, 'local'], [true, 'testing'], [false, 'staging']] as [$flag, $environment]) {
            $this->exception($flag, $environment);
            $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare(), $environment);
            $detail = app(TicketRequests::class)->detail($this->staffSession, $publicId);
            $this->assertSame([false, false, false], [$detail->unscanned_test_mode, $detail->attachments[0]->unscanned_test, $detail->attachments[0]->downloadable], $environment);
        }

        // A missing or changed private file holds the notice even with the exception active; the restored bytes release it.
        $this->exception();
        $bytes = file_get_contents($this->path($file));
        unlink($this->path($file));
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        file_put_contents($this->path($file), substr($bytes, 0, -1).chr(ord(substr($bytes, -1)) ^ 1));
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        file_put_contents($this->path($file), $bytes);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        // Bytes changed after preparation fail at the worker's own spool check: no early success, no SMTP.
        unlink($this->path($file));
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], app(FinanceDelivery::class)->deliverDue());
        $this->assertSame([], $smtp->accepted);
        $this->assertNotSame('delivered', $this->database->table('finance_notifications')->value('status'));
        $this->assertNoReleaseOrScan();
    }

    public function test_corrected_files_are_eligible_and_a_replayed_correction_adds_no_notice_or_resend(): void
    {
        $smtp = $this->staffOf('department_head');
        $this->exception();
        $publicId = app(TicketCreation::class)->create($this->staffSession, 'ticket-create-'.bin2hex(random_bytes(6)), $this->input(), $this->uploads(['png' => 'ticket.png']))['public_id'];
        $preparation = app(TicketFinancePreparation::class);
        $worker = app(FinanceDelivery::class);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(1, $worker->deliverDue()['delivered']);
        $creation = $this->database->table('finance_notifications')->sole();
        $frozen = [$creation->payload_snapshot, $this->database->table('finance_recipients')->where('finance_notification_id', $creation->id)->orderBy('id')->pluck('email_snapshot', 'id')->all(),
            $this->database->table('finance_notification_attachments')->where('finance_notification_id', $creation->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()];

        $this->database->statement('SET timestamp = UNIX_TIMESTAMP() + 5');
        $input = $this->input(['pnr' => 'ZZ99YY']);
        $result = app(TicketCorrection::class)->correct($this->staffSession, $publicId, 1, 'ticket-correct-0003', $input, 'إضافة ملف', ['attachments' => $this->uploads(['pdf' => 'added.pdf'])]);
        $this->assertSame([2, false], [$result['version'], $result['replayed']]);
        $replay = app(TicketCorrection::class)->correct($this->staffSession, $publicId, 1, 'ticket-correct-0003', $input, 'إضافة ملف', ['attachments' => $this->uploads(['pdf' => 'added.pdf'])]);
        $this->assertSame([2, true], [$replay['version'], $replay['replayed']]);
        $this->assertCount(2, $this->filesOf($publicId));
        $correction = $this->database->table('finance_notifications')->where('event_type', 'approved_change')->sole();
        $this->assertSame(['queued', null], [$correction->status, $correction->next_attempt_at]);

        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(2, $smtp->accepted);
        $message = quoted_printable_decode($smtp->accepted[1][1]);
        $this->assertStringContainsString('ZZ99YY', $message);
        $this->assertStringContainsString($this->label($correction), $message);
        // The creation notice stays frozen and is never resent.
        $this->assertSame($frozen, [$this->database->table('finance_notifications')->where('id', $creation->id)->value('payload_snapshot'),
            $this->database->table('finance_recipients')->where('finance_notification_id', $creation->id)->orderBy('id')->pluck('email_snapshot', 'id')->all(),
            $this->database->table('finance_notification_attachments')->where('finance_notification_id', $creation->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()]);
        $this->assertSame(['prepared' => 0, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(2, $smtp->accepted);
        $this->assertSame(2, $this->database->table('finance_notifications')->count());
        $this->assertNoReleaseOrScan();
    }
}
