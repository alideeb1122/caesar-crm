<?php

namespace Tests\Feature;

use App\Identity\StaffActivation;
use App\Identity\StaffFirstLogin;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Reservations\ReservationReport;
use App\Reservations\ReservationReportPdf;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Support\GroundTestCase;

/**
 * S18-RES-REPORTS A on real MariaDB: the read-only tickets and ground report. Ticket, revision and ground rows are fixtures
 * with fixed UTC creation times so Damascus month boundaries can be checked exactly; nothing in the report writes.
 */
class ReservationReportTest extends GroundTestCase
{
    private const EXTRA = ['reservation_revisions', 'air_tickets'];

    private int $keys = 0;

    private int $numbers = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::EXTRA as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->creator('department_head');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            foreach (self::EXTRA as $table) {
                $this->database->table($table)->delete();
            }
        }
        parent::tearDown();
    }

    private function command(): int
    {
        return (int) $this->database->table('command_attempts')->insertGetId([
            'actor_user_id' => $this->staff['id'], 'command_type' => 'test.report', 'scope_key' => 'report',
            'idempotency_key' => 'report-key-'.str_pad((string) ++$this->keys, 8, '0', STR_PAD_LEFT), 'payload_hash' => str_repeat('a', 64),
            'state' => 'completed', 'result_kind' => 'test', 'result_id' => 1, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'completed_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function ticket(string $createdAt, array $values = []): string
    {
        $publicId = 'TKT-2026-'.str_pad((string) ++$this->numbers, 6, '0', STR_PAD_LEFT);
        $this->database->table('air_tickets')->insert(array_replace([
            'public_id' => $publicId, 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'operation_type' => 'issued',
            'payment_status' => 'cash_payment', 'cash_location' => 'syria', 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'زبون',
            'passenger_name' => 'مسافر', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد النقل', 'pnr' => 'AB12CD', 'flight_at_utc' => '2026-12-15 10:00:00',
            'currency' => 'USD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only', 'total_sale_amount' => '100',
            'total_cost_amount' => '80', 'refund_to_customer' => '0', 'refund_from_supplier' => '0', 'notes' => null, 'version' => 1,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ], $values));

        return $publicId;
    }

    private function refund(string $createdAt, string $to, string $from, array $values = []): string
    {
        return $this->ticket($createdAt, ['operation_type' => 'partial_refund', 'total_sale_amount' => '0', 'total_cost_amount' => '0',
            'refund_to_customer' => $to, 'refund_from_supplier' => $from] + $values);
    }

    /** A later authorized correction: the row holds the corrected values, the revision the before/after. */
    private function correct(string $publicId, array $after, string $at): void
    {
        $ticket = $this->database->table('air_tickets')->where('public_id', $publicId)->sole();
        $this->database->table('air_tickets')->where('id', $ticket->id)->update($after + ['version' => $ticket->version + 1]);
        $this->database->table('reservation_revisions')->insert([
            'air_ticket_id' => $ticket->id, 'command_id' => $this->command(), 'from_version' => $ticket->version, 'to_version' => $ticket->version + 1,
            'before_snapshot' => json_encode(['total_sale_amount' => $ticket->total_sale_amount]), 'after_snapshot' => json_encode($after),
            'changed_fields' => json_encode(array_keys($after)), 'reason' => 'تصحيح', 'actor_user_id' => $this->staff['id'], 'created_at' => $at,
        ]);
    }

    private function ground(string $createdAt, array $values = []): string
    {
        $publicId = 'GRD-2026-'.str_pad((string) ++$this->numbers, 6, '0', STR_PAD_LEFT);
        $this->database->table('ground_transport_orders')->insert(array_replace([
            'public_id' => $publicId, 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'payment_status' => 'cash_payment',
            'cash_location' => 'erbil', 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'زبون', 'passenger_name' => 'مسافر',
            'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد النقل', 'origin_location' => 'Erbil', 'destination_location' => 'Duhok',
            'trip_at_utc' => '2026-12-20 10:00:00', 'reminder_offset_hours' => 24, 'currency' => 'USD', 'total_sale_amount' => '150', 'total_cost_amount' => '120.5',
            'notes' => null, 'version' => 1, 'creation_command_id' => $this->command(), 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ], $values));

        return $publicId;
    }

    private function member(string $role): array
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'عضو', 'display_name_en' => 'Member', 'recovery_email' => $role.'-report@example.test',
            'department_id' => $this->staff['department'], 'role' => $role, 'preferred_locale' => 'ar',
        ]);
        $id = (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
        $session = $this->store();
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], $handoff['temporary_password']);
        app(StaffFirstLogin::class)->changePassword($session, $handoff['temporary_password'], self::PASSWORD);
        $this->database->table('users')->where('id', $id)->update(['recovery_email_verified_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        app(StaffFirstLogin::class)->start($session, $handoff['account_code'], self::PASSWORD);
        app(StaffActivation::class)->activate($session);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($session, $handoff['account_code'], self::PASSWORD, $this->device()));

        return ['id' => $id, 'session' => $session, 'account_code' => $handoff['account_code']];
    }

    private function headReport(array $query): array
    {
        return app(ReservationReport::class)->forHead($this->staffSession, ReservationReport::filters($query, 'head'));
    }

    private function ownerReport(array $query): array
    {
        return app(ReservationReport::class)->forOwner($this->session, ReservationReport::filters($query, 'owner'));
    }

    private function ids($paginator): array
    {
        return array_column($paginator->items(), 'public_id');
    }

    private function staffHttp(string $accountCode): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $accountCode, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    public function test_period_is_the_damascus_creation_date_not_the_travel_date(): void
    {
        // Damascus is UTC+3: 2026-10-31 21:00 UTC is 2026-11-01 00:00 local.
        $before = $this->ticket('2026-10-31 20:59:59.999999', ['flight_at_utc' => '2026-11-10 10:00:00']);
        $first = $this->ticket('2026-10-31 21:00:00.000000');
        $last = $this->ticket('2026-11-30 20:59:59.999999');
        $after = $this->ticket('2026-11-30 21:00:00.000000');
        $groundIn = $this->ground('2026-10-31 21:00:00.000000');
        $groundOut = $this->ground('2026-10-31 20:59:59.999999');

        $november = $this->headReport(['month' => '2026-11']);
        $this->assertSame([$last, $first], $this->ids($november['tickets']));
        $this->assertSame([$groundIn], $this->ids($november['ground']));
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-30'], array_intersect_key($november['period'], ['from' => 1, 'to' => 1]));
        $this->assertSame([$before], $this->ids($this->headReport(['month' => '2026-10'])['tickets']));
        $this->assertSame([$groundOut], $this->ids($this->headReport(['month' => '2026-10'])['ground']));
        $this->assertSame([$after], $this->ids($this->headReport(['month' => '2026-12'])['tickets']));
        $this->assertSame([$last], $this->ids($this->headReport(['from' => '2026-11-30', 'to' => '2026-11-30'])['tickets']));

        $invalid = ReservationReport::filters(['from' => '2026-11-30', 'to' => '2026-11-01'], 'head');
        $this->assertSame([true, '', ['range']], [$invalid['invalid'], $invalid['from'], $invalid['ignored']]);
        $this->assertSame(['department'], ReservationReport::filters(['department' => '5'], 'head')['ignored']);
        // No length cap: a period longer than a year still returns every matching row.
        $long = $this->headReport(['from' => '2025-01-01', 'to' => '2026-12-31']);
        $this->assertSame([], ReservationReport::filters(['from' => '2025-01-01', 'to' => '2026-12-31'], 'head')['ignored']);
        $this->assertSame([4, 2], [$long['tickets']->total(), $long['ground']->total()]);
    }

    public function test_corrected_ticket_shows_current_values_with_badge_and_latest_correction_time(): void
    {
        $plain = $this->ticket('2026-11-02 08:00:00.000000');
        $corrected = $this->ticket('2026-11-03 08:00:00.000000');
        $this->correct($corrected, ['total_sale_amount' => '130.000'], '2026-11-04 09:00:00.000000');
        $this->correct($corrected, ['total_cost_amount' => '90.000'], '2026-11-05 10:30:00.000000');

        $report = $this->headReport(['month' => '2026-11']);
        [$row, $other] = $report['tickets']->items();
        $this->assertSame([$corrected, $plain], [$row->public_id, $other->public_id]);
        $this->assertSame(['130.000', '90.000', '40.000', 2, '2026-11-05 10:30:00.000000'],
            [$row->total_sale_amount, $row->total_cost_amount, $row->result_amount, (int) $row->corrections, $row->corrected_at]);
        $this->assertSame([0, null], [(int) $other->corrections, $other->corrected_at]);
        $this->assertSame(['records' => 2, 'sale' => '230.000', 'cost' => '170.000', 'profit' => '60.000', 'corrected' => 1],
            array_intersect_key($report['ticket_totals']['USD'], array_flip(['records', 'corrected', 'sale', 'cost', 'profit'])));

        $this->staffHttp($this->staff['account_code']);
        $page = $this->httpRequest('/staff/reservations/report?lang=en&month=2026-11')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee(__('reservation_report.corrected', [], 'en'))->assertSee('2026-11-05 13:30')->assertSee('130.000 USD');
        $this->assertSame(1, substr_count($page->getContent(), 'data-corrected-badge'));
    }

    public function test_currencies_and_refunds_are_never_combined_and_ground_stays_separate(): void
    {
        $this->ticket('2026-11-02 08:00:00.000000');
        $this->refund('2026-11-02 09:00:00.000000', '50', '60');
        $this->ticket('2026-11-02 10:00:00.000000', ['currency' => 'AED', 'total_sale_amount' => '200', 'total_cost_amount' => '250']);
        $this->ground('2026-11-02 11:00:00.000000');
        $this->ground('2026-11-02 12:00:00.000000', ['currency' => 'IQD', 'total_sale_amount' => '1000', 'total_cost_amount' => '400']);

        $report = $this->headReport(['month' => '2026-11']);
        $this->assertSame(['AED', 'USD'], array_keys($report['ticket_totals']));
        $this->assertSame(['records' => 2, 'ordinary' => 1, 'refunds' => 1, 'sale' => '100.000', 'cost' => '80.000', 'profit' => '20.000',
            'refund_to' => '50.000', 'refund_from' => '60.000', 'refund_result' => '10.000', 'corrected' => 0], $report['ticket_totals']['USD']);
        $this->assertSame(['-50.000', 0], [$report['ticket_totals']['AED']['profit'], $report['ticket_totals']['AED']['refunds']]);
        $this->assertSame(['records' => 1, 'sale' => '150.000', 'cost' => '120.500', 'result' => '29.500'], $report['ground_totals']['USD']);
        $this->assertSame('600.000', $report['ground_totals']['IQD']['result']);

        $aed = $this->headReport(['month' => '2026-11', 'currency' => 'AED']);
        $this->assertSame(['AED'], array_keys($aed['ticket_totals']));
        $this->assertSame([], $aed['ground_totals']);
        $refunds = $this->headReport(['month' => '2026-11', 'operation' => 'partial_refund']);
        $this->assertSame(1, $refunds['tickets']->total());
        $this->assertSame(2, $refunds['ground']->total(), 'The ticket operation filter does not touch ground.');
    }

    public function test_totals_and_counts_cover_every_matching_row_not_the_page(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->ticket(sprintf('2026-11-02 08:%02d:00.000000', $i));
        }
        $first = $this->headReport(['month' => '2026-11', 'per_page' => '10']);
        $this->assertSame([11, 2, 10], [$first['tickets']->total(), $first['tickets']->lastPage(), count($first['tickets']->items())]);
        $this->assertSame(['records' => 11, 'sale' => '1100.000'], array_intersect_key($first['ticket_totals']['USD'], ['records' => 1, 'sale' => 1]));
        $second = $this->headReport(['month' => '2026-11', 'per_page' => '10', 'tickets_page' => '2']);
        $this->assertCount(1, $second['tickets']->items());
        $this->assertTrue(ReservationReport::filters(['per_page' => '500'], 'head')['invalid']);
    }

    public function test_head_reads_own_department_owner_reads_company_and_employees_or_other_departments_are_refused(): void
    {
        $own = $this->ticket('2026-11-02 08:00:00.000000');
        $elsewhere = app(Departments::class)->createForOwner($this->session, ['code' => 'RES_EAST', 'name_ar' => 'حجوزات الشرق', 'name_en' => 'East reservations', 'display_order' => 2]);
        $other = $this->ticket('2026-11-02 09:00:00.000000', ['department_id' => $elsewhere]);
        $otherGround = $this->ground('2026-11-02 09:00:00.000000', ['department_id' => $elsewhere]);

        $this->assertSame([$own], $this->ids($this->headReport(['month' => '2026-11'])['tickets']));
        $this->assertSame([], $this->ids($this->headReport(['month' => '2026-11'])['ground']));
        $company = $this->ownerReport(['month' => '2026-11']);
        $this->assertSame([$other, $own], $this->ids($company['tickets']));
        $this->assertSame([$otherGround], $this->ids($company['ground']));
        $this->assertSame(2, $company['departments']->count());
        $this->assertSame([$other], $this->ids($this->ownerReport(['month' => '2026-11', 'department' => (string) $elsewhere])['tickets']));

        $employee = $this->member('employee');
        try {
            app(ReservationReport::class)->forHead($employee['session'], ReservationReport::filters([], 'head'));
            $this->fail('An employee has no report.');
        } catch (AuthorizationException) {
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA']);
        $this->expectException(AuthorizationException::class);
        $this->headReport([]);
    }

    public function test_employee_http_is_refused_and_has_no_menu_link(): void
    {
        $employee = $this->member('employee');
        $this->staffHttp($employee['account_code']);
        $this->httpRequest('/staff/reservations/report?lang=ar')->assertStatus(403)->assertSee(__('reservation_report.forbidden_title', [], 'ar'));
        $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertOk()->assertDontSee(route('staff.reservation-report.index', ['lang' => 'ar']));
    }

    public function test_head_http_page_and_menu_link_in_both_languages(): void
    {
        $this->staffHttp($this->staff['account_code']);
        $this->httpRequest('/staff/reservations/tickets?lang=ar')->assertOk()->assertSee(route('staff.reservation-report.index', ['lang' => 'ar']));
        $this->httpRequest('/staff/reservations/report?lang=ar')->assertOk()->assertSee(__('reservation_report.title', [], 'ar'))
            ->assertSee(__('reservation_report.time_note', [], 'ar'))->assertDontSee('data-report-ignored', false);
        // An ignored value is named on the page with the period actually applied; it is never silently replaced.
        $this->httpRequest('/staff/reservations/report?lang=en&month=2026-11&currency=EUR&from=2026-11-09')->assertOk()
            ->assertSee('data-report-ignored="range currency"', false)->assertSee(__('reservation_report.ignored.currency', [], 'en'))
            ->assertSee(__('reservation_report.ignored.range', [], 'en'))->assertSee(__('reservation_report.period', ['from' => '2026-11-01', 'to' => '2026-11-30'], 'en'));
        $this->httpRequest('/staff/reservations/report?lang=en')->assertOk()->assertSee(__('reservation_report.title', [], 'en'))
            ->assertSee(__('reservation_report.empty_tickets', [], 'en'))->assertSee(__('reservation_report.empty_ground', [], 'en'));
    }

    public function test_owner_http_page_renders_both_sections_read_only(): void
    {
        $ticket = $this->ticket('2026-11-02 08:00:00.000000');
        $order = $this->ground('2026-11-02 09:00:00.000000');
        $this->signInHttp();
        $response = $this->httpRequest('/owner/reservations/report?lang=en&month=2026-11')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee($ticket)->assertSee($order)->assertSee(__('reservation_report.tickets_title', [], 'en'))->assertSee(__('reservation_report.ground_title', [], 'en'));
        $this->assertStringNotContainsString('method="post" action="'.route('owner.reservation-report.index'), $response->getContent());
        $this->httpRequest('/owner/reservations/report?lang=ar&month=2026-11')->assertOk()->assertSee(__('reservation_report.title', [], 'ar'));
    }

    /** Every row an export consumer receives, by section, plus the export's totals and scope. */
    private function exported(string $reader, array $query, $session = null): array
    {
        $filters = ReservationReport::filters($query, $reader);
        $consume = fn (array $export): array => ['tickets' => $export['tickets']->pluck('public_id')->all(), 'ground' => $export['ground']->pluck('public_id')->all(),
            'ticket_totals' => $export['ticket_totals'], 'ground_totals' => $export['ground_totals'], 'scope' => $export['scope']];

        return $reader === 'head'
            ? app(ReservationReport::class)->exportForHead($session ?? $this->staffSession, $filters, $consume)
            : app(ReservationReport::class)->exportForOwner($this->session, $filters, $consume);
    }

    /** CSV data lines after the BOM and header. */
    private function csvRows(TestResponse $response): array
    {
        // The CSV is a private temporary file sent once and then deleted; nothing is read from the database while sending.
        $file = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $file);
        $path = $file->getFile()->getPathname();
        $this->assertStringStartsWith(storage_path('app/private/reservation-report-export'), $path);
        ob_start();
        $file->sendContent();
        $csv = (string) ob_get_clean();
        $this->assertFileDoesNotExist($path);
        $this->assertStringStartsWith("\u{FEFF}", $csv);

        return array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), array_slice(explode("\r\n", rtrim(substr($csv, 3), "\r\n")), 1));
    }

    public function test_export_source_is_the_page_read_unpaged_with_the_same_filters_totals_and_scope(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->ticket(sprintf('2026-11-02 08:%02d:00.000000', $i));
        }
        $corrected = $this->ticket('2026-11-03 08:00:00.000000');
        $this->correct($corrected, ['total_sale_amount' => '130.000'], '2026-11-04 09:00:00.000000');
        $aed = $this->ticket('2026-11-03 09:00:00.000000', ['currency' => 'AED', 'total_sale_amount' => '200', 'total_cost_amount' => '250']);
        $this->ticket('2026-10-31 20:59:59.999999');
        $order = $this->ground('2026-11-02 11:00:00.000000');
        $elsewhere = app(Departments::class)->createForOwner($this->session, ['code' => 'RES_EAST', 'name_ar' => 'حجوزات الشرق', 'name_en' => 'East reservations', 'display_order' => 2]);
        $other = $this->ticket('2026-11-02 09:30:00.000000', ['department_id' => $elsewhere]);

        $query = ['month' => '2026-11', 'per_page' => '10', 'tickets_page' => '2'];
        $page = $this->headReport($query);
        $export = $this->exported('head', $query);
        $this->assertSame(13, count($export['tickets']), 'Pagination never limits an export.');
        $this->assertSame([$aed, $corrected], array_slice($export['tickets'], 0, 2), 'The page order, newest first.');
        $this->assertNotContains($other, $export['tickets']);
        $this->assertSame([$order], $export['ground']);
        $this->assertSame($page['ticket_totals'], $export['ticket_totals']);
        $this->assertSame($page['ground_totals'], $export['ground_totals']);
        $this->assertSame((int) $this->staff['department'], (int) $export['scope']->id);

        $filtered = $this->exported('head', ['month' => '2026-11', 'currency' => 'AED']);
        $this->assertSame([[$aed], [], ['AED']], [$filtered['tickets'], $filtered['ground'], array_keys($filtered['ticket_totals'])]);
        $this->assertSame([$corrected], $this->exported('head', ['month' => '2026-11', 'q' => substr($corrected, -6)])['tickets']);

        $company = $this->exported('owner', ['month' => '2026-11']);
        $this->assertContains($other, $company['tickets']);
        $this->assertSame([14, null], [count($company['tickets']), $company['scope']]);
        $east = $this->exported('owner', ['month' => '2026-11', 'department' => (string) $elsewhere]);
        $this->assertSame([[$other], 'East reservations'], [$east['tickets'], $east['scope']->name_en]);

        $employee = $this->member('employee');
        $this->expectException(AuthorizationException::class);
        $this->exported('head', [], $employee['session']);
    }

    public function test_head_csv_downloads_hold_every_row_with_corrected_values_mixed_currencies_and_literal_text(): void
    {
        $plain = $this->ticket('2026-11-02 08:00:00.000000', ['customer_name' => '=HYPERLINK("http://evil.test","x")', 'pnr' => '000123']);
        $corrected = $this->ticket('2026-11-03 08:00:00.000000');
        $this->correct($corrected, ['total_sale_amount' => '130.000'], '2026-11-04 09:00:00.000000');
        $refund = $this->refund('2026-11-03 09:00:00.000000', '50', '60');
        $aed = $this->ticket('2026-11-03 10:00:00.000000', ['currency' => 'AED', 'total_sale_amount' => '200.125', 'total_cost_amount' => '250']);
        $order = $this->ground('2026-11-02 11:00:00.000000', ['currency' => 'IQD', 'total_sale_amount' => '1000', 'total_cost_amount' => '400']);

        $this->staffHttp($this->staff['account_code']);
        $this->httpRequest('/staff/reservations/report?lang=en&month=2026-11&per_page=10')->assertOk()
            ->assertSee(route('staff.reservation-report.export', ['format' => 'tickets-csv', 'lang' => 'en', 'month' => '2026-11', 'per_page' => 10]))
            ->assertDontSee('data-pdf-limit', false);
        $response = $this->httpRequest('/staff/reservations/report/export/tickets-csv?lang=en&month=2026-11&per_page=10&tickets_page=2')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="reservation-report-tickets-2026-11-01-2026-11-30.csv"');
        $rows = $this->csvRows($response);
        $this->assertSame([$aed, $refund, $corrected, $plain], array_column($rows, 0));
        $this->assertSame(['AED', '200.125', '250.000', '-49.875'], [$rows[0][9], $rows[0][10], $rows[0][11], $rows[0][14]]);
        $this->assertSame(['USD', '', '', '50.000', '60.000', '10.000'], [$rows[1][9], ...array_slice($rows[1], 10, 5)]);
        $this->assertSame(['130.000', '80.000', '50.000', 'Corrected', '1', '2026-11-04 12:00'], [$rows[2][10], $rows[2][11], $rows[2][14], ...array_slice($rows[2], 15)]);
        $this->assertSame(["'=HYPERLINK(\"http://evil.test\",\"x\")", '000123', '', '0'], [$rows[3][5], $rows[3][7], $rows[3][15], $rows[3][16]]);

        $ground = $this->csvRows($this->httpRequest('/staff/reservations/report/export/ground-csv?lang=ar&month=2026-11')->assertOk());
        $this->assertSame([[$order, 'IQD', '1000.000', '400.000', '600.000']], array_map(fn (array $row): array => [$row[0], ...array_slice($row, 9)], $ground));

        // A true no-result period is a header-only file, not the default month.
        $this->assertSame([], $this->csvRows($this->httpRequest('/staff/reservations/report/export/tickets-csv?lang=en&month=2025-01')->assertOk()));
        // An unusable filter is never exported as the defaults; an unknown format does not exist.
        $this->httpRequest('/staff/reservations/report/export/tickets-csv?lang=en&month=2026-11&currency=EUR')
            ->assertRedirect(route('staff.reservation-report.index', ['lang' => 'en', 'month' => '2026-11', 'currency' => 'EUR']));
        $this->httpRequest('/staff/reservations/report/export/xlsx?lang=en')->assertNotFound();
    }

    public function test_employee_cannot_export_or_reach_the_owner_export(): void
    {
        $this->ticket('2026-11-02 08:00:00.000000');
        $employee = $this->member('employee');
        $this->staffHttp($employee['account_code']);
        foreach (['pdf', 'tickets-csv', 'ground-csv'] as $format) {
            $response = $this->httpRequest('/staff/reservations/report/export/'.$format.'?lang=ar&month=2026-11')->assertStatus(403);
            $this->assertStringNotContainsString('TKT-2026-', $response->getContent());
        }
        $owner = $this->httpRequest('/owner/reservations/report/export/tickets-csv?lang=ar&month=2026-11');
        $this->assertNotSame(200, $owner->getStatusCode(), 'A staff session never reaches the Owner export.');
        $this->assertStringNotContainsString('TKT-2026-', (string) $owner->getContent());
    }

    public function test_owner_csv_exports_the_company_with_the_department_column(): void
    {
        $this->ticket('2026-11-02 08:00:00.000000');
        $elsewhere = app(Departments::class)->createForOwner($this->session, ['code' => 'RES_EAST', 'name_ar' => 'حجوزات الشرق', 'name_en' => 'East reservations', 'display_order' => 2]);
        $other = $this->ticket('2026-11-02 09:00:00.000000', ['department_id' => $elsewhere]);
        $this->signInHttp();
        $rows = $this->csvRows($this->httpRequest('/owner/reservations/report/export/tickets-csv?lang=en&month=2026-11')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private'));
        $this->assertSame([$other, 'East reservations'], [$rows[0][0], $rows[0][4]], 'The Owner reading several departments gets the department column.');
        $this->assertCount(2, $rows);
    }

    public function test_page_announces_a_bounded_pdf_when_a_section_has_more_rows_than_the_pdf_lists(): void
    {
        $rows = [];
        for ($i = 0; $i <= ReservationReportPdf::MAX_ROWS; $i++) {
            $rows[] = $this->ticket(sprintf('2026-11-02 %02d:%02d:%02d.000000', intdiv($i, 3600) % 24, intdiv($i, 60) % 60, $i % 60));
        }
        $matched = ReservationReportPdf::MAX_ROWS + 1;
        $this->signInHttp();
        $this->httpRequest('/owner/reservations/report?lang=en&month=2026-11')->assertOk()->assertSee('data-pdf-limit="tickets"', false)
            ->assertDontSee('data-pdf-limit="ground"', false)
            ->assertSee(__('reservation_report.pdf_omitted', ['section' => __('reservation_report.tickets_title', [], 'en'), 'matched' => $matched,
                'exported' => ReservationReportPdf::MAX_ROWS, 'omitted' => 1], 'en'));
        $this->httpRequest('/owner/reservations/report?lang=ar&month=2026-11')->assertOk()
            ->assertSee(__('reservation_report.pdf_omitted', ['section' => __('reservation_report.tickets_title', [], 'ar'), 'matched' => $matched,
                'exported' => ReservationReportPdf::MAX_ROWS, 'omitted' => 1], 'ar'));
        // The CSV is never bounded.
        $this->assertCount($matched, $this->csvRows($this->httpRequest('/owner/reservations/report/export/tickets-csv?lang=en&month=2026-11')->assertOk()));
    }

    #[RequiresPhpExtension('gd')]
    #[RequiresFunction('imagecreatefromwebp')]
    public function test_pdf_downloads_for_head_and_owner_including_bounded_and_empty_selections(): void
    {
        $this->ticket('2026-11-02 08:00:00.000000');
        $this->ticket('2026-11-02 09:00:00.000000', ['currency' => 'AED']);
        $this->ticket('2026-11-02 10:00:00.000000');
        $this->ground('2026-11-02 11:00:00.000000');
        $this->staffHttp($this->staff['account_code']);
        foreach (['ar', 'en'] as $locale) {
            $response = $this->httpRequest('/staff/reservations/report/export/pdf?lang='.$locale.'&month=2026-11')->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('Content-Disposition', 'attachment; filename="reservation-report-all-2026-11-01-2026-11-30.pdf"');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
        $this->assertStringStartsWith('%PDF-', $this->httpRequest('/staff/reservations/report/export/pdf?lang=ar&month=2025-01')->assertOk()->getContent());
    }

    #[RequiresPhpExtension('gd')]
    #[RequiresFunction('imagecreatefromwebp')]
    public function test_owner_bounded_pdf_download(): void
    {
        $this->ticket('2026-11-02 08:00:00.000000');
        $this->ticket('2026-11-02 09:00:00.000000');
        $this->app->instance(ReservationReportPdf::class, new ReservationReportPdf(1));
        $this->signInHttp();
        $this->assertStringStartsWith('%PDF-', $this->httpRequest('/owner/reservations/report/export/pdf?lang=en&month=2026-11')->assertOk()->getContent());
    }
}
