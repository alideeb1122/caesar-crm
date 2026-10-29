<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Organization\Departments;
use App\Organization\StaffAccountCreation;
use App\Reservations\ReservationWorkspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaffSetupTestCase;

/** S-08-A on MariaDB: the reservations home summary is scoped by the fresh role check, counts only, and rendered honestly. */
class ReservationWorkspaceTest extends StaffSetupTestCase
{
    private const TABLES = ['finance_notifications', 'ground_transport_orders', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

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

    private function reservations(string $role): void
    {
        $this->activeStaff($role);
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->supplier = (int) $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد', 'name_en' => 'Supplier', 'normalized_name' => 'مورد-workspace',
            'status' => 'active', 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
    }

    /** Another account of the same department, created through the real Owner service: only its ID is used as a row creator. */
    private function colleague(): int
    {
        $handoff = app(StaffAccountCreation::class)->createForOwner($this->session, [
            'display_name_ar' => 'زميل', 'display_name_en' => 'Colleague', 'recovery_email' => 'colleague@example.test',
            'department_id' => $this->staff['department'], 'role' => 'employee', 'preferred_locale' => 'ar',
        ]);

        return (int) $this->database->table('users')->where('account_code', $handoff['account_code'])->value('id');
    }

    private function ticket(int $creator, string $operation, bool $upcoming, ?int $department = null): int
    {
        $number = ++$this->sequence;
        $refund = in_array($operation, ['full_refund', 'partial_refund'], true);

        return (int) $this->database->table('air_tickets')->insertGetId([
            'public_id' => 'TKT-WS-'.$number, 'creator_user_id' => $creator, 'department_id' => $department ?? $this->staff['department'], 'operation_type' => $operation,
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل',
            'passenger_name' => 'مسافر', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'AB'.$number,
            'flight_at_utc' => DB::raw($upcoming ? 'UTC_TIMESTAMP() + INTERVAL 30 DAY' : 'UTC_TIMESTAMP() - INTERVAL 30 DAY'),
            // Different currencies on purpose: the summary counts records and never adds amounts.
            'currency' => $number % 2 === 0 ? 'USD' : 'IQD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only',
            'total_sale_amount' => $refund ? '0.000' : '100.000', 'total_cost_amount' => $refund ? '0.000' : '90.000',
            'refund_to_customer' => $refund ? '50.000' : '0.000', 'refund_from_supplier' => $refund ? '60.000' : '0.000', 'notes' => null, 'version' => 1,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function ground(int $creator, bool $upcoming): int
    {
        $number = ++$this->sequence;
        $command = $this->database->table('command_attempts')->insertGetId([
            'actor_user_id' => $creator, 'command_type' => 'ground_transport.create', 'scope_key' => 'new', 'idempotency_key' => 'workspace-ground-'.str_pad((string) $number, 8, '0', STR_PAD_LEFT),
            'payload_hash' => hash('sha256', 'workspace'.$number), 'state' => 'processing', 'result_kind' => null, 'result_id' => null, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'completed_at' => null,
        ]);

        return (int) $this->database->table('ground_transport_orders')->insertGetId([
            'public_id' => 'GRD-2026-'.str_pad((string) (700000 + $number), 6, '0', STR_PAD_LEFT), 'creator_user_id' => $creator, 'department_id' => $this->staff['department'],
            'payment_status' => 'installment', 'cash_location' => null, 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل',
            'passenger_name' => 'مسافر', 'supplier_id' => $this->supplier, 'supplier_name_snapshot' => 'مورد', 'origin_location' => 'دمشق', 'destination_location' => 'بيروت',
            'trip_at_utc' => DB::raw($upcoming ? 'UTC_TIMESTAMP() + INTERVAL 30 DAY' : 'UTC_TIMESTAMP() - INTERVAL 30 DAY'), 'reminder_offset_hours' => 12, 'currency' => 'AED',
            'total_sale_amount' => '10.000', 'total_cost_amount' => '5.000', 'notes' => null, 'version' => 1, 'creation_command_id' => $command,
            'created_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 60 DAY'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 60 DAY'),
        ]);
    }

    private function notice(int $ticket, string $status): void
    {
        $this->database->table('finance_notifications')->insert([
            'visa_request_id' => null, 'air_ticket_id' => $ticket, 'ground_transport_order_id' => null, 'record_version' => 1, 'department_id' => $this->staff['department'],
            'creator_user_id' => $this->database->table('air_tickets')->where('id', $ticket)->value('creator_user_id'), 'event_type' => 'request',
            'event_key' => 'workspace-'.$ticket, 'payload_snapshot' => '{"a":1}', 'status' => $status, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'next_attempt_at' => null,
            'delivered_at' => $status === 'delivered' ? DB::raw('UTC_TIMESTAMP(6)') : null, 'previous_notification_id' => null, 'superseded_by_id' => null,
        ]);
    }

    /** Own rows: two ordinary (one upcoming), one refund with an upcoming date (not a flight), one upcoming ground order; colleague rows on top. */
    private function rows(): void
    {
        $colleague = $this->colleague();
        $this->notice($this->ticket($this->staff['id'], 'issued', true), 'queued');
        $this->notice($this->ticket($this->staff['id'], 'change', false), 'delivered');
        $this->notice($this->ticket($this->staff['id'], 'partial_refund', true), 'failed_attention');
        $this->ground($this->staff['id'], true);
        $this->notice($this->ticket($colleague, 'split', true), 'unknown');
        $this->notice($this->ticket($colleague, 'full_refund', false), 'delivered');
        $this->ground($colleague, false);
    }

    public function test_employee_counts_only_own_tickets_ground_and_notices(): void
    {
        $this->reservations('employee');
        $this->rows();

        $this->assertSame([
            'tickets' => ['ordinary' => 2, 'refunds' => 1, 'upcoming' => 1], 'ground' => ['orders' => 1, 'upcoming' => 1],
            'finance' => ['waiting' => 1, 'sent' => 1, 'failed' => 1],
        ], app(ReservationWorkspace::class)->summary($this->staffSession));
    }

    public function test_head_counts_the_whole_department_and_nothing_from_another_department(): void
    {
        $this->reservations('department_head');
        $this->rows();
        $other = app(Departments::class)->createForOwner($this->session, ['code' => 'HR', 'name_ar' => 'آخر', 'name_en' => 'Other', 'display_order' => 2]);
        $this->notice($this->ticket($this->staff['id'], 'issued', true, $other), 'queued');

        $this->assertSame([
            'tickets' => ['ordinary' => 3, 'refunds' => 2, 'upcoming' => 2], 'ground' => ['orders' => 2, 'upcoming' => 1],
            'finance' => ['waiting' => 1, 'sent' => 2, 'failed' => 2],
        ], app(ReservationWorkspace::class)->summary($this->staffSession));
    }

    public function test_the_fresh_role_check_refuses_another_department_and_home_then_shows_no_reservations_summary(): void
    {
        $this->reservations('employee');
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA']);

        $this->expectException(AuthorizationException::class);
        app(ReservationWorkspace::class)->summary($this->staffSession);
    }

    public function test_home_renders_real_counts_one_new_ticket_action_and_the_ground_reminders(): void
    {
        $this->reservations('employee');
        $this->rows();
        $this->enableHttp();
        $this->httpRequest('/login?lang=en')->assertOk();
        $this->httpRequest('/login?lang=en', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'en']));

        $html = $this->httpRequest('/staff?lang=en')->assertOk()->getContent();
        foreach (['tickets.ordinary' => 2, 'tickets.refunds' => 1, 'tickets.upcoming' => 1, 'ground.orders' => 1, 'finance.waiting' => 1, 'finance.failed' => 1] as $key => $count) {
            $this->assertStringContainsString('data-reservation-count="'.$key.'">'.$count.'<', $html, $key);
        }
        $this->assertSame(1, substr_count($html, 'href="'.route('staff.reservation-tickets.create', ['lang' => 'en']).'"'));
        $this->assertStringNotContainsString(e(trans('staff.ready_help', [], 'en')), $html);
        $this->assertStringContainsString('data-reminder-summary', $html);
        $this->assertStringNotContainsString(route('staff.finance-delivery.index', ['lang' => 'en']), $html, 'An employee gets no finance delivery link.');
    }
}
