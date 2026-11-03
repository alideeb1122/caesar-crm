<?php

namespace Tests\Feature;

use App\Dashboards\ExecutiveSummary;
use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\StaffSetupTestCase;

/** OWN1-READS on MariaDB: fresh role/department scope, Damascus-day cohorts and exact per-currency DECIMAL sums. */
class ExecutiveSummaryTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_recipients', 'finance_notifications', 'ground_transport_orders', 'air_tickets', 'command_attempts',
        'reservation_suppliers', 'visa_requests'];

    /** 2026-09-30 21:10 UTC = 2026-10-01 00:10 Damascus: "today" starts at 2026-09-30 21:00 UTC. */
    private const NOW = 1790802600;

    private const TODAY = '2026-09-30 21:00:00.000000';

    private const YESTERDAY_LAST = '2026-09-30 20:59:59.999999';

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
                // Older superseded notices point at their successors, so they leave first.
                $this->database->table($table)->orderBy('id')->delete();
            }
        }
        parent::tearDown();
    }

    /** An active head of an active department renamed to $code, signed in through the real staff login. */
    private function signInHead(string $code): void
    {
        $this->activeStaff('department_head');
        app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل القسم']);
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد', 'name_en' => 'Supplier', 'normalized_name' => 'مورد-summary',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
        $this->clock(self::NOW);
    }

    private function otherDepartment(string $code): int
    {
        return (int) app(Departments::class)->createForOwner($this->session, ['code' => $code, 'name_ar' => 'آخر', 'name_en' => 'Other', 'display_order' => 2]);
    }

    private function ticket(string $operation, string $currency, string $first, string $second, string $created, ?int $department = null, int $version = 1): int
    {
        $number = ++$this->sequence;
        $refund = in_array($operation, ['full_refund', 'partial_refund'], true);

        return (int) $this->database->table('air_tickets')->insertGetId([
            'public_id' => 'TKT-SUM-'.$number, 'creator_user_id' => $this->staff['id'], 'department_id' => $department ?? $this->staff['department'], 'operation_type' => $operation,
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل',
            'passenger_name' => 'مسافر', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'SM'.$number, 'flight_at_utc' => '2026-12-01 10:00:00',
            'currency' => $currency, 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only',
            // Refund rows: $first is refund_to_customer and $second refund_from_supplier; ordinary rows: sale then cost.
            'total_sale_amount' => $refund ? '0.000' : $first, 'total_cost_amount' => $refund ? '0.000' : $second,
            'refund_to_customer' => $refund ? $first : '0.000', 'refund_from_supplier' => $refund ? $second : '0.000', 'notes' => null, 'version' => $version,
            'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    private function ground(string $currency, string $sale, string $cost, string $created): void
    {
        $number = ++$this->sequence;
        $command = $this->database->table('command_attempts')->insertGetId([
            'actor_user_id' => $this->staff['id'], 'command_type' => 'ground_transport.create', 'scope_key' => 'new', 'idempotency_key' => 'summary-ground-'.str_pad((string) $number, 8, '0', STR_PAD_LEFT),
            'payload_hash' => hash('sha256', 'summary'.$number), 'state' => 'processing', 'result_kind' => null, 'result_id' => null, 'created_at' => $created, 'completed_at' => null,
        ]);
        $this->database->table('ground_transport_orders')->insert([
            'public_id' => 'GRD-2026-'.str_pad((string) (800000 + $number), 6, '0', STR_PAD_LEFT), 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل',
            'passenger_name' => 'مسافر', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد', 'origin_location' => 'دمشق', 'destination_location' => 'بيروت',
            'trip_at_utc' => '2026-12-01 10:00:00', 'reminder_offset_hours' => 12, 'currency' => $currency, 'total_sale_amount' => $sale, 'total_cost_amount' => $cost,
            'notes' => null, 'version' => 1, 'creation_command_id' => $command, 'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    private function notice(int $ticket, string $status, int $version = 1, ?int $department = null): int
    {
        return (int) $this->database->table('finance_notifications')->insertGetId([
            'visa_request_id' => null, 'air_ticket_id' => $ticket, 'ground_transport_order_id' => null, 'record_version' => $version,
            'department_id' => $department ?? $this->staff['department'], 'creator_user_id' => $this->staff['id'], 'event_type' => 'request',
            'event_key' => 'summary-'.$ticket.'-'.$version, 'payload_snapshot' => '{"a":1}', 'status' => $status, 'created_at' => self::TODAY, 'next_attempt_at' => null,
            'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
        ]);
    }

    private function recipients(int $notice, int $count, string $status): void
    {
        for ($index = 1; $index <= $count; $index++) {
            $this->database->table('finance_recipients')->insert(['finance_notification_id' => $notice, 'email_snapshot' => 'finance'.$index.'@example.test',
                'delivery_status' => $status, 'delivered_at' => null]);
        }
    }

    private function visa(string $status, string $currency, string $sale, string $cost, string $created, ?int $department = null): void
    {
        $number = ++$this->sequence;
        $this->database->table('visa_requests')->insert([
            'public_id' => 'VIS-'.str_pad((string) (900000 + $number), 6, '0', STR_PAD_LEFT), 'creator_user_id' => $this->staff['id'],
            'department_id' => $department ?? $this->staff['department'], 'request_mode' => 'other', 'requires_transport_route_snapshot' => 0,
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل', 'phone' => null,
            'submission_date' => '2026-10-01', 'status' => $status, 'preparation_status' => 'ready', 'currency_code' => $currency,
            'sale_amount' => $sale, 'cost_amount' => $cost, 'initial_notes' => 'ملاحظة', 'current_version' => 1, 'created_at' => $created, 'updated_at' => $created,
        ]);
    }

    /** Today, yesterday and another department's rows, with corrected versions, many recipients and a superseded notice. */
    private function reservationRows(int $other): void
    {
        $this->notice($this->ticket('issued', 'USD', '100.105', '90.005', self::TODAY, version: 3), 'queued');
        $this->recipients($this->notice($this->ticket('issued', 'IQD', '999999999999999.999', '0.001', '2026-09-30 21:05:00'), 'queued'), 3, 'queued');
        $this->ticket('change', 'IQD', '999999999999999.999', '0.000', '2026-09-30 21:05:00');
        $split = $this->ticket('split', 'USD', '0.001', '0.002', '2026-09-30 21:05:00', version: 2);
        $old = $this->notice($split, 'queued');
        $successor = $this->notice($split, 'failed_attention', 2);
        $this->recipients($successor, 2, 'failed_attention');
        $this->database->table('finance_notifications')->where('id', $old)->update(['status' => 'superseded_by_correction', 'superseded_by_id' => $successor]);
        $this->ticket('partial_refund', 'USD', '50.250', '60.125', '2026-09-30 21:05:00');
        $this->ticket('full_refund', 'USD', '70.000', '20.500', '2026-09-30 21:05:00');
        $this->ground('AED', '10.000', '12.500', '2026-09-30 21:05:00');
        $this->ticket('issued', 'USD', '5.000', '4.000', self::YESTERDAY_LAST);
        $this->ground('AED', '1.000', '1.000', '2026-09-29 21:00:00.000000');
        $this->notice($this->ticket('issued', 'USD', '1000.000', '1.000', self::TODAY, $other), 'unknown', department: $other);
    }

    private function money(int $count, string $sale, string $cost, string $result): array
    {
        return ['count' => $count, 'sale' => $sale, 'cost' => $cost, 'result' => $result];
    }

    private function finance(array $tickets = []): array
    {
        $zero = ['queued' => 0, 'processing' => 0, 'retry_wait' => 0, 'partial' => 0, 'failed_attention' => 0, 'unknown' => 0, 'attention' => 0];

        return ['semantics' => 'current_state', 'attention_basis' => 'stored_delivery_status_only',
            'held' => ['status' => 'connected', 'basis' => 'attachment_metadata_only', 'count' => $tickets['queued'] ?? 0, 'waiting' => 0, 'usable' => 0],
            'visa' => $zero, 'tickets' => array_replace($zero, $tickets), 'ground' => $zero];
    }

    public function test_reservations_head_reads_exact_currency_separated_sums_of_today_against_yesterday(): void
    {
        $this->signInHead('RESERVATIONS');
        $this->reservationRows($this->otherDepartment('VISA'));

        $summary = app(ExecutiveSummary::class)->forHead($this->staffSession, []);

        $this->assertSame(['head', 'RESERVATIONS', 'operational_current', null], [$summary['reader'], $summary['department'], $summary['semantics'], $summary['visa']]);
        $this->assertSame(['key' => 'today', 'timezone' => 'Asia/Damascus', 'basis' => 'created_at',
            'current' => ['from' => '2026-10-01', 'to' => '2026-10-01', 'days' => 1, 'from_utc' => self::TODAY, 'until_utc' => '2026-10-01 21:00:00.000000'],
            'comparison' => ['from' => '2026-09-30', 'to' => '2026-09-30', 'days' => 1, 'from_utc' => '2026-09-29 21:00:00.000000', 'until_utc' => self::TODAY],
        ], $summary['period']);
        $this->assertSame([
            'ordinary' => ['tickets' => 4, 'money' => [
                'IQD' => $this->money(2, '1999999999999999.998', '0.001', '1999999999999999.997'),
                'USD' => $this->money(2, '100.106', '90.007', '10.099'),
            ]],
            'operations' => [
                'issued' => ['tickets' => 2, 'money' => ['IQD' => $this->money(1, '999999999999999.999', '0.001', '999999999999999.998'), 'USD' => $this->money(1, '100.105', '90.005', '10.100')]],
                'change' => ['tickets' => 1, 'money' => ['IQD' => $this->money(1, '999999999999999.999', '0.000', '999999999999999.999')]],
                'split' => ['tickets' => 1, 'money' => ['USD' => $this->money(1, '0.001', '0.002', '-0.001')]],
                'full_refund' => ['tickets' => 1, 'money' => ['USD' => ['count' => 1, 'to_customer' => '70.000', 'from_supplier' => '20.500', 'result' => '-49.500']]],
                'partial_refund' => ['tickets' => 1, 'money' => ['USD' => ['count' => 1, 'to_customer' => '50.250', 'from_supplier' => '60.125', 'result' => '9.875']]],
            ],
        ], $summary['tickets']['current']);
        $this->assertSame(['tickets' => 1, 'money' => ['USD' => $this->money(1, '5.000', '4.000', '1.000')]], $summary['tickets']['comparison']['ordinary']);
        $this->assertSame(0, $summary['tickets']['comparison']['operations']['full_refund']['tickets']);
        $this->assertSame(['orders' => 1, 'money' => ['AED' => $this->money(1, '10.000', '12.500', '-2.500')]], $summary['ground']['current']);
        $this->assertSame(['orders' => 1, 'money' => ['AED' => $this->money(1, '1.000', '1.000', '0.000')]], $summary['ground']['comparison']);
        // Two open notices however many recipients and versions; the superseded one and the other department's are not counted.
        $this->assertSame($this->finance(['queued' => 2, 'failed_attention' => 1, 'attention' => 1]), $summary['finance']);
        // No attendance was recorded: zero recorded sessions, while days without a record stay unknown rather than absent.
        $none = ['people' => 0, 'sessions' => 0, 'open_sessions' => 0, 'completed_sessions' => 0, 'pending_review_sessions' => 0, 'voided_sessions' => 0,
            'regular_seconds' => 0, 'overtime_seconds' => 0, 'adjusted_sessions' => 0, 'auto_closed_sessions' => 0];
        // Without the eligibility activation nobody is proven required, so the missing registrations stay unknown, not zero.
        $unproven = ['proven_person_days' => 0, 'known_not_recorded_days' => null];
        $this->assertSame(['status' => 'connected', 'basis' => 'effective_work_date', 'current' => $none, 'comparison' => $none,
            'now' => ['open_sessions' => 0, 'pending_review_sessions' => 0], 'not_recorded_days' => null,
            'no_registration' => ['scope' => 'proven_subset', 'basis' => 'closed_whole_day_proof', 'current' => $unproven, 'comparison' => $unproven]], $summary['attendance']);
    }

    public function test_owner_reads_every_department_or_one_validated_department(): void
    {
        $this->signInHead('RESERVATIONS');
        $visa = $this->otherDepartment('VISA');
        $this->reservationRows($visa);
        $this->visa('submitted', 'USD', '30.500', '20.250', self::TODAY, $visa);
        $this->visa('submitted', 'SYP', '15000.000', '12000.000', '2026-09-30 22:00:00', $visa);
        $this->visa('issued', 'USD', '40.000', '45.000', '2026-09-30 22:00:00', $visa);
        $this->visa('rejected_non_refundable', 'USD', '10.000', '10.000', self::YESTERDAY_LAST, $visa);

        $all = app(ExecutiveSummary::class)->forOwner($this->session, []);
        $this->assertSame(['owner', null], [$all['reader'], $all['department']]);
        $this->assertSame(['tickets' => 3, 'money' => ['IQD' => $this->money(1, '999999999999999.999', '0.001', '999999999999999.998'),
            'USD' => $this->money(2, '1100.105', '91.005', '1009.100')]], $all['tickets']['current']['operations']['issued']);
        $this->assertSame($this->finance(['queued' => 2, 'failed_attention' => 1, 'unknown' => 1, 'attention' => 2]), $all['finance']);
        $this->assertSame(['requests' => 3, 'by_status' => ['submitted' => 2, 'under_review' => 0, 'issued' => 1, 'rejected' => 0, 'rejected_non_refundable' => 0, 'cancelled' => 0],
            'money' => ['issued' => ['USD' => $this->money(1, '40.000', '45.000', '-5.000')],
                'submitted' => ['SYP' => $this->money(1, '15000.000', '12000.000', '3000.000'), 'USD' => $this->money(1, '30.500', '20.250', '10.250')]],
        ], $all['visa']['current']);
        $this->assertSame(1, $all['visa']['comparison']['by_status']['rejected_non_refundable']);
        $this->assertSame(['new' => 2, 'awaiting_employee' => 0, 'awaiting_head' => 0, 'change_request' => 0], $all['visa']['queue']);

        $filtered = app(ExecutiveSummary::class)->forOwner($this->session, ['department' => 'VISA', 'period' => 'week']);
        $this->assertSame(['VISA', 'week', 7], [$filtered['department'], $filtered['period']['key'], $filtered['period']['comparison']['days']]);
        $this->assertSame(4, $filtered['visa']['current']['requests']);
        $this->assertSame(['tickets' => 1, 'money' => ['USD' => $this->money(1, '1000.000', '1.000', '999.000')]], $filtered['tickets']['current']['ordinary']);
        $this->assertSame(['orders' => 0, 'money' => []], $filtered['ground']['current']);
        $this->assertSame($this->finance(['unknown' => 1, 'attention' => 1]), $filtered['finance']);

        foreach ([['department' => 'NOPE'], ['department' => 'visa'], ['department' => ['VISA']], ['department_id' => (string) $visa]] as $query) {
            $this->assertInvalid(fn () => app(ExecutiveSummary::class)->forOwner($this->session, $query), array_key_first($query));
        }
    }

    public function test_visa_head_reads_only_its_department_and_never_reservations(): void
    {
        $this->signInHead('VISA');
        $other = $this->otherDepartment('RESERVATIONS');
        $this->visa('submitted', 'USD', '30.500', '20.250', self::TODAY);
        $this->visa('submitted', 'USD', '99.000', '1.000', self::TODAY, $other);
        $this->ticket('issued', 'USD', '1.000', '1.000', self::TODAY, $other);

        $summary = app(ExecutiveSummary::class)->forHead($this->staffSession, []);

        $this->assertSame(['VISA', null, null], [$summary['department'], $summary['tickets'], $summary['ground']]);
        $this->assertSame(['submitted' => ['USD' => $this->money(1, '30.500', '20.250', '10.250')]], $summary['visa']['current']['money']);
        $this->assertSame(1, $summary['visa']['queue']['new']);
        $this->assertSame(0, $summary['visa']['comparison']['requests']);
    }

    public function test_a_head_cannot_choose_a_department_and_invalid_filters_are_rejected(): void
    {
        $this->signInHead('RESERVATIONS');
        $visa = $this->otherDepartment('VISA');
        foreach ([
            [['department' => 'VISA'], 'department'], [['department_id' => (string) $visa], 'department_id'], [['period' => 'year'], 'period'],
            [['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-01'], 'from'], [['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-10-02'], 'to'],
        ] as [$query, $field]) {
            $this->assertInvalid(fn () => app(ExecutiveSummary::class)->forHead($this->staffSession, $query), $field);
        }
        $this->assertSame('RESERVATIONS', app(ExecutiveSummary::class)->forHead($this->staffSession, ['period' => 'custom', 'from' => '2026-09-01', 'to' => '2026-10-01'])['department']);
    }

    public function test_inactive_department_and_unsupported_department_heads_are_refused(): void
    {
        $this->signInHead('RESERVATIONS');
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $this->assertForbidden();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'active', 'code' => 'FINANCE']);
        $this->assertForbidden();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->assertSame('RESERVATIONS', app(ExecutiveSummary::class)->forHead($this->staffSession, [])['department']);
    }

    public function test_an_employee_is_refused(): void
    {
        $this->activeStaff('employee');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));

        $this->assertForbidden();
    }

    public function test_hr_is_refused(): void
    {
        $this->activeStaff('hr');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));

        $this->assertForbidden();
    }

    public function test_sessions_never_cross_readers(): void
    {
        $this->signInHead('RESERVATIONS');

        $this->reject(fn () => app(ExecutiveSummary::class)->forOwner($this->staffSession, []));
        $this->reject(fn () => app(ExecutiveSummary::class)->forHead($this->session, []));
    }

    public function test_a_role_change_ends_the_read(): void
    {
        $this->signInHead('RESERVATIONS');
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'زميل', 'display_name_en' => 'Colleague', 'recovery_email' => 'colleague@example.test',
            'department_id' => $this->staff['department'], 'role' => 'employee', 'preferred_locale' => 'ar',
        ]);
        $this->assertSame('head', app(ExecutiveSummary::class)->forHead($this->staffSession, [])['reader']);

        $this->database->table('users')->where('id', $this->staff['id'])
            ->update(['current_role_id' => $this->database->table('users')->where('account_code', $handoff['account_code'])->value('current_role_id')]);
        $this->reject(fn () => app(ExecutiveSummary::class)->forHead($this->staffSession, []));
    }

    public function test_a_suspended_head_is_rejected(): void
    {
        $this->signInHead('RESERVATIONS');
        $this->assertSame('head', app(ExecutiveSummary::class)->forHead($this->staffSession, [])['reader']);

        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->reject(fn () => app(ExecutiveSummary::class)->forHead($this->staffSession, []));
    }

    private function assertForbidden(): void
    {
        try {
            app(ExecutiveSummary::class)->forHead($this->staffSession, []);
            $this->fail('Only the head of an active VISA or RESERVATIONS department may read.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertInvalid(callable $read, string $field): void
    {
        try {
            $read();
            $this->fail('An invalid query must be rejected.');
        } catch (ValidationException $error) {
            $this->assertSame([$field], array_keys($error->errors()));
        }
    }
}
