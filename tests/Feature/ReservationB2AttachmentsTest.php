<?php

namespace Tests\Feature;

use App\Finance\FinanceMessage;
use App\Identity\StaffLogin;
use App\Notifications\CalendarInbox;
use App\Notifications\NotificationCenter;
use App\Organization\Departments;
use App\Reservations\ReservationAttachmentCleanup;
use App\Reservations\ReservationAttachmentOffload;
use App\Reservations\ReservationStorageHealth;
use App\Reservations\TicketCreation;
use App\Reservations\TicketFileReadiness;
use App\Reservations\TicketPendingUploads;
use Aws\S3\S3Client;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeB2;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * RES-B2-30 over real MariaDB, services and routes with FakeB2 behind the real SDK client: per-file backends, scoped presigned
 * downloads, intake failure safety, and the monthly cleanup's scope, fail-closed removal, idempotency, audit and preservation of
 * every record and finance notice. No network, real bucket or mailbox is used.
 */
class ReservationB2AttachmentsTest extends StaffSetupTestCase
{
    private const TABLES = ['user_notifications', 'notification_events', 'reservation_storage_state', 'ticket_attachment_test_releases', 'finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes',
        'reservation_attachments', 'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private string $files;

    private FakeB2 $b2;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-reservation-b2-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
        $this->b2 = FakeB2::bind(false);
        // The disposable disk's free space is unknown; the reserve rule itself is set per test where it matters.
        config()->set('reservations.b2.local_reserve_bytes', 0);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::TABLES as $table) {
                $this->database->table($table)->delete();
            }
            $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => 1]);
        }
        app()->offsetUnset(S3Client::class);
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    /** An active RESERVATIONS head with a finance route and a supplier, signed in to the services. */
    private function prepareReservationHead(): void
    {
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $this->supplier = $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد الطيران', 'name_en' => null, 'normalized_name' => 'مورد الطيران',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
    }

    /** One ticket with one PDF through the real creation service; returns its public ID. */
    private function ticket(string $pnr): string
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, TicketPendingUploadsTest::bytes('pdf'));

        return app(TicketCreation::class)->create($this->staffSession, 'ticket-create-'.bin2hex(random_bytes(6)), [
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
            'customer_name' => 'زبون', 'passenger_name' => 'مسافر', 'pnr' => $pnr, 'supplier_id' => (string) $this->supplier, 'currency' => 'USD',
            'flight_datetime' => '2026-11-01T14:30', 'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0',
            'total_sale_amount' => '100', 'total_cost_amount' => '90',
        ], [new UploadedFile($path, 'ticket.pdf', null, UPLOAD_ERR_OK, true)])['public_id'];
    }

    private function file(string $publicId): object
    {
        return $this->database->table('reservation_attachments as a')->join('air_tickets as t', 't.id', '=', 'a.air_ticket_id')->where('t.public_id', $publicId)->sole(['a.*']);
    }

    private function notice(string $publicId): object
    {
        return $this->database->table('finance_notifications as n')->join('air_tickets as t', 't.id', '=', 'n.air_ticket_id')->where('t.public_id', $publicId)->sole(['n.*']);
    }

    private function available(): void
    {
        $this->database->table('reservation_attachments')->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    private function delivered(string $publicId): void
    {
        $this->database->table('finance_notifications')->where('id', $this->notice($publicId)->id)
            ->update(['status' => 'delivered', 'delivered_at' => DB::raw('UTC_TIMESTAMP(6)'), 'next_attempt_at' => null]);
    }

    private function lookups(): int
    {
        return count(array_filter($this->b2->operations(), fn (string $operation): bool => in_array($operation, ['HeadObject', 'GetObject'], true)));
    }

    private function offload(): array
    {
        return app(ReservationAttachmentOffload::class)->run(50);
    }

    /** @return list<string> kinds of the storage alerts in a user's inbox, oldest first */
    private function alerts(int $userId): array
    {
        return $this->database->table('user_notifications as n')->join('notification_events as e', 'e.id', '=', 'n.notification_event_id')
            ->where('n.recipient_user_id', $userId)->whereIn('e.kind', ReservationStorageHealth::KINDS)->orderBy('n.id')->pluck('e.kind')->all();
    }

    private function ownerId(): int
    {
        return (int) $this->database->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')->where('r.key', 'owner')->value('u.id');
    }

    private function expireCircuit(): void
    {
        $this->database->table('reservation_storage_state')->update(['circuit_open_until' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]);
    }

    public function test_each_file_keeps_its_backend_and_b2_files_download_only_through_scoped_short_lived_links(): void
    {
        $this->prepareReservationHead();
        $old = $this->ticket('AB12CD');
        $this->b2 = FakeB2::bind();
        $new = $this->ticket('ZZ11YY');
        [$oldFile, $newFile] = [$this->file($old), $this->file($new)];

        // The new file is kept locally first, marked for offload; the employee's save never touched B2.
        $this->assertSame(['local', 'local'], [$oldFile->storage_backend, $newFile->storage_backend]);
        $this->assertSame([null, true], [$oldFile->offload_pending_at, $newFile->offload_pending_at !== null]);
        $this->assertSame([], $this->b2->calls);
        $this->assertSame(['offloaded' => 1, 'failed' => 0, 'backlog' => 0], array_intersect_key($this->offload(), ['offloaded' => 1, 'failed' => 1, 'backlog' => 1]));
        $newFile = $this->file($new);
        $this->assertSame(['b2', null], [$newFile->storage_backend, $newFile->offload_pending_at]);
        $this->assertSame([$oldFile->storage_key], Storage::disk(TicketPendingUploads::DISK)->allFiles(), 'The verified fallback copy is removed; the old local original is never touched.');
        $this->assertSame([$newFile->storage_key], $this->b2->keys());

        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
        $base = '/staff/reservations/tickets/';

        // Pending outside Staging: refused before any storage lookup or link.
        $lookups = $this->lookups();
        $this->httpRequest($base.$new.'/files/'.$newFile->id)->assertNotFound();
        $this->assertSame($lookups, $this->lookups());

        $this->available();
        $html = $this->httpRequest($base.$new.'?lang=ar')->assertOk()->getContent();
        foreach ([$newFile->storage_key, 'backblazeb2.com', FakeB2::SECRET] as $private) {
            $this->assertStringNotContainsString($private, $html);
        }
        $redirect = $this->httpRequest($base.$new.'/files/'.$newFile->id)->assertStatus(302);
        $location = (string) $redirect->headers->get('Location');
        $this->assertStringStartsWith('https://s3.eu-central-003.backblazeb2.com/crm-fake-bucket/'.$newFile->storage_key.'?', $location);
        $this->assertStringContainsString('X-Amz-Expires=', $location);
        $this->assertStringNotContainsString(FakeB2::SECRET, $location);
        $this->assertStringContainsString('no-store', (string) $redirect->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $redirect->headers->get('Referrer-Policy'));

        // The old local file is still served from the local disk, byte for byte, after B2 was enabled.
        $this->assertSame(TicketPendingUploadsTest::bytes('pdf'), $this->httpRequest($base.$old.'/files/'.$oldFile->id)->assertOk()->getContent());

        // Another ticket's file through this ticket gets the plain 404 without any storage lookup; a missing object gets no link.
        $lookups = $this->lookups();
        $this->httpRequest($base.$old.'/files/'.$newFile->id)->assertNotFound();
        $this->assertSame($lookups, $this->lookups());
        // A cloud-only file that cannot be reached is temporary, never "removed": back to the ticket with a plain retry notice.
        $this->b2->objects = [];
        $back = $this->httpRequest($base.$new.'/files/'.$newFile->id.'?lang=en')->assertStatus(303);
        $this->assertStringStartsWith(route('staff.reservation-tickets.show', ['publicId' => $new, 'lang' => 'en']), (string) $back->headers->get('Location'));
        $html = $this->httpRequest($base.$new.'?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString(e(__('reservation_storage.download_retry', [], 'en')), $html);
        $this->assertStringNotContainsString(e(__('reservation_ticket_ui.file_purged', [], 'en')), $html, 'The file is not labelled unavailable.');
        // With the circuit open B2 is not called at all.
        $this->database->table('reservation_storage_state')->update(['circuit_open_until' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 10 MINUTE')]);
        $lookups = $this->lookups();
        $this->httpRequest($base.$new.'/files/'.$newFile->id)->assertStatus(303);
        $this->assertSame($lookups, $this->lookups());
        $this->assertSame([], $this->alerts($this->staff['id']), 'Employees never get infrastructure notices.');
        // The Owner route is not reachable with a staff session.
        $this->expireCircuit();
        $this->b2->addVersion($newFile->storage_key, TicketPendingUploadsTest::bytes('pdf'));
        $owner = $this->httpRequest('/owner/reservations/tickets/'.$new.'/files/'.$newFile->id);
        $this->assertNotSame(200, $owner->getStatusCode());
        $this->assertStringNotContainsString('backblazeb2.com', (string) $owner->headers->get('Location'));
    }

    public function test_a_b2_outage_never_blocks_saving_and_alerts_only_the_owner_once_until_the_backlog_drains(): void
    {
        $this->prepareReservationHead();
        $owner = $this->ownerId();
        $this->b2 = FakeB2::bind();
        $this->b2->failures['PutObject'] = 'ServiceUnavailable';

        // The employee's save succeeds normally: the file is kept locally and nothing calls B2.
        $first = $this->ticket('AB12CD');
        $this->assertSame([], $this->b2->calls);
        $this->assertSame(['failed' => 1, 'state' => 'fallback', 'backlog' => 1], array_intersect_key($this->offload(), ['failed' => 1, 'state' => 1, 'backlog' => 1]));
        $this->assertSame(['local', true], [$this->file($first)->storage_backend, $this->file($first)->offload_pending_at !== null]);
        $this->assertTrue(Storage::disk(TicketPendingUploads::DISK)->exists($this->file($first)->storage_key), 'Nothing is lost while B2 is down.');
        $this->assertSame(['reservation_storage_incident'], $this->alerts($owner));
        $this->assertSame([], $this->alerts($this->staff['id']));

        // The open circuit: later saves still succeed locally, the next run makes no B2 call and sends no second incident.
        $second = $this->ticket('ZZ11YY');
        $calls = count($this->b2->calls);
        $this->assertSame('fallback', $this->offload()['state']);
        $this->assertSame($calls, count($this->b2->calls));
        $this->assertSame(['reservation_storage_incident'], $this->alerts($owner));

        // The Owner sees it in the existing inbox and bell count; staff inboxes never list it.
        $this->assertSame(1, app(CalendarInbox::class)->unreadForOwner($this->session));
        $item = app(CalendarInbox::class)->pageForOwner($this->session, ['type' => null, 'status' => null, 'page' => 1])->getCollection()->sole();
        $this->assertSame(['storage', 'reservation_storage.incident_title', null], [$item->type, $item->title_key, $item->open]);
        $this->assertSame(0, app(CalendarInbox::class)->pageForOwner($this->session, ['type' => 'calendar', 'status' => null, 'page' => 1])->total());
        $this->assertSame(0, app(CalendarInbox::class)->unreadForStaff($this->staffSession));
        $this->assertSame(0, app(NotificationCenter::class)->page($this->staffSession, ['type' => null, 'status' => null, 'page' => 1])->total());

        // Recovery: once the circuit expires the run probes B2, moves the whole backlog, then reports recovery exactly once.
        unset($this->b2->failures['PutObject']);
        $this->expireCircuit();
        $this->assertSame(['offloaded' => 2, 'failed' => 0, 'state' => 'healthy', 'backlog' => 0],
            array_intersect_key($this->offload(), ['offloaded' => 1, 'failed' => 1, 'state' => 1, 'backlog' => 1]));
        $this->assertSame(['b2', 'b2'], [$this->file($first)->storage_backend, $this->file($second)->storage_backend]);
        $this->assertSame([], Storage::disk(TicketPendingUploads::DISK)->allFiles());
        $this->offload();
        $this->assertSame(['reservation_storage_incident', 'reservation_storage_recovered'], $this->alerts($owner));
        $this->assertSame([2, 2], [$this->database->table('air_tickets')->count(), $this->database->table('reservation_attachments')->count()], 'No duplicate record.');
    }

    public function test_an_empty_queue_does_not_report_recovery_until_b2_responds(): void
    {
        $this->prepareReservationHead();
        $owner = $this->ownerId();
        $this->b2 = FakeB2::bind();
        app(ReservationStorageHealth::class)->recordFailure();
        $this->assertSame('fallback', $this->offload()['state']);
        $this->expireCircuit();
        $this->b2->failures['ListObjectVersions'] = 'ServiceUnavailable';
        $this->assertSame('fallback', $this->offload()['state']);
        $this->assertSame(['reservation_storage_incident'], $this->alerts($owner));
        $this->expireCircuit();
        unset($this->b2->failures['ListObjectVersions']);
        $this->assertSame('healthy', $this->offload()['state']);
        $this->assertSame(['reservation_storage_incident', 'reservation_storage_recovered'], $this->alerts($owner));
        $this->assertSame(0, Artisan::call('reservations:attachments-usage'));
        $this->assertStringContainsString('pending_bytes=0', Artisan::output());
    }

    public function test_when_neither_store_can_take_the_files_nothing_is_saved_and_the_form_asks_to_retry(): void
    {
        $this->prepareReservationHead();
        $this->b2 = FakeB2::bind();
        config()->set('reservations.b2.local_cap_bytes', 1);
        $this->b2->failures['PutObject'] = 'ServiceUnavailable';
        foreach ([1, 2] as $attempt) {
            try {
                $this->ticket('AB12CD');
                $this->fail('Creation must not report success.');
            } catch (ValidationException $error) {
                $this->assertSame([__('reservation_storage.retry')], $error->errors()['attachments']);
            }
            if ($attempt === 1) {
                // The failed direct write opened the circuit, so the second attempt does not wait on B2 again.
                $calls = count($this->b2->calls);
                $this->assertNotNull($this->database->table('reservation_storage_state')->value('circuit_open_until'));
            }
        }
        $this->assertSame($calls, count($this->b2->calls));
        $this->assertSame([0, 0, 0], [$this->database->table('air_tickets')->count(), $this->database->table('reservation_attachments')->count(),
            $this->database->table('finance_notifications')->count()]);
        $this->assertSame([], $this->b2->keys());
        $this->assertSame([], Storage::disk(TicketPendingUploads::DISK)->allFiles());

        // The local disk reserve refuses the fallback too; with B2 healthy the save then goes to B2 directly.
        config()->set('reservations.b2.local_cap_bytes', 0);
        config()->set('reservations.b2.local_reserve_bytes', PHP_INT_MAX);
        unset($this->b2->failures['PutObject']);
        $this->expireCircuit();
        $saved = $this->ticket('CD34EF');
        $this->assertSame(['b2', null], [$this->file($saved)->storage_backend, $this->file($saved)->offload_pending_at]);
        $this->assertSame([], Storage::disk(TicketPendingUploads::DISK)->allFiles());
    }

    public function test_an_offload_racing_the_monthly_cleanup_never_brings_a_purged_file_back(): void
    {
        $this->prepareReservationHead();
        $this->b2 = FakeB2::bind();
        $file = $this->file($this->ticket('AB12CD'));
        // The cleanup commits while the upload is in flight: it removes the local copy and marks the row purged.
        $this->b2->afterPut = function () use ($file): void {
            Storage::disk(TicketPendingUploads::DISK)->delete($file->storage_key);
            $this->database->table('reservation_attachments')->where('id', $file->id)->update(['purged_at' => DB::raw('UTC_TIMESTAMP(6)'), 'offload_pending_at' => null]);
        };
        $this->assertSame(['offloaded' => 0, 'skipped' => 1, 'failed' => 0], array_intersect_key($this->offload(), ['offloaded' => 1, 'skipped' => 1, 'failed' => 1]));
        $row = $this->database->table('reservation_attachments')->where('id', $file->id)->sole();
        $this->assertSame(['local', null, true], [$row->storage_backend, $row->offload_pending_at, $row->purged_at !== null]);
        $this->assertSame([], $this->b2->keys(), 'The copy uploaded during the cleanup is removed by version.');
        $this->assertSame([], Storage::disk(TicketPendingUploads::DISK)->allFiles());
        $this->b2->afterPut = null;
        $this->assertSame(['offloaded' => 0, 'skipped' => 0], array_intersect_key($this->offload(), ['offloaded' => 1, 'skipped' => 1]), 'A purged file is never pending again.');
    }

    public function test_capacity_levels_warn_the_owner_then_keep_new_files_local_and_recover_with_hysteresis(): void
    {
        $this->prepareReservationHead();
        $owner = $this->ownerId();
        $this->b2 = FakeB2::bind();
        config()->set('reservations.b2.capacity_bytes', 1000);
        $measure = function (int $bytes): array {
            $this->b2->objects = [];
            $this->b2->addVersion(str_repeat('a', 64), str_repeat('x', (int) ceil($bytes / 2)));
            $this->b2->addVersion(str_repeat('a', 64), str_repeat('x', (int) floor($bytes / 2)));
            $this->database->table('reservation_storage_state')->update(['measured_at' => null]);

            return $this->offload();
        };

        $this->assertSame('healthy', $this->offload()['state']);
        $lists = count(array_keys($this->b2->operations(), 'ListObjectVersions', true));
        $this->offload();
        $this->assertSame($lists, count(array_keys($this->b2->operations(), 'ListObjectVersions', true)), 'Measured once per interval, never per run or request.');
        $measure(720);
        $this->assertSame([1, []], [(int) $this->database->table('reservation_storage_state')->value('capacity_level'), $this->alerts($owner)], '70% is a log line only.');
        $measure(860);
        $this->assertSame(['reservation_storage_warning'], $this->alerts($owner));
        $measure(960);
        $this->assertSame(['reservation_storage_warning', 'reservation_storage_incident'], $this->alerts($owner));

        // Full: a new file stays local and is not offloaded; inside the hysteresis band it stays that way.
        $file = $this->file($this->ticket('AB12CD'));
        $this->assertSame('fallback', $measure(910)['state']);
        $this->assertSame('local', $this->file($this->database->table('air_tickets')->value('public_id'))->storage_backend);
        $this->assertNotContains('PutObject', $this->b2->operations());

        // Below 90%: offload resumes; recovery follows once the backlog is empty, and each alert was sent once.
        $this->assertSame(['offloaded' => 1, 'state' => 'healthy'], array_intersect_key($measure(400), ['offloaded' => 1, 'state' => 1]));
        $this->assertContains($file->storage_key, $this->b2->keys());
        $measure(400);
        $this->assertSame(['reservation_storage_warning', 'reservation_storage_incident', 'reservation_storage_recovered'], $this->alerts($owner));
        $this->assertSame(0, (int) $this->database->table('reservation_storage_state')->value('warned'));
        $this->assertSame([], $this->alerts($this->staff['id']));
    }

    public function test_monthly_cleanup_removes_only_settled_earlier_files_fails_closed_and_keeps_every_record_and_notice(): void
    {
        $this->prepareReservationHead();
        $local = $this->ticket('AA11AA');
        $this->b2 = FakeB2::bind();
        [$remote, $queued, $quarantined, $upcoming] = [$this->ticket('BB22BB'), $this->ticket('CC33CC'), $this->ticket('DD44DD'), $this->ticket('EE55EE')];
        $this->assertSame(4, $this->offload()['offloaded']);
        $this->available();
        foreach ([$local, $remote, $quarantined, $upcoming] as $publicId) {
            $this->delivered($publicId);
        }
        $this->database->table('reservation_attachments')->where('id', $this->file($quarantined)->id)->update(['scan_status' => 'quarantined']);
        $this->database->table('air_tickets')->where('public_id', $upcoming)->update(['flight_at_utc' => '2099-01-01 10:00:00']);
        // ActiveOwnerTestCase freezes MariaDB time independently of the runner's wall clock.
        $thisMonth = new DateTimeImmutable($this->file($local)->created_at, new DateTimeZone('UTC'));
        $this->database->table('air_tickets')->where('public_id', '<>', $upcoming)->update(['flight_at_utc' => $thisMonth->format('Y-m-d H:i:s')]);

        $finance = app(FinanceMessage::class);
        $this->assertTrue($finance->ticketFilesReady($this->notice($local)));
        $this->assertTrue($finance->ticketFilesReady($this->notice($remote)), 'The finance sender reads a B2 file through the same checks.');

        $records = fn (): array => [
            'files' => $this->database->table('reservation_attachments')->orderBy('id')->get()->map(fn (object $row): array => array_diff_key((array) $row, ['purged_at' => 1]))->all(),
            'notices' => $this->database->table('finance_notifications')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'snapshots' => $this->database->table('finance_notification_attachments')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'tickets' => $this->database->table('air_tickets')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ];
        $before = $records();
        $cleanup = app(ReservationAttachmentCleanup::class);
        $nextMonth = $thisMonth->setTimezone(new DateTimeZone('Asia/Damascus'))->modify('first day of next month')->setTime(3, 0);
        $audits = fn (string $result): int => $this->database->table('audit_events')->where('event_type', ReservationAttachmentCleanup::EVENT)->where('result', $result)->count();

        // This month's files are never in scope; earlier months' files are listed by a dry run that removes nothing.
        $this->assertSame(0, $cleanup->run(100, false, $thisMonth)['eligible']);
        $this->assertSame(2, $cleanup->run(100, false, $nextMonth)['eligible']);
        $this->assertSame(0, Artisan::call('reservations:attachments-cleanup'));
        $this->assertSame(1, Artisan::call('reservations:attachments-cleanup --execute'), 'The flag is off by default.');
        $this->assertStringContainsString('disabled', Artisan::output());
        $this->assertSame([4, 1], [count($this->b2->keys()), count(Storage::disk(TicketPendingUploads::DISK)->allFiles())], 'Nothing was removed.');
        $this->assertSame(0, $this->database->table('reservation_attachments')->whereNotNull('purged_at')->count());

        // A refused B2 delete leaves the file, its object and its row untouched, audits the failure and stops the batch.
        $remoteFile = $this->file($remote);
        $this->b2->addVersion($remoteFile->storage_key, 'an older version');
        $this->b2->failures['DeleteObject'] = 'AccessDenied';
        $this->assertSame(['purged' => 1, 'failed' => 1], array_intersect_key($cleanup->run(100, true, $nextMonth), ['purged' => 1, 'failed' => 1]));
        $this->assertNull($this->database->table('reservation_attachments')->where('id', $remoteFile->id)->value('purged_at'));
        $this->assertCount(2, $this->b2->objects[$remoteFile->storage_key]);
        $this->assertSame([1, 1], [$audits('success'), $audits('failure')]);

        // The retry removes every version by ID and marks the row; a third run finds nothing (idempotent).
        unset($this->b2->failures['DeleteObject']);
        $this->assertSame(['eligible' => 1, 'purged' => 1, 'failed' => 0], array_diff_key($cleanup->run(100, true, $nextMonth), ['cutoff' => 1]));
        $this->assertSame(['eligible' => 0, 'purged' => 0, 'failed' => 0], array_diff_key($cleanup->run(100, true, $nextMonth), ['cutoff' => 1]));
        $this->assertSame([2, 1], [$audits('success'), $audits('failure')]);
        $this->assertArrayNotHasKey($remoteFile->storage_key, array_flip($this->b2->keys()));
        foreach (array_filter($this->b2->calls, fn (array $call): bool => $call[0] === 'DeleteObject') as [, $args]) {
            $this->assertNotEmpty($args['VersionId']);
        }
        $this->assertFalse(Storage::disk(TicketPendingUploads::DISK)->exists($this->file($local)->storage_key));

        // Kept back: the queued notice's file, the quarantined file and the upcoming flight's file, bytes intact.
        foreach ([$queued, $quarantined, $upcoming] as $publicId) {
            $kept = $this->file($publicId);
            $this->assertNull($kept->purged_at, $publicId);
            $this->assertContains($kept->storage_key, $this->b2->keys(), $publicId);
        }

        // Every record and frozen notice is unchanged apart from purged_at; the files are listed as unavailable and never sent.
        $this->assertSame($before, $records());
        foreach ([$local, $remote] as $publicId) {
            $file = $this->file($publicId);
            $this->assertNotNull($file->purged_at);
            $this->assertFalse(app(TicketFileReadiness::class)->usable($file));
            $this->assertFalse($finance->ticketFilesReady($this->notice($publicId)), 'A purged file fails closed; nothing is sent without it.');
            $this->assertSame('delivered', $this->notice($publicId)->status);
        }
        $audit = json_decode($this->database->table('audit_events')->where('event_type', ReservationAttachmentCleanup::EVENT)->where('result', 'success')
            ->where('subject_id', $remoteFile->id)->value('after_json'), true);
        $this->assertSame('b2', $audit['storage_backend']);
        $this->assertStringNotContainsString($remoteFile->storage_key, json_encode($audit));
    }

    public function test_cutoff_is_the_start_of_the_damascus_month_in_utc(): void
    {
        $this->assertSame('2026-11-30 21:00:00.000000', ReservationAttachmentCleanup::cutoff(new DateTimeImmutable('2026-12-01 00:30:00', new DateTimeZone('Asia/Damascus'))));
        $this->assertSame('2026-11-30 21:00:00.000000', ReservationAttachmentCleanup::cutoff(new DateTimeImmutable('2026-12-31 20:59:59', new DateTimeZone('UTC'))));
        $this->assertSame('2026-12-31 21:00:00.000000', ReservationAttachmentCleanup::cutoff(new DateTimeImmutable('2026-12-31 21:00:00', new DateTimeZone('UTC'))));
    }
}
