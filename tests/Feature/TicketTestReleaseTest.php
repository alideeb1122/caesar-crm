<?php

namespace Tests\Feature;

use App\Finance\FinanceDelivery;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Reservations\TicketAttachmentDownloads;
use App\Reservations\TicketCorrection;
use App\Reservations\TicketCreation;
use App\Reservations\TicketFinancePreparation;
use App\Reservations\TicketPendingUploads;
use App\Reservations\TicketTestRelease;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real MariaDB S-07-S1-T/D-262: the retained head-only compatibility release endpoint, the scoped download of saved unscanned
 * air ticket test files without any release, and the frozen creation and correction finance notices sent through the shared
 * worker and the fake SMTP stream only.
 * Test-owned rows are removed and the disposable counter restored before the shared fixture cleanup.
 */
class TicketTestReleaseTest extends StaffSetupTestCase
{
    private const TABLES = ['ticket_attachment_test_releases', 'user_notifications', 'notification_events', 'finance_manual_retries', 'finance_delivery_attempts',
        'finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_revisions', 'reservation_attachments',
        'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private int $supplier;

    private string $files;

    private ?EsmtpTransport $ticketTransport = null;

    private ?FinanceSmtpStream $smtp = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ticket-release-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
    }

    protected function tearDown(): void
    {
        $this->ticketTransport?->stop();
        $this->app->instance('env', 'testing');
        if (isset($this->database)) {
            $this->database->statement('SET timestamp = DEFAULT');
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                if ($table === 'finance_notifications') {
                    // Corrections reference older notices: remove test-owned children first without disabling real FKs.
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

    /** Active RESERVATIONS staff with request and approved_change finance recipients and one active supplier. */
    private function staffOf(string $role): void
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

    private function upload(string $type = 'png', string $name = 'ticket.png'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes($type));

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    /** A ticket saved by the real creation service with pending files; returns its public ID. */
    private function created(array $input = [], array $files = ['png' => 'ticket.png']): string
    {
        $uploads = [];
        foreach ($files as $type => $name) {
            $uploads[] = $this->upload($type, $name);
        }

        return app(TicketCreation::class)->create($this->staffSession, 'ticket-create-'.bin2hex(random_bytes(6)), $this->input($input), $uploads)['public_id'];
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

    /** The same size with one byte flipped, so the hash certainly changes. */
    private function tampered(string $bytes): string
    {
        return substr($bytes, 0, -1).chr(ord(substr($bytes, -1)) ^ 1);
    }

    private function release(string $publicId, mixed $ids): array
    {
        return app(TicketTestRelease::class)->release($this->staffSession, $publicId, $ids);
    }

    /** Releases, audit rows and file scan state, so a refusal can prove it wrote nothing. */
    private function state(): array
    {
        return [
            'releases' => $this->database->table('ticket_attachment_test_releases')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'audit' => $this->database->table('audit_events')->where('event_type', TicketTestRelease::EVENT)->count(),
            'files' => $this->database->table('reservation_attachments')->orderBy('id')->get(['id', 'scan_status', 'scanned_at', 'available_at', 'removed_at', 'sha256'])
                ->map(fn (object $row): array => (array) $row)->all(),
        ];
    }

    private function refused(callable $action, string $exception, ?string $message = null): void
    {
        $state = $this->state();
        try {
            $action();
            $this->fail('The release must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($message !== null) {
                $this->assertSame([__($message)], $error->errors()['release'] ?? null, json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
            }
        }
        $this->assertSame($state, $this->state());
        $this->assertSame(0, $this->database->transactionLevel());
    }

    private function smtp(): FinanceSmtpStream
    {
        require_once __DIR__.'/FinanceDeliveryTest.php';
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 2525, 'timeout' => 30]);
        config()->set('mail.from', ['address' => 'crm-sender@example.test', 'name' => 'Caesar CRM']);
        $this->smtp = new FinanceSmtpStream;
        $this->smtp->setTimeout(30);
        Mail::purge('smtp');
        $this->ticketTransport = new EsmtpTransport('127.0.0.1', 2525, false, null, null, $this->smtp);
        Mail::mailer('smtp')->setSymfonyTransport($this->ticketTransport);

        return $this->smtp;
    }

    /** The unscanned label as the notice's own frozen locale renders it, for the frozen file names. */
    private function label(object $notice): string
    {
        $locale = json_decode($notice->payload_snapshot, true)['locale'] ?? 'ar';
        $names = $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notice->id)->orderBy('id')->pluck('filename_snapshot')->all();

        return trans('finance_mail.unscanned', ['files' => implode(', ', $names)], $locale);
    }

    public function test_head_release_is_staging_only_strict_scoped_hash_bound_idempotent_and_audited(): void
    {
        $this->staffOf('department_head');
        $publicId = $this->created([], ['png' => 'ticket.png', 'pdf' => 'ticket.pdf']);
        $other = $this->created(['pnr' => 'ZZ11YY']);
        [$first, $second] = $this->filesOf($publicId);
        $foreign = $this->filesOf($other)[0];

        foreach ([[true, 'local'], [true, 'production'], [true, 'testing'], [false, 'staging']] as [$flag, $environment]) {
            $this->exception($flag, $environment);
            $this->refused(fn () => $this->release($publicId, [(string) $first->id]), ValidationException::class, 'reservation_ticket_ui.release_unavailable');
        }
        $this->exception();
        foreach ([null, [], 'x', [''], ['0'], ['-1'], ['1.0'], [' 1'], ['99999999999999999999'], ['9223372036854775808'], ['a' => (string) $first->id],
            array_fill(0, 11, (string) $first->id)] as $ids) {
            $this->refused(fn () => $this->release($publicId, $ids), ValidationException::class, 'reservation_ticket_ui.release_invalid');
        }
        // Another ticket's file or a missing ID through this ticket is not this ticket's file.
        $this->refused(fn () => $this->release($publicId, [(string) $foreign->id]), ValidationException::class, 'reservation_ticket_ui.release_ineligible');
        $this->refused(fn () => $this->release($publicId, [(string) $first->id, '9223372036854775807']), ValidationException::class, 'reservation_ticket_ui.release_ineligible');
        $this->refused(fn () => $this->release('TKT-2026-999999', [(string) $first->id]), AuthorizationException::class);
        $this->refused(fn () => $this->release('../'.$publicId, [(string) $first->id]), AuthorizationException::class);

        // Changed, resized or missing private bytes refuse the whole post, nothing partial.
        $bytes = file_get_contents($this->path($second));
        file_put_contents($this->path($second), $this->tampered($bytes));
        $this->refused(fn () => $this->release($publicId, [(string) $first->id, (string) $second->id]), ValidationException::class, 'reservation_ticket_ui.release_bytes');
        file_put_contents($this->path($second), $bytes.'X');
        $this->refused(fn () => $this->release($publicId, [(string) $second->id]), ValidationException::class, 'reservation_ticket_ui.release_bytes');
        unlink($this->path($second));
        $this->refused(fn () => $this->release($publicId, [(string) $second->id]), ValidationException::class, 'reservation_ticket_ui.release_bytes');
        file_put_contents($this->path($second), $bytes);

        // A repeated ID counts once; the file stays pending_scan with no scan or availability time.
        $this->assertSame(['public_id' => $publicId, 'released' => [(int) $first->id]], $this->release($publicId, [(string) $first->id, (int) $first->id]));
        $row = $this->database->table('ticket_attachment_test_releases')->sole();
        $this->assertSame([(int) $first->id, (int) $first->air_ticket_id, $first->sha256, $this->staff['id']],
            [(int) $row->reservation_attachment_id, (int) $row->air_ticket_id, $row->sha256_snapshot, (int) $row->released_by_user_id]);
        $stored = $this->database->table('reservation_attachments')->where('id', $first->id)->sole();
        $this->assertSame(['pending_scan', null, null], [$stored->scan_status, $stored->scanned_at, $stored->available_at]);
        $audit = $this->database->table('audit_events')->where('event_type', TicketTestRelease::EVENT)->sole();
        $this->assertSame(['air_ticket', (int) $first->air_ticket_id, (int) $this->staff['department']], [$audit->subject_type, (int) $audit->subject_id, (int) $audit->department_id]);
        $this->assertSame(['public_id' => $publicId, 'attachment_ids' => [(int) $first->id], 'unscanned' => true, 'environment' => 'staging'], json_decode($audit->after_json, true));
        $this->assertStringNotContainsString($first->storage_key, $audit->after_json);

        // Repeating changes nothing; adding the second file releases only it, in one new audit row.
        $state = $this->state();
        $this->assertSame(['public_id' => $publicId, 'released' => []], $this->release($publicId, [(string) $first->id]));
        $this->assertSame($state, $this->state());
        $this->assertSame(['public_id' => $publicId, 'released' => [(int) $second->id]], $this->release($publicId, [(string) $first->id, (string) $second->id]));
        $this->assertSame(2, $this->database->table('audit_events')->where('event_type', TicketTestRelease::EVENT)->count());
        // Even an already released file is refused once its bytes changed.
        file_put_contents($this->path($first), $this->tampered(file_get_contents($this->path($first))));
        $this->refused(fn () => $this->release($publicId, [(string) $first->id]), ValidationException::class, 'reservation_ticket_ui.release_bytes');

        // Quarantined files are never released; the schema keeps one release per file and the ticket/file pair.
        $this->database->table('reservation_attachments')->where('id', $foreign->id)->update(['scan_status' => 'quarantined', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->refused(fn () => $this->release($other, [(string) $foreign->id]), ValidationException::class, 'reservation_ticket_ui.release_ineligible');
        $release = ['reservation_attachment_id' => $second->id, 'air_ticket_id' => $second->air_ticket_id, 'sha256_snapshot' => $second->sha256,
            'released_by_user_id' => $this->staff['id'], 'released_at' => DB::raw('UTC_TIMESTAMP(6)')];
        foreach ([$release, ['reservation_attachment_id' => $foreign->id, 'air_ticket_id' => $first->air_ticket_id] + $release,
            ['reservation_attachment_id' => $foreign->id, 'air_ticket_id' => $foreign->air_ticket_id, 'sha256_snapshot' => 'NOT-A-HASH'] + $release] as $bad) {
            try {
                $this->database->table('ticket_attachment_test_releases')->insert($bad);
                $this->fail('The schema must refuse a duplicate, cross-ticket or malformed release.');
            } catch (QueryException) {
            }
        }

        // A populated release table refuses rollback before any DDL.
        $migration = require database_path('migrations/2026_10_28_000061_create_ticket_attachment_test_releases_table.php');
        try {
            $migration->down();
            $this->fail('A populated rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated ticket attachment test releases.', $error->getMessage());
        }
        $this->assertSame(2, $this->database->table('ticket_attachment_test_releases')->count());
    }

    public function test_only_a_current_head_of_the_tickets_own_reservations_department_releases(): void
    {
        $this->staffOf('department_head');
        $this->exception();
        $publicId = $this->created();
        $file = $this->filesOf($publicId)[0];

        $foreign = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'قسم آخر', 'name_en' => 'Other', 'display_order' => 2]);
        // The Owner session is never a release head, whatever its exceptional ticket reads allow.
        $state = $this->state();
        try {
            app(TicketTestRelease::class)->release($this->session, $publicId, [(string) $file->id]);
            $this->fail('The Owner session must not release.');
        } catch (AuthorizationException|ValidationException) {
        }
        $this->assertSame($state, $this->state());
        // A ticket of another department, then the head's own department no longer RESERVATIONS.
        $this->database->table('air_tickets')->where('public_id', $publicId)->update(['department_id' => $foreign]);
        $this->refused(fn () => $this->release($publicId, [(string) $file->id]), AuthorizationException::class);
        $this->database->table('air_tickets')->where('public_id', $publicId)->update(['department_id' => $this->staff['department']]);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA']);
        $this->refused(fn () => $this->release($publicId, [(string) $file->id]), AuthorizationException::class);
    }

    public function test_employee_cannot_release_and_downloads_only_own_usable_ticket_files(): void
    {
        $this->staffOf('employee');
        $this->exception();
        $publicId = $this->created([], ['png' => 'ticket.png', 'pdf' => 'ticket.pdf']);
        [$pending, $released] = $this->filesOf($publicId);
        $this->refused(fn () => $this->release($publicId, [(string) $pending->id]), AuthorizationException::class);
        $this->refused(fn () => $this->release($publicId, [(string) $released->id]), AuthorizationException::class);
        $downloads = app(TicketAttachmentDownloads::class);
        $read = fn (object $file, bool $asOwner = false): array => $downloads->read($asOwner ? $this->session : $this->staffSession, $publicId, (int) $file->id, $asOwner);
        $denied = function (callable $action): void {
            try {
                $action();
                $this->fail('The download must be refused.');
            } catch (AuthorizationException|ValidationException) {
            }
        };

        // D-262: with no release at all, both of the employee's own saved files are served, unscanned.
        $this->assertSame(0, $this->database->table('ticket_attachment_test_releases')->count());
        $this->assertSame([TicketPendingUploadsTest::bytes('png'), 'image/png', true], [$read($pending)['bytes'], $read($pending)['mime'], $read($pending)['unscanned']]);
        $file = $read($released);
        $this->assertSame([TicketPendingUploadsTest::bytes('pdf'), 'application/pdf', true], [$file['bytes'], $file['mime'], $file['unscanned']]);
        $this->assertSame($released->safe_name, $file['name']);
        // The Owner reads company-wide through the Owner session only.
        $this->assertSame(TicketPendingUploadsTest::bytes('pdf'), $read($released, true)['bytes']);
        // A missing private file is refused, whatever the row says.
        $bytes = file_get_contents($this->path($released));
        unlink($this->path($released));
        $denied(fn () => $read($released));
        file_put_contents($this->path($released), $bytes);

        // Outside Staging, without the flag, or with changed bytes, nothing unscanned is served.
        foreach (['local', 'testing'] as $environment) {
            $this->exception(true, $environment);
            $denied(fn () => $read($pending));
        }
        $this->exception(true, 'production');
        $denied(fn () => $read($released));
        $denied(fn () => $read($released, true));
        $this->exception(false);
        $denied(fn () => $read($released));
        $this->exception();
        $bytes = file_get_contents($this->path($released));
        file_put_contents($this->path($released), $this->tampered($bytes));
        $denied(fn () => $read($released));
        file_put_contents($this->path($released), $bytes);
        $this->assertSame($bytes, $read($released)['bytes']);
        // A scanned file is served as scanned; a quarantined one never.
        $this->database->table('reservation_attachments')->where('id', $pending->id)->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertFalse($read($pending)['unscanned']);
        $this->database->table('reservation_attachments')->where('id', $pending->id)->update(['scan_status' => 'quarantined']);
        $denied(fn () => $read($pending));
        // Another creator's ticket is outside the employee's scope; a file ID of another ticket never resolves through this one.
        $this->database->table('air_tickets')->where('public_id', $publicId)->update(['creator_user_id' => $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id')]);
        $denied(fn () => $read($released));
        $this->assertSame($bytes, $read($released, true)['bytes']);
        $denied(fn () => $downloads->read($this->staffSession, 'TKT-2026-999999', (int) $released->id));
        // The Owner session never passes as staff: the staff path is refused (last, as the refusal may end that session).
        $denied(fn () => $downloads->read($this->session, $publicId, (int) $released->id, false));
    }

    public function test_saved_test_files_send_frozen_creation_and_correction_notices_labelled_unscanned_without_a_release(): void
    {
        $this->staffOf('department_head');
        $smtp = $this->smtp();
        $this->exception(false);
        $publicId = $this->created(['operation_type' => 'partial_refund', 'fare_mode' => null, 'refund_to_customer' => '75.25', 'refund_from_supplier' => '80']);
        $file = $this->filesOf($publicId)[0];
        $preparation = app(TicketFinancePreparation::class);
        $worker = app(FinanceDelivery::class);

        // Without the flag the pending file is not ready: the frozen notice waits without an attempt.
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        $creation = $this->database->table('finance_notifications')->sole();
        $frozen = [$creation->payload_snapshot, $this->database->table('finance_recipients')->orderBy('id')->pluck('email_snapshot', 'id')->all(),
            $this->database->table('finance_notification_attachments')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()];
        // D-262: with the exception active the saved file is sent with no head release at all.
        $this->exception();
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(1, $smtp->accepted);
        $message = quoted_printable_decode($smtp->accepted[0][1]);
        $this->assertStringContainsString($this->label($creation), $message);
        $this->assertStringNotContainsString($file->storage_key, $message);

        // The correction keeps the released file; its own frozen notice is sent labelled too, the creation notice unchanged.
        $this->database->statement('SET timestamp = UNIX_TIMESTAMP() + 5');
        app(TicketCorrection::class)->correct($this->staffSession, $publicId, 1, 'ticket-correct-0001',
            $this->input(['operation_type' => 'partial_refund', 'fare_mode' => null, 'refund_to_customer' => '75.25', 'refund_from_supplier' => '80', 'pnr' => 'ZZ99YY']), 'تصحيح رقم الحجز');
        $correction = $this->database->table('finance_notifications')->where('event_type', 'approved_change')->sole();
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(['delivered' => 1, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(2, $smtp->accepted);
        $message = quoted_printable_decode($smtp->accepted[1][1]);
        $this->assertStringContainsString('ZZ99YY', $message);
        $this->assertStringContainsString($this->label($correction), $message);
        $this->assertSame($frozen, [$this->database->table('finance_notifications')->where('id', $creation->id)->value('payload_snapshot'),
            $this->database->table('finance_recipients')->where('finance_notification_id', $creation->id)->orderBy('id')->pluck('email_snapshot', 'id')->all(),
            $this->database->table('finance_notification_attachments')->where('finance_notification_id', $creation->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()]);
        $this->assertStringNotContainsString('unscanned', $correction->payload_snapshot);
        $stored = $this->database->table('reservation_attachments')->where('id', $file->id)->sole();
        $this->assertSame(['pending_scan', null, null, $file->sha256], [$stored->scan_status, $stored->scanned_at, $stored->available_at, $stored->sha256]);
        $this->assertSame(['delivered', 'delivered'], $this->database->table('finance_notifications')->orderBy('id')->pluck('status')->all());
        $this->assertSame([0, 0], [$this->database->table('ticket_attachment_test_releases')->count(), $this->database->table('audit_events')->where('event_type', TicketTestRelease::EVENT)->count()]);
        // Accepted deliveries are never resent.
        $this->assertSame(['prepared' => 0, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(['delivered' => 0, 'failed' => 0, 'unknown' => 0], $worker->deliverDue());
        $this->assertCount(2, $smtp->accepted);
    }

    public function test_production_changed_and_removed_test_files_hold_or_fail_notices_without_a_scan(): void
    {
        $this->staffOf('department_head');
        $smtp = $this->smtp();
        $this->exception();
        $publicId = $this->created();
        $file = $this->filesOf($publicId)[0];
        $preparation = app(TicketFinancePreparation::class);
        $worker = app(FinanceDelivery::class);
        // A historical release row changes nothing either way.
        $this->release($publicId, [(string) $file->id]);

        // Production, local, testing, or Staging without the flag, never accepts an unscanned file, released or not.
        foreach ([[true, 'production'], [true, 'local'], [true, 'testing'], [false, 'staging']] as [$flag, $environment]) {
            $this->exception($flag, $environment);
            $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        }
        // Changed bytes hold the notice at preparation, and fail it at the worker's own spool re-check after preparation.
        $this->exception();
        $bytes = file_get_contents($this->path($file));
        file_put_contents($this->path($file), $this->tampered($bytes));
        $this->assertSame(['prepared' => 0, 'waiting' => 1], $preparation->prepare());
        file_put_contents($this->path($file), $bytes);
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        file_put_contents($this->path($file), $this->tampered($bytes));
        $this->assertSame(['delivered' => 0, 'failed' => 1, 'unknown' => 0], $worker->deliverDue());
        $this->assertSame([], $smtp->accepted);
        file_put_contents($this->path($file), $bytes);

        // A correction removing the unscanned file: no removal proof exists, so no notice may use it any more; the removed
        // file is neither downloadable nor releasable, and nothing was marked scanned. Its new file is eligible at once.
        $creation = $this->database->table('finance_notifications')->where('event_type', 'request')->sole();
        $this->database->statement('SET timestamp = UNIX_TIMESTAMP() + 5');
        app(TicketCorrection::class)->correct($this->staffSession, $publicId, 1, 'ticket-correct-0002', $this->input(['pnr' => 'ZZ99YY']), 'إزالة الملف',
            ['remove' => [(string) $file->id], 'attachments' => [$this->upload('pdf', 'new.pdf')]]);
        $removed = $this->database->table('reservation_attachments')->where('id', $file->id)->sole();
        $this->assertSame(['removed', null, null], [$removed->scan_status, $removed->scanned_at, $removed->available_at]);
        $correction = $this->database->table('finance_notifications')->where('event_type', 'approved_change')->sole();
        $this->refused(fn () => $this->release($publicId, [(string) $file->id]), ValidationException::class, 'reservation_ticket_ui.release_ineligible');
        try {
            app(TicketAttachmentDownloads::class)->read($this->staffSession, $publicId, (int) $file->id);
            $this->fail('A removed file must not be served.');
        } catch (AuthorizationException) {
        }
        // Without any release the correction notice is sent; the failed creation notice still never sends its removed file.
        $this->assertSame(['prepared' => 1, 'waiting' => 0], $preparation->prepare());
        $this->assertSame(1, $worker->deliverDue()['delivered']);
        $this->assertCount(1, $smtp->accepted);
        $this->assertStringContainsString($this->label($correction), quoted_printable_decode($smtp->accepted[0][1]));
        $this->assertSame('delivered', $this->database->table('finance_notifications')->where('id', $correction->id)->value('status'));
        $this->assertNotSame('delivered', $this->database->table('finance_notifications')->where('id', $creation->id)->value('status'));
        $this->assertSame(1, $this->database->table('ticket_attachment_test_releases')->count());
        $this->assertSame(0, $this->database->table('reservation_attachments')->whereNotNull('scanned_at')->count());
    }
}
