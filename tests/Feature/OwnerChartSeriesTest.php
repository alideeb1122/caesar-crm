<?php

namespace Tests\Feature;

use App\Dashboards\ExecutiveSummary;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffSetupTestCase;

/** OWN-VUEXY-LIVE P1 on MariaDB: Owner-only daily created_at counts on Damascus days, beside the unchanged summary cohorts. */
class OwnerChartSeriesTest extends StaffSetupTestCase
{
    private const TABLES = ['ground_transport_orders', 'air_tickets', 'command_attempts', 'reservation_suppliers', 'visa_requests'];

    /** 2026-09-30 21:10 UTC = 2026-10-01 00:10 Damascus (UTC+3). */
    private const NOW = 1790802600;

    private int $supplier;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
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
        }
        parent::tearDown();
    }

    /** An active RESERVATIONS head signed in through the real staff login, beside the Owner's own session. */
    private function signInHead(): void
    {
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل القسم']);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد', 'name_en' => 'Supplier', 'normalized_name' => 'مورد-charts',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->clock(self::NOW);
    }

    private function otherDepartment(): int
    {
        return (int) app(Departments::class)->createForOwner($this->session, ['code' => 'VISA', 'name_ar' => 'آخر', 'name_en' => 'Other', 'display_order' => 2]);
    }

    private function ticket(string $operation, string $created, ?int $department = null, string $currency = 'USD'): int
    {
        $number = ++$this->sequence;
        $refund = $operation !== 'issued';

        return (int) $this->database->table('air_tickets')->insertGetId([
            'public_id' => 'TKT-CHT-'.$number, 'creator_user_id' => $this->staff['id'], 'department_id' => $department ?? $this->staff['department'], 'operation_type' => $operation,
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل',
            'passenger_name' => 'مسافر', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'CH'.$number, 'flight_at_utc' => '2026-12-01 10:00:00',
            'currency' => $currency, 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only',
            'total_sale_amount' => $refund ? '0.000' : '10.000', 'total_cost_amount' => $refund ? '0.000' : '8.000',
            'refund_to_customer' => $refund ? '5.000' : '0.000', 'refund_from_supplier' => $refund ? '4.000' : '0.000', 'notes' => null, 'version' => 1,
            'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    private function ground(string $created): void
    {
        $number = ++$this->sequence;
        $command = $this->database->table('command_attempts')->insertGetId([
            'actor_user_id' => $this->staff['id'], 'command_type' => 'ground_transport.create', 'scope_key' => 'new', 'idempotency_key' => 'charts-ground-'.str_pad((string) $number, 8, '0', STR_PAD_LEFT),
            'payload_hash' => hash('sha256', 'charts'.$number), 'state' => 'processing', 'result_kind' => null, 'result_id' => null, 'created_at' => $created, 'completed_at' => null,
        ]);
        $this->database->table('ground_transport_orders')->insert([
            'public_id' => 'GRD-2026-'.str_pad((string) (700000 + $number), 6, '0', STR_PAD_LEFT), 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل',
            'passenger_name' => 'مسافر', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد', 'origin_location' => 'دمشق', 'destination_location' => 'بيروت',
            'trip_at_utc' => '2026-12-01 10:00:00', 'reminder_offset_hours' => 12, 'currency' => 'AED', 'total_sale_amount' => '1.000', 'total_cost_amount' => '1.000',
            'notes' => null, 'version' => 1, 'creation_command_id' => $command, 'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    private function visa(string $status, string $created, int $department): void
    {
        $number = ++$this->sequence;
        $this->database->table('visa_requests')->insert([
            'public_id' => 'VIS-'.str_pad((string) (700000 + $number), 6, '0', STR_PAD_LEFT), 'creator_user_id' => $this->staff['id'],
            'department_id' => $department, 'request_mode' => 'other', 'requires_transport_route_snapshot' => 0,
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل', 'phone' => null,
            'submission_date' => '2026-10-01', 'status' => $status, 'preparation_status' => 'ready', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '1.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1, 'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    /** @param array<string, int> $counts every inclusive day from $from for $days days, zero unless given */
    private function days(string $from, int $days, array $counts = []): array
    {
        $points = [];
        for ($index = 0; $index < $days; $index++) {
            $date = date('Y-m-d', strtotime($from.' +'.$index.' days UTC'));
            $points[] = ['date' => $date, 'count' => $counts[$date] ?? 0];
        }

        return $points;
    }

    private function sum(array $points): int
    {
        return array_sum(array_column($points, 'count'));
    }

    public function test_week_series_count_damascus_days_with_zero_days_and_the_comparison_run(): void
    {
        $this->signInHead();
        $visa = $this->otherDepartment();
        // Damascus day edges: 21:00 UTC opens the next local day; the comparison run starts 2026-09-17 21:00 UTC.
        $this->ticket('issued', '2026-09-30 21:00:00.000000');
        $this->ticket('issued', '2026-09-30 20:59:59.999999');
        $this->ticket('issued', '2026-09-17 21:00:00.000000');
        $this->ticket('issued', '2026-09-17 20:59:59.999999');
        $this->ticket('issued', '2026-10-01 21:00:00.000000');
        // A later correction moves updated_at and version, never the creation day, and is one record.
        $corrected = $this->ticket('issued', '2026-09-27 09:00:00');
        $this->database->table('air_tickets')->where('id', $corrected)->update(['version' => 3, 'updated_at' => '2026-09-30 22:00:00']);
        $this->ticket('full_refund', '2026-09-27 09:00:00');
        $this->ticket('partial_refund', '2026-09-20 09:00:00');
        $this->ticket('issued', '2026-09-27 09:00:00', $visa);
        $this->ground('2026-09-24 12:00:00');
        $this->ground('2026-09-24 21:00:00');
        $this->visa('submitted', '2026-09-30 21:00:00', $visa);
        $this->visa('issued', '2026-09-22 09:00:00', $visa);

        $all = app(ExecutiveSummary::class)->forOwner($this->session, ['period' => 'week']);

        $this->assertSame(['basis', 'timezone', 'series', 'financial'], array_keys($all['charts']));
        $this->assertSame(['created_at', 'Asia/Damascus'], [$all['charts']['basis'], $all['charts']['timezone']]);
        $series = $all['charts']['series'];
        $financial = $all['charts']['financial'];
        $this->assertSame('tickets', $financial['module']);
        $this->assertSame(['USD'], array_keys($financial['by_currency']));
        $this->assertSame(['2026-09-25' => '0.000', '2026-09-26' => '0.000', '2026-09-27' => '4.000',
            '2026-09-28' => '0.000', '2026-09-29' => '0.000', '2026-09-30' => '2.000', '2026-10-01' => '2.000'],
            array_column($financial['by_currency']['USD']['current'], 'result', 'date'));
        $this->assertSame(['visa', 'tickets', 'ground'], array_keys($series));
        $this->assertSame(['current' => $this->days('2026-09-25', 7, ['2026-09-27' => 2, '2026-09-30' => 1, '2026-10-01' => 1]),
            'comparison' => $this->days('2026-09-18', 7, ['2026-09-18' => 1])], $series['tickets']);
        $this->assertSame(['current' => $this->days('2026-09-25', 7, ['2026-09-25' => 1]),
            'comparison' => $this->days('2026-09-18', 7, ['2026-09-24' => 1])], $series['ground']);
        $this->assertSame(['current' => $this->days('2026-09-25', 7, ['2026-10-01' => 1]),
            'comparison' => $this->days('2026-09-18', 7, ['2026-09-22' => 1])], $series['visa']);
        // The series count exactly the summary's own cohorts: ordinary tickets, every visa status, every ground order.
        foreach (['current', 'comparison'] as $run) {
            $this->assertSame($all['tickets'][$run]['ordinary']['tickets'], $this->sum($series['tickets'][$run]));
            $this->assertSame($all['ground'][$run]['orders'], $this->sum($series['ground'][$run]));
            $this->assertSame($all['visa'][$run]['requests'], $this->sum($series['visa'][$run]));
        }

        $filtered = app(ExecutiveSummary::class)->forOwner($this->session, ['period' => 'week', 'department' => 'RESERVATIONS']);
        $this->assertSame($this->days('2026-09-25', 7, ['2026-09-27' => 1, '2026-09-30' => 1, '2026-10-01' => 1]), $filtered['charts']['series']['tickets']['current']);
        $this->assertSame(['current' => $this->days('2026-09-25', 7), 'comparison' => $this->days('2026-09-18', 7)], $filtered['charts']['series']['visa']);
        $this->assertSame('2.000', $filtered['charts']['financial']['by_currency']['USD']['current'][2]['result']);

        $today = app(ExecutiveSummary::class)->forOwner($this->session, []);
        $this->assertSame(['current' => [['date' => '2026-10-01', 'count' => 1]], 'comparison' => [['date' => '2026-09-30', 'count' => 1]]], $today['charts']['series']['tickets']);
        // OWNER-INTERFACE-REFRESH: the department cards read the current Damascus day whatever the period, with the cohorts' own
        // filters (refunds excluded); 00:10 local still belongs to the previous attendance work date (06:00 boundary).
        $entries = ['date' => '2026-10-01', 'work_date' => '2026-09-30', 'visa' => 1, 'tickets' => 1, 'ground' => 0, 'attendance_people' => 0];
        $this->assertSame($entries, $all['today']);
        $this->assertSame($entries, $today['today']);
        $this->assertSame(array_replace($entries, ['visa' => 0]), $filtered['today'], 'A department filter scopes today too.');
    }

    public function test_days_follow_the_historical_damascus_offset_changes_without_sql_timezone_tables(): void
    {
        $this->signInHead();
        // 2021-03-25 22:00 UTC: 00:00 +02 became 01:00 +03, so 2021-03-26 starts at that instant.
        $this->ticket('issued', '2021-03-25 21:59:59.999999');
        $this->ticket('issued', '2021-03-25 22:00:00.000000');
        // 2021-10-28 21:00 UTC: 00:00 +03 went back to 23:00 +02, so 2021-10-29 starts only at 22:00 UTC.
        $this->ticket('issued', '2021-10-28 21:30:00.000000');
        $this->ticket('issued', '2021-10-28 22:00:00.000000');

        $spring = app(ExecutiveSummary::class)->forOwner($this->session, ['period' => 'custom', 'from' => '2021-03-26', 'to' => '2021-03-26']);
        $this->assertSame(['current' => [['date' => '2021-03-26', 'count' => 1]], 'comparison' => [['date' => '2021-03-25', 'count' => 1]]], $spring['charts']['series']['tickets']);

        $autumn = app(ExecutiveSummary::class)->forOwner($this->session, ['period' => 'custom', 'from' => '2021-10-29', 'to' => '2021-10-29']);
        $this->assertSame(['current' => [['date' => '2021-10-29', 'count' => 1]], 'comparison' => [['date' => '2021-10-28', 'count' => 1]]], $autumn['charts']['series']['tickets']);

        // One read across both changes: 218 current days, the same counts on the same days as the summary's own bounds.
        $span = app(ExecutiveSummary::class)->forOwner($this->session, ['period' => 'custom', 'from' => '2021-03-26', 'to' => '2021-10-29']);
        $current = $span['charts']['series']['tickets']['current'];
        $this->assertSame([218, '2021-03-26', '2021-10-29'], [count($current), $current[0]['date'], $current[217]['date']]);
        $this->assertSame(['2021-03-26' => 1, '2021-10-28' => 1, '2021-10-29' => 1], array_filter(array_column($current, 'count', 'date')));
        $this->assertSame(1, $this->sum($span['charts']['series']['tickets']['comparison']));
        $this->assertSame($span['tickets']['current']['ordinary']['tickets'], $this->sum($current));
    }

    public function test_a_head_never_receives_charts_and_a_staff_session_cannot_read_them(): void
    {
        $this->signInHead();
        $this->ticket('issued', '2026-09-30 21:00:00.000000');

        $head = app(ExecutiveSummary::class)->forHead($this->staffSession, []);
        $this->assertSame(['reader', 'department', 'semantics', 'generated_at_utc', 'period', 'visa', 'tickets', 'ground', 'finance', 'attendance'], array_keys($head));
        $this->assertSame(1, $head['tickets']['current']['ordinary']['tickets']);

        $this->reject(fn () => app(ExecutiveSummary::class)->forOwner($this->staffSession, []));
    }

    public function test_a_failed_optional_chart_does_not_discard_the_real_summary(): void
    {
        $this->signInHead();
        $this->ticket('issued', '2026-09-30 21:00:00.000000');
        $armed = true;
        $this->database->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_contains($sql, 'AS local_day')) {
                $armed = false;
                throw new \LogicException('Injected chart failure');
            }
        });
        $summary = app(ExecutiveSummary::class)->forOwner($this->session, []);
        $this->assertFalse($armed);
        $this->assertNull($summary['charts']);
        $this->assertSame(1, $summary['tickets']['current']['ordinary']['tickets']);
        $this->assertSame('connected', $summary['attendance']['status']);
    }

    public function test_daily_results_preserve_currency_precision_losses_and_refund_separation(): void
    {
        $this->signInHead();
        $usd = $this->ticket('issued', '2026-09-30 21:00:00.000000');
        $iqd = $this->ticket('issued', '2026-09-30 21:00:00.000000', currency: 'IQD');
        $this->database->table('air_tickets')->where('id', $usd)->update(['total_sale_amount' => '1.000', 'total_cost_amount' => '1.001']);
        $this->database->table('air_tickets')->where('id', $iqd)->update(['total_sale_amount' => '999999999999999.999', 'total_cost_amount' => '0.001']);
        $this->ticket('full_refund', '2026-09-30 21:00:00.000000');
        $currencies = app(ExecutiveSummary::class)->forOwner($this->session, [])['charts']['financial']['by_currency'];
        $this->assertSame(['IQD', 'USD'], array_keys($currencies));
        $this->assertSame([['date' => '2026-10-01', 'result' => '-0.001']], $currencies['USD']['current']);
        $this->assertSame([['date' => '2026-10-01', 'result' => '999999999999999.998']], $currencies['IQD']['current']);
        $this->assertSame([['date' => '2026-09-30', 'result' => '0.000']], $currencies['USD']['comparison']);
    }
}
