<?php

namespace Tests\Feature;

use App\Identity\StaffLogin;
use App\Identity\StaffSessions;
use App\Organization\Departments;
use App\Reservations\TicketCreation;
use App\Reservations\TicketNumbers;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\StaffSetupTestCase;

/**
 * Real MariaDB ticket creation without an outer test transaction: the TKT reservation commits independently.
 * Test-owned rows are removed and the disposable counter restored before the shared staff/Owner fixture cleanup.
 */
class TicketCreationTest extends StaffSetupTestCase
{
    private const TABLES = ['ticket_fare_lines', 'air_tickets', 'command_attempts', 'reservation_suppliers'];

    private TicketCreation $creation;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame('1', $this->nextNumber());
        $this->creation = app(TicketCreation::class);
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
        parent::tearDown();
    }

    /** Active staff of an active RESERVATIONS department with an authenticated session, and one active supplier. */
    private function creator(string $role = 'employee'): void
    {
        $this->activeStaff($role);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        if ($role === 'department_head') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل قسم الحجوزات']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->supplier = $this->database->table('reservation_suppliers')->insertGetId([
            'name_ar' => 'مورد الطيران', 'name_en' => 'Air supplier', 'normalized_name' => 'مورد الطيران', 'status' => 'active',
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil',
            'customer_type' => 'cash_customer', 'customer_name' => '  Ali   Hassan ', 'passenger_name' => 'Ali Hassan',
            'pnr' => 'ab12Cd', 'supplier_id' => (string) $this->supplier, 'currency' => 'USD', 'flight_datetime' => '2026-11-01T14:30',
            'fare_mode' => 'total_only', 'adult_count' => '1', 'child_count' => '0', 'infant_count' => '0',
            'total_sale_amount' => '500', 'total_cost_amount' => '420.5',
        ], $overrides);
    }

    private function refundInput(string $toCustomer, string $fromSupplier): array
    {
        $input = $this->input(['operation_type' => 'full_refund', 'refund_to_customer' => $toCustomer, 'refund_from_supplier' => $fromSupplier]);
        unset($input['fare_mode'], $input['total_sale_amount'], $input['total_cost_amount']);

        return $input;
    }

    private function key(string $suffix = '1'): string
    {
        return 'ticket-key-'.str_pad($suffix, 8, '0', STR_PAD_LEFT);
    }

    private function number(int $value): string
    {
        return 'TKT-'.$this->database->selectOne('SELECT YEAR(UTC_TIMESTAMP()) AS year')->year.'-'.str_pad((string) $value, 6, '0', STR_PAD_LEFT);
    }

    private function nextNumber(): string
    {
        return (string) $this->database->table('ticket_sequences')->where('id', 1)->value('next_value');
    }

    private function counts(): array
    {
        return array_map(fn (string $table): int => $this->database->table($table)->count(), ['ticket_fare_lines' => 'ticket_fare_lines', 'air_tickets' => 'air_tickets', 'command_attempts' => 'command_attempts'])
            + ['audit' => $this->database->table('audit_events')->where('event_type', 'air_ticket.created')->count(),
                'outbox' => $this->database->table('outbox_events')->where('event_type', 'air_ticket.created')->count()];
    }

    private function refused(callable $action, string $exception, ?string $field = null): void
    {
        $counts = $this->counts();
        $next = $this->nextNumber();
        try {
            $action();
            $this->fail('Creation must be refused.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors(), json_encode($error->errors(), JSON_UNESCAPED_UNICODE));
                $this->assertStringNotContainsStringIgnoringCase('sql', implode(' ', $error->errors()[$field]));
            }
        }
        $this->assertSame($counts, $this->counts());
        $this->assertSame($next, $this->nextNumber(), 'A refused precheck must not consume a TKT number.');
        $this->assertSame(0, $this->database->transactionLevel());
    }

    private function ticket(string $publicId): object
    {
        return $this->database->table('air_tickets')->where('public_id', $publicId)->sole();
    }

    private function audit(int $ticketId): array
    {
        return json_decode($this->database->table('audit_events')->where('event_type', 'air_ticket.created')->where('subject_id', $ticketId)->sole()->after_json, true);
    }

    public function test_employee_creates_one_linked_canonical_ticket_with_command_audit_and_outbox(): void
    {
        $this->creator();
        $this->assertSame(['public_id' => $this->number(1), 'replayed' => false], $this->creation->create($this->staffSession, $this->key(), $this->input()));

        $ticket = $this->ticket($this->number(1));
        $user = $this->database->table('users')->where('id', $this->staff['id'])->first();
        $now = $this->database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $this->assertEquals((object) [
            'id' => $ticket->id, 'public_id' => $this->number(1), 'creator_user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'customer_type' => 'cash_customer',
            'agent_rep_name' => null, 'customer_name' => 'Ali Hassan', 'passenger_name' => 'Ali Hassan', 'supplier_id' => $this->supplier,
            'supplier_name_snapshot' => 'مورد الطيران', 'pnr' => 'ab12Cd', 'flight_at_utc' => '2026-11-01 11:30:00.000000', 'currency' => 'USD',
            'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only', 'total_sale_amount' => '500.000',
            'total_cost_amount' => '420.500', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'notes' => null, 'version' => 1,
            'creation_command_id' => $ticket->creation_command_id, 'created_at' => $now, 'updated_at' => $now,
        ], $ticket);

        $command = $this->database->table('command_attempts')->sole();
        $this->assertSame([(int) $command->id, $this->staff['id'], 'air_ticket.create', 'new', $this->key(), 'completed', 'air_ticket', (int) $ticket->id, $now],
            [(int) $ticket->creation_command_id, (int) $command->actor_user_id, $command->command_type, $command->scope_key, $command->idempotency_key,
                $command->state, $command->result_kind, (int) $command->result_id, $command->completed_at]);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $command->payload_hash);
        $this->assertSame(0, $this->database->table('ticket_fare_lines')->count());

        $audit = $this->database->table('audit_events')->where('event_type', 'air_ticket.created')->sole();
        $this->assertSame([(int) $user->id, (int) $user->current_role_id, (int) $user->current_department_id, 'air_ticket', (int) $ticket->id, 'success'],
            [(int) $audit->actor_user_id, (int) $audit->actor_role_id, (int) $audit->actor_department_id, $audit->subject_type, (int) $audit->subject_id, $audit->result]);
        $this->assertSame(['public_id' => $this->number(1), 'operation_type' => 'issued', 'currency' => 'USD', 'version' => 1, 'loss_amount' => null, 'loss_confirmed' => false], $this->audit($ticket->id));
        $this->assertStringNotContainsString('Ali', $audit->after_json);

        $outbox = $this->database->table('outbox_events')->where('event_type', 'air_ticket.created')->sole();
        $this->assertSame(['air_ticket.created:'.$ticket->id, 'air_ticket', (int) $ticket->id, 'air_tickets:'.$ticket->id.':v1', 'queued', 0],
            [$outbox->event_key, $outbox->aggregate_kind, (int) $outbox->aggregate_id, $outbox->payload_ref, $outbox->state, (int) $outbox->attempt_count]);
        $this->assertSame(0, $this->database->table('finance_notifications')->count());
        $this->assertSame('2', $this->nextNumber());
    }

    public function test_per_category_ticket_stores_recomputed_exact_lines_and_totals(): void
    {
        $this->creator();
        $result = $this->creation->create($this->staffSession, $this->key(), $this->input([
            'fare_mode' => 'per_category', 'adult_count' => '2', 'child_count' => '0', 'infant_count' => '3',
            'adult_unit_sale_amount' => '100.5', 'adult_unit_cost_amount' => '80', 'infant_unit_sale_amount' => '0.333', 'infant_unit_cost_amount' => '0.1',
            'child_unit_sale_amount' => '999', 'total_sale_amount' => '1', 'total_cost_amount' => '1',
        ]));

        $ticket = $this->ticket($result['public_id']);
        $this->assertSame(['per_category', '201.999', '160.300', 2, 0, 3], [$ticket->fare_mode, $ticket->total_sale_amount, $ticket->total_cost_amount, $ticket->adult_count, $ticket->child_count, $ticket->infant_count]);
        $lines = $this->database->table('ticket_fare_lines')->where('air_ticket_id', $ticket->id)->orderBy('id')
            ->get(['fare_mode', 'passenger_category', 'passenger_count_snapshot', 'unit_sale_amount', 'unit_cost_amount', 'line_sale_amount', 'line_cost_amount'])
            ->map(fn (object $line): array => array_values((array) $line))->all();
        $this->assertSame([
            ['per_category', 'adult', 2, '100.500', '80.000', '201.000', '160.000'],
            ['per_category', 'infant', 3, '0.333', '0.100', '0.999', '0.300'],
        ], $lines);
    }

    #[DataProvider('clients')]
    public function test_payment_and_client_combinations_store_only_their_canonical_fields(array $overrides, ?string $location, ?string $customer, ?string $agent): void
    {
        $this->creator();
        $ticket = $this->ticket($this->creation->create($this->staffSession, $this->key(), $this->input($overrides))['public_id']);

        $this->assertSame([$location, $customer, $agent], [$ticket->cash_location, $ticket->customer_name, $ticket->agent_rep_name]);
    }

    public static function clients(): array
    {
        return [
            'cash customer' => [[], 'erbil', 'Ali Hassan', null],
            'installment drops hidden location' => [['payment_status' => 'installment', 'cash_location' => 'uae'], null, 'Ali Hassan', null],
            'cash agent without customer' => [['customer_type' => 'agent_representative', 'agent_rep_name' => ' وكيل ', 'customer_name' => null, 'cash_location' => 'syria'], 'syria', null, 'وكيل'],
            'installment agent with customer' => [['payment_status' => 'installment', 'customer_type' => 'agent_representative', 'agent_rep_name' => 'وكيل'], null, 'Ali Hassan', 'وكيل'],
        ];
    }

    #[DataProvider('refunds')]
    public function test_refunds_store_amounts_with_zero_fares_and_need_no_loss_confirmation(string $operation, string $toCustomer, string $fromSupplier): void
    {
        $this->creator();
        $input = array_replace($this->refundInput($toCustomer, $fromSupplier), ['operation_type' => $operation, 'adult_unit_sale_amount' => 'stale']);
        $ticket = $this->ticket($this->creation->create($this->staffSession, $this->key(), $input)['public_id']);

        $this->assertSame([$operation, 'total_only', '0.000', '0.000', $toCustomer, $fromSupplier],
            [$ticket->operation_type, $ticket->fare_mode, $ticket->total_sale_amount, $ticket->total_cost_amount, $ticket->refund_to_customer, $ticket->refund_from_supplier]);
        $this->assertSame(0, $this->database->table('ticket_fare_lines')->count());
        $this->assertSame([null, false], array_slice(array_values($this->audit($ticket->id)), 4));
    }

    public static function refunds(): array
    {
        return [
            'full refund with negative result' => ['full_refund', '300.000', '250.000'],
            'partial refund with gain' => ['partial_refund', '100.000', '120.500'],
        ];
    }

    public function test_ordinary_loss_requires_confirmation_and_is_audited_when_confirmed(): void
    {
        $this->creator();
        $loss = $this->input(['total_sale_amount' => '400', 'total_cost_amount' => '420.5']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $loss), ValidationException::class, 'loss_confirmed');

        $ticket = $this->ticket($this->creation->create($this->staffSession, $this->key(), $loss + ['loss_confirmed' => '1'])['public_id']);
        $this->assertSame(['400.000', '420.500'], [$ticket->total_sale_amount, $ticket->total_cost_amount]);
        $this->assertSame(['loss_amount' => '-20.500', 'loss_confirmed' => true], array_slice($this->audit($ticket->id), 4));
        $this->assertSame($this->number(1), $ticket->public_id);
    }

    public function test_reservations_head_creates_like_an_employee(): void
    {
        $this->creator('department_head');
        $this->assertSame(['public_id' => $this->number(1), 'replayed' => false], $this->creation->create($this->staffSession, $this->key(), $this->input()));
        $this->assertSame($this->staff['id'], (int) $this->ticket($this->number(1))->creator_user_id);
    }

    public function test_hr_owner_and_other_department_staff_cannot_create_even_with_malformed_input(): void
    {
        $this->creator();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'VISA']);
        $this->refused(fn () => $this->creation->create($this->staffSession, 'bad', ['public_id' => 'TKT-1']), AuthorizationException::class);
        $this->refused(fn () => $this->creation->create($this->session, $this->key(), $this->input()), ValidationException::class, 'login');
    }

    public function test_hr_cannot_create(): void
    {
        $this->activeStaff('hr');
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->refused(fn () => $this->creation->create($this->staffSession, 'bad', []), AuthorizationException::class);
    }

    public function test_unprepared_staff_cannot_create(): void
    {
        $this->prepareStaff('employee');
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => 'RESERVATIONS']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), []), ValidationException::class, 'login');
    }

    public function test_inactive_department_suspended_user_changed_role_and_logged_out_sessions_are_refused(): void
    {
        $this->creator();
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'inactive']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input()), ValidationException::class, 'login');
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['status' => 'active']);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));

        $headRole = $this->database->table('roles')->where('key', 'department_head')->value('id') ?? $this->database->table('roles')->insertGetId([
            'key' => 'department_head', 'name_ar' => 'رئيس قسم', 'name_en' => 'Department head', 'is_system' => 1,
            'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
        $employeeRole = $this->database->table('users')->where('id', $this->staff['id'])->value('current_role_id');
        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $headRole]);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input()), ValidationException::class, 'login');

        $this->database->table('users')->where('id', $this->staff['id'])->update(['current_role_id' => $employeeRole]);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'suspended']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input()), ValidationException::class, 'login');

        $this->database->table('users')->where('id', $this->staff['id'])->update(['status' => 'active']);
        $this->assertSame('authenticated', app(StaffLogin::class)->start($this->staffSession, $this->staff['account_code'], self::PASSWORD, $this->device()));
        app(StaffSessions::class)->logout($this->staffSession);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input()), ValidationException::class, 'login');
    }

    public function test_malformed_keys_and_server_fields_are_refused_without_a_number(): void
    {
        $this->creator();
        foreach (['short', str_repeat('a', 65), 'ticket key with spaces', "ticket-key-0001\n"] as $key) {
            $this->refused(fn () => $this->creation->create($this->staffSession, $key, $this->input()), ValidationException::class, 'idempotency_key');
        }
        foreach (['public_id' => 'TKT-2026-999999', 'creator_user_id' => '1', 'department_id' => '1', 'profit_amount' => '9', 'supplier_name_snapshot' => 'x', 'version' => '2'] as $field => $value) {
            $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input([$field => $value])), ValidationException::class, $field);
        }
    }

    public function test_missing_or_inactive_supplier_is_refused_without_a_number(): void
    {
        $this->creator();
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(['supplier_id' => (string) ($this->supplier + 1000)])), ValidationException::class, 'supplier_id');
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['status' => 'inactive']);
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input()), ValidationException::class, 'supplier_id');
    }

    public function test_replay_returns_the_original_even_after_supplier_rename_or_deactivation_without_new_rows(): void
    {
        $this->creator();
        $first = $this->creation->create($this->staffSession, $this->key(), $this->input());
        $counts = $this->counts();
        $this->database->table('reservation_suppliers')->where('id', $this->supplier)->update(['name_ar' => 'اسم جديد', 'normalized_name' => 'اسم جديد', 'status' => 'inactive']);

        // A discarded hidden field and a retained confirmation on a non-loss ticket do not change the canonical payload.
        $retained = $this->input(['customer_name' => 'Ali Hassan', 'loss_confirmed' => '1', 'refund_to_customer' => '0']);
        $this->assertSame(['public_id' => $first['public_id'], 'replayed' => true], $this->creation->create($this->staffSession, $this->key(), $retained));
        $this->assertSame($counts, $this->counts());
        $this->assertSame('2', $this->nextNumber());
        $this->assertSame('مورد الطيران', $this->ticket($first['public_id'])->supplier_name_snapshot);
    }

    public function test_same_key_with_changed_payload_is_refused_and_a_new_key_creates_the_next_number(): void
    {
        $this->creator();
        $this->creation->create($this->staffSession, $this->key(), $this->input());
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(['pnr' => 'ZZ99'])), ValidationException::class, 'idempotency_key');
        $this->refused(fn () => $this->creation->create($this->staffSession, $this->key(), $this->input(['payment_status' => 'installment'])), ValidationException::class, 'idempotency_key');

        $this->assertSame(['public_id' => $this->number(2), 'replayed' => false], $this->creation->create($this->staffSession, $this->key('2'), $this->input(['pnr' => 'ZZ99'])));
    }

    public function test_inconsistent_creation_reference_fails_explicitly_without_a_second_ticket(): void
    {
        $this->creator();
        $first = $this->creation->create($this->staffSession, $this->key(), $this->input());
        $this->database->table('air_tickets')->update(['creation_command_id' => null]);
        $counts = $this->counts();

        try {
            $this->creation->create($this->staffSession, $this->key(), $this->input());
            $this->fail('A missing creation link must not be treated as a new command.');
        } catch (RuntimeException $error) {
            $this->assertSame('Air ticket create command result is inconsistent.', $error->getMessage());
        }
        $this->assertSame($counts, $this->counts());
        $this->assertSame($first['public_id'], $this->database->table('air_tickets')->sole()->public_id);
    }

    #[DataProvider('failingStatements')]
    public function test_any_failed_write_rolls_back_every_row_and_only_burns_the_reserved_number(string $statement): void
    {
        $this->creator();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed, $statement): void {
            if ($armed && str_starts_with($query, $statement)) {
                $armed = false;
                throw new QueryException('mariadb', $query, [], new RuntimeException('Injected write failure.'));
            }
        });
        $input = $this->input(['fare_mode' => 'per_category', 'adult_unit_sale_amount' => '10', 'adult_unit_cost_amount' => '5']);
        try {
            $this->creation->create($this->staffSession, $this->key(), $input);
            $this->fail('A write failure must propagate.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Injected write failure.', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertSame(0, $this->database->transactionLevel());
        $this->assertSame(['ticket_fare_lines' => 0, 'air_tickets' => 0, 'command_attempts' => 0, 'audit' => 0, 'outbox' => 0], $this->counts());
        $this->assertSame('2', $this->nextNumber());

        $this->assertSame(['public_id' => $this->number(2), 'replayed' => false], $this->creation->create($this->staffSession, $this->key(), $input));
        $this->assertSame(['ticket_fare_lines' => 1, 'air_tickets' => 1, 'command_attempts' => 1, 'audit' => 1, 'outbox' => 1], $this->counts());
    }

    public static function failingStatements(): array
    {
        return [
            'ticket' => ['insert into `air_tickets`'],
            'fare line' => ['insert into `ticket_fare_lines`'],
            'command completion' => ['update `command_attempts`'],
            'audit' => ['insert into `audit_events`'],
            'outbox' => ['insert into `outbox_events`'],
        ];
    }

    #[DataProvider('staleChanges')]
    public function test_save_transaction_rechecks_access_and_supplier_after_the_number_is_reserved(array $change, string $exception, ?string $field): void
    {
        $this->creator();
        $armed = true;
        $this->database->beforeExecuting(function (string $query) use (&$armed, $change): void {
            if ($armed && str_starts_with($query, 'update `ticket_sequences`')) {
                $armed = false;
                [$table, $values] = $change;
                $this->database->table($table)->where('id', $table === 'departments' ? $this->staff['department'] : $this->supplier)->update($values);
            }
        });
        try {
            $this->creation->create($this->staffSession, $this->key(), $this->input());
            $this->fail('A stale precheck must not save.');
        } catch (AuthorizationException|ValidationException $error) {
            $this->assertInstanceOf($exception, $error);
            if ($field !== null) {
                $this->assertArrayHasKey($field, $error->errors());
            }
        }
        $this->assertFalse($armed);
        $this->assertSame(['ticket_fare_lines' => 0, 'air_tickets' => 0, 'command_attempts' => 0, 'audit' => 0, 'outbox' => 0], $this->counts());
        $this->assertSame('2', $this->nextNumber());
    }

    public static function staleChanges(): array
    {
        return [
            'department moved out of reservations' => [['departments', ['code' => 'VISA']], AuthorizationException::class, null],
            'supplier deactivated' => [['reservation_suppliers', ['status' => 'inactive']], ValidationException::class, 'supplier_id'],
        ];
    }

    public function test_numbers_are_global_unpadded_beyond_six_digits_refuse_overflow_and_nested_transactions(): void
    {
        $this->creator();
        $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => 1234567]);
        $this->assertSame($this->number(1234567), $this->creation->create($this->staffSession, $this->key(), $this->input())['public_id']);

        $this->database->table('ticket_sequences')->where('id', 1)->update(['next_value' => PHP_INT_MAX - 1]);
        $this->assertSame($this->number(PHP_INT_MAX - 1), app(TicketNumbers::class)->reserve());
        try {
            app(TicketNumbers::class)->reserve();
            $this->fail('The counter must not advance past PHP_INT_MAX.');
        } catch (OverflowException) {
        }
        $this->assertSame((string) PHP_INT_MAX, $this->nextNumber());

        $this->database->beginTransaction();
        try {
            app(TicketNumbers::class)->reserve();
            $this->fail('A number must not be reserved inside an outer transaction.');
        } catch (RuntimeException $error) {
            $this->assertSame('Reserve a ticket number before starting the ticket transaction.', $error->getMessage());
        } finally {
            $this->database->rollBack();
        }
    }

    public function test_creation_link_is_a_unique_restrictive_foreign_key_and_rollbacks_refuse_used_state(): void
    {
        $this->creator();
        $ticket = $this->ticket($this->creation->create($this->staffSession, $this->key(), $this->input())['public_id']);
        $commandId = (int) $ticket->creation_command_id;
        $copy = array_replace((array) $ticket, ['public_id' => 'TKT-COPY']);
        unset($copy['id']);
        foreach ([
            1452 => fn () => $this->database->table('air_tickets')->where('id', $ticket->id)->update(['creation_command_id' => $commandId + 1000]),
            1451 => fn () => $this->database->table('command_attempts')->where('id', $commandId)->delete(),
            1062 => fn () => $this->database->table('air_tickets')->insert($copy),
        ] as $code => $statement) {
            try {
                $statement();
                $this->fail("Statement expected to fail with $code.");
            } catch (QueryException $error) {
                $this->assertSame($code, (int) $error->errorInfo[1], $error->getMessage());
            }
        }

        config()->set('database.default', 'mariadb');
        foreach ([
            '2026_10_26_000051_add_creation_command_to_air_tickets.php' => 'Refusing rollback of air ticket creation command links.',
            '2026_10_26_000050_initialize_ticket_sequences.php' => 'Cannot roll back ticket sequence initialization after any number was reserved.',
            '2026_10_26_000049_create_ticket_sequences_table.php' => 'Refusing rollback of an initialized ticket sequence.',
        ] as $file => $message) {
            try {
                (require database_path('migrations/'.$file))->down();
                $this->fail("$file must refuse rollback.");
            } catch (RuntimeException $error) {
                $this->assertSame($message, $error->getMessage());
            }
        }
        $this->assertTrue($this->database->getSchemaBuilder()->hasColumn('air_tickets', 'creation_command_id'));
        $this->assertSame(1, $this->database->table('ticket_sequences')->count());
    }

    public function test_concurrent_identical_commands_create_exactly_one_ticket(): void
    {
        $this->creator();
        $results = $this->concurrently([[$this->key(), $this->input()], [$this->key(), $this->input()]]);

        usort($results, fn (array $a, array $b): int => (int) $a['replayed'] <=> (int) $b['replayed']);
        $winner = $this->database->table('air_tickets')->sole()->public_id;
        $this->assertContains($winner, [$this->number(1), $this->number(2)]);
        $this->assertSame([['public_id' => $winner, 'replayed' => false], ['public_id' => $winner, 'replayed' => true]], $results);
        $this->assertSame(['ticket_fare_lines' => 0, 'air_tickets' => 1, 'command_attempts' => 1, 'audit' => 1, 'outbox' => 1], $this->counts());
        $this->assertSame('3', $this->nextNumber());
    }

    public function test_concurrent_same_key_with_different_payload_creates_one_and_refuses_the_other(): void
    {
        $this->creator();
        $results = $this->concurrently([[$this->key(), $this->input()], [$this->key(), $this->input(['pnr' => 'ZZ99'])]]);

        $created = array_values(array_filter($results, fn (array $result): bool => isset($result['public_id'])));
        $refused = array_values(array_filter($results, fn (array $result): bool => isset($result['errors'])));
        $this->assertCount(1, $created);
        $this->assertCount(1, $refused);
        $this->assertArrayHasKey('idempotency_key', $refused[0]['errors']);
        $this->assertSame([$this->database->table('air_tickets')->sole()->public_id, false], [$created[0]['public_id'], $created[0]['replayed']]);
        $this->assertSame(1, $this->database->table('command_attempts')->count());
    }

    public function test_concurrent_distinct_commands_receive_distinct_sequential_numbers(): void
    {
        $this->creator();
        $results = $this->concurrently([[$this->key('1'), $this->input()], [$this->key('2'), $this->input()]]);

        $numbers = array_column($results, 'public_id');
        sort($numbers);
        $this->assertSame([$this->number(1), $this->number(2)], $numbers);
        $this->assertSame([false, false], array_column($results, 'replayed'));
        $stored = $this->database->table('air_tickets')->orderBy('public_id')->pluck('public_id')->all();
        $this->assertSame($numbers, $stored);
    }

    /** Real PHP workers share the creator session; a held sequence lock keeps both after their prechecks until released. */
    private function concurrently(array $commands): array
    {
        $this->staffSession->save();
        $script = <<<'PHP'
            require getcwd().'/vendor/autoload.php';
            $app = require getcwd().'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [, $sessionId, $directory, $timestamp, $key, $payload] = $argv;
            config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]));
            config()->set('session.driver', 'file');
            Illuminate\Support\Facades\DB::connection('mariadb')->statement('SET timestamp = '.(int) $timestamp);
            $session = new Illuminate\Session\Store('owner', new Illuminate\Session\FileSessionHandler(new Illuminate\Filesystem\Filesystem, $directory, 120));
            $session->setId($sessionId);
            $session->start();
            fwrite(STDERR, "READY\n");
            try {
                echo json_encode(app(App\Reservations\TicketCreation::class)->create($session, $key, json_decode($payload, true)));
            } catch (Illuminate\Validation\ValidationException $error) {
                echo json_encode(['errors' => $error->errors()]);
            }
            PHP;
        $timestamp = (string) $this->database->selectOne('SELECT UNIX_TIMESTAMP() AS now')->now;
        $processes = [];
        foreach ($commands as [$key, $input]) {
            $processes[] = new Process([PHP_BINARY, '-r', $script, $this->staffSession->getId(), $this->sessionDirectory, $timestamp, $key,
                json_encode($input, JSON_THROW_ON_ERROR)], base_path(), ['APP_KEY' => config('app.key')], null, 60);
        }
        $this->database->beginTransaction();
        $this->database->table('ticket_sequences')->where('id', 1)->lockForUpdate()->first();
        try {
            foreach ($processes as $process) {
                $process->start();
            }
            foreach ($processes as $process) {
                $this->waitUntilReady($process);
            }
            usleep(1000000);
            foreach ($processes as $process) {
                $this->assertTrue($process->isRunning(), $process->getErrorOutput().$process->getOutput());
            }
        } finally {
            $this->database->rollBack();
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    private function waitUntilReady(Process $process): void
    {
        $deadline = microtime(true) + 20;
        while (! str_contains($process->getErrorOutput(), 'READY')) {
            if (! $process->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Create worker did not become ready: '.$process->getErrorOutput().$process->getOutput());
            }
            usleep(10000);
        }
    }
}
