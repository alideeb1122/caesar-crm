<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Reservations\TicketCreation;
use App\Reservations\TicketPendingUploads;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StaffSetupTestCase;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * Real routes, staff session, CSRF and MariaDB for the S-07-S1-T ticket file endpoints. Local HTTP is never Staging, so the
 * release is refused here whatever the flag; the Staging release itself is proven in TicketTestReleaseTest.
 */
class TicketTestReleaseHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['ticket_attachment_test_releases', 'finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes',
        'reservation_attachments', 'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private string $files;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ticket-release-http-'.bin2hex(random_bytes(8));
        mkdir($this->files.'/in', 0700, true);
        config()->set('filesystems.disks.reservation_attachments.root', $this->files.'/disk');
        Storage::forgetDisk(TicketPendingUploads::DISK);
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
        Storage::forgetDisk(TicketPendingUploads::DISK);
        if (isset($this->files)) {
            (new Filesystem)->deleteDirectory($this->files);
        }
        parent::tearDown();
    }

    /** An active RESERVATIONS head over HTTP, with two saved tickets created through the real service; returns their IDs. */
    private function tickets(): array
    {
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->database->table('finance_routes')->insert([
            'department_id' => $this->staff['department'], 'event_type' => 'request', 'email_address' => 'finance@example.test',
            'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
        ]);
        $supplier = $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد الطيران', 'name_en' => null, 'normalized_name' => 'مورد الطيران',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $ids = [];
        foreach (['AB12CD', 'ZZ11YY'] as $pnr) {
            $path = $this->files.'/in/'.bin2hex(random_bytes(8));
            file_put_contents($path, TicketPendingUploadsTest::bytes('pdf'));
            $ids[] = app(TicketCreation::class)->create($this->staffSession, 'ticket-create-'.bin2hex(random_bytes(6)), [
                'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'cash_method' => 'cash', 'customer_type' => 'cash_customer',
                'customer_name' => 'زبون', 'passenger_name' => 'مسافر', 'pnr' => $pnr, 'supplier_id' => (string) $supplier, 'currency' => 'USD',
                'flight_datetime' => '2026-11-01T14:30', 'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0',
                'total_sale_amount' => '100', 'total_cost_amount' => '90',
            ], [new UploadedFile($path, 'ticket.pdf', null, UPLOAD_ERR_OK, true)])['public_id'];
        }
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));

        return $ids;
    }

    public function test_release_is_post_csrf_only_refused_off_staging_and_downloads_are_scoped_links(): void
    {
        [$publicId, $other] = $this->tickets();
        config()->set('reservations.unscanned_test_release', true);
        $file = $this->database->table('reservation_attachments as a')->join('air_tickets as t', 't.id', '=', 'a.air_ticket_id')->where('t.public_id', $publicId)->sole(['a.*']);
        $foreign = $this->database->table('reservation_attachments as a')->join('air_tickets as t', 't.id', '=', 'a.air_ticket_id')->where('t.public_id', $other)->sole(['a.*']);
        $base = '/staff/reservations/tickets/'.$publicId;

        // Pending: no download link and no release form off Staging; a GET never releases, a POST without the token is refused.
        $html = $this->httpRequest($base.'?lang=ar')->assertOk()->getContent();
        $this->assertStringNotContainsString('/files/', $html);
        $this->assertStringNotContainsString('name="attachment_ids[]"', $html);
        $this->httpRequest($base.'/files/'.$file->id)->assertNotFound();
        $this->assertSame(405, $this->httpRequest($base.'/files/release?attachment_ids[]='.$file->id)->getStatusCode());
        foreach (['', 'wrong-token'] as $token) {
            $this->httpRequest($base.'/files/release?lang=ar', ['attachment_ids' => [(string) $file->id], '_token' => $token])->assertStatus(419);
        }
        $this->httpRequest($base.'/files/release?lang=en', ['attachment_ids' => [(string) $file->id]])->assertStatus(303)
            ->assertRedirect(route('staff.reservation-tickets.show', ['publicId' => $publicId, 'lang' => 'en']).'#ticket-detail-files');
        $this->assertStringContainsString(e(__('reservation_ticket_ui.release_unavailable', [], 'en')), $this->httpRequest($base.'?lang=en')->assertOk()->getContent());
        $this->assertSame(0, $this->database->table('ticket_attachment_test_releases')->count());
        $this->assertSame('pending_scan', $this->database->table('reservation_attachments')->where('id', $file->id)->value('scan_status'));

        // Scanned: a link, the exact private bytes with safe headers, and nothing private in the page.
        $this->database->table('reservation_attachments')->update(['scan_status' => 'available', 'scanned_at' => DB::raw('UTC_TIMESTAMP(6)'), 'available_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $html = $this->httpRequest($base.'?lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('staff.reservation-tickets.file', ['publicId' => $publicId, 'id' => $file->id, 'lang' => 'ar']).'"', $html);
        $this->assertStringNotContainsString('/files/'.$foreign->id.'"', $html);
        foreach ([$file->storage_key, $file->sha256, $this->files] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
        $download = $this->httpRequest($base.'/files/'.$file->id)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Caesar-File-Scan', 'scanned');
        $this->assertSame(TicketPendingUploadsTest::bytes('pdf'), $download->getContent());
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment;', $download->headers->get('Content-Disposition'));
        // Another ticket's file ID through this ticket, an overlong ID and a missing ticket are the same plain 404.
        $this->httpRequest($base.'/files/'.$foreign->id)->assertNotFound();
        $this->httpRequest($base.'/files/99999999999999999999')->assertNotFound();
        $this->httpRequest('/staff/reservations/tickets/TKT-2026-999999/files/'.$file->id)->assertNotFound();
        // The Owner route is not reachable with a staff session.
        $this->assertNotSame(200, $this->httpRequest('/owner/reservations/tickets/'.$publicId.'/files/'.$file->id)->getStatusCode());
    }
}
