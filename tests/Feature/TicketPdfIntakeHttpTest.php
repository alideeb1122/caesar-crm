<?php

namespace Tests\Feature;

use App\Organization\Departments;
use App\Reservations\TicketPendingUploads;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\StaffSetupTestCase;
use Tests\Support\TicketPdfFixtures;
use Tests\Unit\TicketPendingUploadsTest;

/**
 * TKT-PDF-INTAKE on real routes, staff sessions, CSRF and MariaDB: PDF suggestions write nothing, and the optional booking
 * reference is saved, searched within the existing ticket scopes and corrected through the head's normal revision.
 */
class TicketPdfIntakeHttpTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_notification_attachments', 'finance_recipients', 'finance_notifications', 'finance_routes', 'reservation_revisions',
        'reservation_attachments', 'ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private const READ = '/staff/reservations/tickets/pdf-suggestions';

    private string $files;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->files = sys_get_temp_dir().'/crm-ticket-pdf-http-'.bin2hex(random_bytes(8));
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

    private function signIn(string $role = 'employee', string $code = 'RESERVATIONS'): void
    {
        $this->activeStaff($role);
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
        foreach (['request', 'approved_change'] as $event) {
            $this->database->table('finance_routes')->insert([
                'department_id' => $this->staff['department'], 'event_type' => $event, 'email_address' => 'finance@example.test',
                'effective_from' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND'), 'effective_until' => null, 'created_by_user_id' => $this->staff['id'], 'ended_by_user_id' => null,
            ]);
        }
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد الطيران', 'name_en' => 'Sky Air', 'normalized_name' => 'مورد الطيران',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    private function file(string $bytes, string $name = 'ticket.pdf'): UploadedFile
    {
        $path = $this->files.'/in/'.bin2hex(random_bytes(8));
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, true);
    }

    private function fields(array $overrides = []): array
    {
        return array_replace([
            'idempotency_key' => bin2hex(random_bytes(16)), 'operation_type' => 'issued', 'payment_status' => 'installment', 'cash_location' => '',
            'customer_type' => 'cash_customer', 'customer_name' => 'زبون', 'agent_rep_name' => '', 'passenger_name' => 'MR TESTER DELTA', 'pnr' => 'ZQ-4KXQZT',
            'booking_reference' => '731905', 'supplier_id' => (string) $this->supplier, 'currency' => 'USD', 'flight_datetime' => '2026-11-21T14:20', 'notes' => '',
            'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0', 'total_sale_amount' => '450', 'total_cost_amount' => '412.5',
            'refund_to_customer' => '', 'refund_from_supplier' => '', 'attachments' => [$this->file(TicketPdfFixtures::simple(TicketPdfFixtures::template(4)))],
        ], $overrides);
    }

    /** Rows and private files that a suggestion must never create. */
    private function writes(): array
    {
        return [$this->database->table('air_tickets')->count(), $this->database->table('reservation_attachments')->count(), $this->database->table('command_attempts')->count(),
            $this->database->table('finance_notifications')->count(), $this->database->table('audit_events')->where('event_type', 'like', 'air_ticket.%')->count(),
            count(Storage::disk(TicketPendingUploads::DISK)->allFiles())];
    }

    private function assertSessionsFreeOf(string ...$values): void
    {
        foreach (glob($this->sessionDirectory.'/*') as $file) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString($value, file_get_contents($file));
            }
        }
    }

    public function test_reading_suggests_independent_pnr_and_booking_reference_and_writes_nothing(): void
    {
        $this->signIn();
        $before = $this->writes();
        $response = $this->httpRequest(self::READ.'?lang=en', ['pdf' => $this->file(TicketPdfFixtures::composite(TicketPdfFixtures::template(4)))])
            ->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertJsonPath('status', 'recognized');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([['pnr', 'ZQ-4KXQZT'], ['booking_reference', '731905'], ['passenger_name', 'Mr TESTER DELTA'], ['flight_datetime', '2026-11-21T14:20']],
            array_map(fn (array $field): array => [$field['field'], $field['value']], $response->json('fields')));
        $this->assertSame([__('reservation_ticket_pdf.time_note', [], 'en'), __('reservation_ticket_pdf.attach_note', [], 'en')], $response->json('reminders'));

        // A layout without a booking reference never gets one from its PNR, URL or other numbers.
        $itinerary = $this->httpRequest(self::READ.'?lang=ar', ['pdf' => $this->file(TicketPdfFixtures::simple(TicketPdfFixtures::template(1)))])->assertOk();
        $this->assertSame(['pnr', 'passenger_name', 'flight_datetime'], array_column($itinerary->json('fields'), 'field'));
        $this->assertSame([['booking_reference', __('reservation_ticket_pdf.missing.not_in_layout', [], 'ar')]],
            array_map(fn (array $note): array => [$note['field'], $note['message']], $itinerary->json('notes')));

        $this->assertSame($before, $this->writes());
        $this->assertSessionsFreeOf('ZQ-4KXQZT', '731905', 'TESTER DELTA', 'Q7K2ZD');
    }

    public function test_unreadable_unknown_and_non_pdf_files_only_explain_and_change_nothing(): void
    {
        $this->signIn();
        $before = $this->writes();
        $cases = [
            [['pdf' => $this->file(TicketPendingUploadsTest::bytes('png'), 'scan.png')], 422, 'not_pdf'],
            [['pdf' => $this->file(TicketPendingUploadsTest::bytes('png'), 'scan.pdf')], 422, 'invalid_file'],
            [[], 422, 'invalid_file'],
            [['pdf' => $this->file(TicketPdfFixtures::imageOnly())], 200, 'no_text'],
            [['pdf' => $this->file(TicketPdfFixtures::simple(TicketPdfFixtures::template(3), true))], 200, 'encrypted'],
            [['pdf' => $this->file("%PDF-1.7\n1 0 obj << /Type /Catalog")], 200, 'unreadable'],
            [['pdf' => $this->file(TicketPdfFixtures::simple([[[40, 'Invoice 2026-0012'], [300, 'Total 120 USD']]]))], 200, 'unrecognized'],
        ];
        foreach ($cases as [$body, $status, $outcome]) {
            $response = $this->httpRequest(self::READ.'?lang=en', $body)->assertStatus($status)->assertJsonPath('status', $outcome);
            $this->assertSame([], $response->json('fields') ?? [], $outcome);
            $this->assertNotSame('', $response->json('message'), $outcome);
        }
        $this->assertSame(__('reservation_ticket.file_type', [], 'en'), $this->httpRequest(self::READ.'?lang=en', $cases[1][0])->json('message'));
        $this->assertSame($before, $this->writes());
    }

    public function test_only_reservations_ticket_creators_may_read_and_the_read_is_post_only(): void
    {
        $this->signIn('employee', 'VISA');
        $this->httpRequest(self::READ.'?lang=en', ['pdf' => $this->file(TicketPdfFixtures::simple(TicketPdfFixtures::template(4)))])->assertForbidden()
            ->assertJsonMissingPath('fields');
        $this->httpRequest(self::READ.'?lang=en')->assertStatus(405);
        $this->httpRequest('/staff/logout', []);
        // Logout rotates the CSRF token, so the framework may refuse first (419); either way the file is never read.
        $signedOut = $this->httpRequest(self::READ.'?lang=en', ['pdf' => $this->file(TicketPdfFixtures::simple(TicketPdfFixtures::template(4)))]);
        $this->assertContains($signedOut->getStatusCode(), [401, 419]);
        $this->assertStringNotContainsString('ZQ-4KXQZT', (string) $signedOut->getContent());
    }

    public function test_booking_reference_is_optional_saved_and_found_by_exact_search_only_within_the_employee_scope(): void
    {
        $this->signIn();
        // Two tickets may share a booking reference; a third ticket has none, like every ticket saved before the field.
        foreach ([[], ['pnr' => 'CD34EF'], ['pnr' => 'EF56GH', 'booking_reference' => '']] as $overrides) {
            $this->httpRequest('/staff/reservations/tickets?lang=en', $this->fields($overrides))->assertStatus(303);
        }
        $tickets = $this->database->table('air_tickets')->orderBy('id')->get(['id', 'public_id', 'pnr', 'booking_reference']);
        $this->assertSame([['ZQ-4KXQZT', '731905'], ['CD34EF', '731905'], ['EF56GH', null]], $tickets->map(fn (object $t): array => [$t->pnr, $t->booking_reference])->all());
        $record = json_decode($this->database->table('finance_notifications')->where('air_ticket_id', $tickets[0]->id)->value('payload_snapshot'), true);
        $this->assertSame(['ZQ-4KXQZT', '731905'], [$record['record']['pnr'], $record['record']['booking_reference']]);

        $this->httpRequest('/staff/reservations/tickets/'.$tickets[0]->public_id.'?lang=en')->assertOk()->assertSee('731905')->assertSee(__('reservation_ticket_ui.fields.booking_reference', [], 'en'));
        $found = $this->httpRequest('/staff/reservations/tickets?lang=en&q=731905')->assertOk()->getContent();
        $this->assertStringContainsString($tickets[0]->public_id, $found);
        $this->assertStringContainsString($tickets[1]->public_id, $found);
        $this->assertStringNotContainsString($tickets[2]->public_id, $found);
        // The PNR search is unchanged and never matches the booking reference column by accident.
        $this->assertStringNotContainsString($tickets[1]->public_id, $this->httpRequest('/staff/reservations/tickets?lang=en&q=ZQ-4KXQZT')->getContent());

        // Another creator's ticket with the same reference stays outside the employee's scope, and nothing opens corrections.
        $other = $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id');
        $this->database->table('air_tickets')->where('id', $tickets[1]->id)->update(['creator_user_id' => $other]);
        $this->assertStringNotContainsString($tickets[1]->public_id, $this->httpRequest('/staff/reservations/tickets?lang=en&q=731905')->getContent());
        $this->httpRequest('/staff/reservations/tickets/corrections?lang=en&q=731905')->assertForbidden();
        $this->httpRequest('/staff/reservations/tickets/'.$tickets[0]->public_id.'/correct?lang=en')->assertForbidden();
    }

    public function test_head_finds_department_tickets_by_booking_reference_and_corrects_it_through_a_revision(): void
    {
        $this->signIn('department_head');
        $this->httpRequest('/staff/reservations/tickets?lang=en', $this->fields(['booking_reference' => '']))->assertStatus(303);
        $ticket = $this->database->table('air_tickets')->sole();
        $other = $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id');
        $this->database->table('air_tickets')->where('id', $ticket->id)->update(['creator_user_id' => $other]);

        $html = $this->httpRequest('/staff/reservations/tickets/'.$ticket->public_id.'/correct?lang=en')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="booking_reference" value=""/', $html);
        $this->assertStringNotContainsString('data-ticket-pdf', $html);
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([0-9a-f]{32})"/', $html, $key));
        $fields = $this->fields(['idempotency_key' => $key[1], 'expected_version' => '1', 'reason' => 'Booking reference added', 'booking_reference' => 'BK-7781']);
        unset($fields['attachments']);
        $this->httpRequest('/staff/reservations/tickets/'.$ticket->public_id.'/correct?lang=en', $fields)->assertStatus(303);

        $revision = $this->database->table('reservation_revisions')->sole();
        $this->assertSame(['booking_reference'], json_decode($revision->changed_fields, true));
        $this->assertSame([null, 'BK-7781'], [json_decode($revision->before_snapshot, true)['booking_reference'], json_decode($revision->after_snapshot, true)['booking_reference']]);
        $notice = json_decode($this->database->table('finance_notifications')->where('record_version', 2)->value('payload_snapshot'), true);
        $this->assertSame(['booking_reference' => ['before' => null, 'after' => 'BK-7781']], $notice['changes']);

        foreach (['/staff/reservations/tickets?lang=en&q=BK-7781', '/staff/reservations/tickets/corrections?lang=en&q=BK-7781'] as $url) {
            $this->assertStringContainsString($ticket->public_id, $this->httpRequest($url)->assertOk()->getContent(), $url);
        }
        $this->assertStringNotContainsString($ticket->public_id, $this->httpRequest('/staff/reservations/tickets?lang=en&q=731905')->getContent());
    }
}
