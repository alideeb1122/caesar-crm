<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Storage for reservation suppliers, ordinary and refund air tickets and per-category fare lines (D-072..D-076). Supplier
 * activity, authority, fare-line agreement with ticket totals/counts and loss confirmation belong to the future create command.
 */
class ReservationSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-26 07:00:00.000000';

    private const FLIGHT = '2026-11-01 11:30:00.000000';

    private const MAX_COUNT = 999999999999999999;

    private const REFUND = [
        'operation_type' => 'full_refund', 'total_sale_amount' => '0.000', 'total_cost_amount' => '0.000',
        'refund_to_customer' => '300.000', 'refund_from_supplier' => '250.000',
    ];

    private const AGENCY = ['customer_type' => 'agent_representative', 'agent_rep_name' => 'وكيل'];

    /** @var array<string, int> */
    private array $ids = [];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Reservation schema requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        config()->set('database.default', 'mariadb');
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        // Every fixture and scenario row stays inside this transaction and is rolled back in tearDown().
        $this->database->beginTransaction();

        $times = ['created_at' => self::CREATED, 'updated_at' => self::CREATED];
        $roleId = $this->database->table('roles')->where('key', 'employee')->value('id')
            ?? $this->database->table('roles')->insertGetId(['key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1] + $times);
        $this->ids['department'] = $this->database->table('departments')->insertGetId([
            'code' => 'RESTKT', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations', 'status' => 'active', 'display_order' => 1,
        ] + $times);
        $this->ids['user'] = $this->database->table('users')->insertGetId([
            'account_code' => 'CR-RESTKT1', 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'must_change_password' => 0,
            'current_department_id' => $this->ids['department'], 'current_role_id' => $roleId, 'status' => 'active',
        ] + $times);
        $this->ids['supplier'] = $this->database->table('reservation_suppliers')->insertGetId($this->supplier());
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function supplier(array $overrides = []): array
    {
        return array_replace([
            'name_ar' => 'مورد الطيران', 'name_en' => 'Air supplier', 'normalized_name' => 'مورد الطيران', 'status' => 'active',
            'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ], $overrides);
    }

    private function ticket(array $overrides = []): array
    {
        return $this->resolve(array_replace([
            'public_id' => 'TKT-'.(++$this->sequence), 'creator_user_id' => '@user', 'department_id' => '@department',
            'operation_type' => 'issued', 'payment_status' => 'cash_payment', 'cash_location' => 'syria',
            'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل نقدي', 'passenger_name' => 'Ali Hassan',
            'supplier_id' => '@supplier', 'supplier_name_snapshot' => 'مورد الطيران', 'pnr' => 'AB12CD', 'flight_at_utc' => self::FLIGHT,
            'currency' => 'USD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only',
            'total_sale_amount' => '500.000', 'total_cost_amount' => '420.500', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000',
            'notes' => null, 'version' => 1, 'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ], $overrides));
    }

    private function ticketId(array $overrides = []): int
    {
        return $this->database->table('air_tickets')->insertGetId($this->ticket($overrides));
    }

    /** A per_category ticket for two adults and one child. */
    private function perCategoryTicketId(): int
    {
        return $this->ticketId([
            'fare_mode' => 'per_category', 'adult_count' => 2, 'child_count' => 1,
            'total_sale_amount' => '276.250', 'total_cost_amount' => '230.000',
        ]);
    }

    private function line(int $ticketId, array $overrides = []): array
    {
        return $this->resolve(array_replace([
            'air_ticket_id' => $ticketId, 'fare_mode' => 'per_category', 'passenger_category' => 'adult', 'passenger_count_snapshot' => 2,
            'unit_sale_amount' => '100.500', 'unit_cost_amount' => '80.000', 'line_sale_amount' => '201.000', 'line_cost_amount' => '160.000',
        ], $overrides));
    }

    /** '@fixture' resolves to a fixture id; '#table' resolves to an id that does not exist in that table. */
    private function resolve(array $values): array
    {
        return array_map(fn ($value) => match (true) {
            is_string($value) && str_starts_with($value, '@') => $this->ids[substr($value, 1)],
            is_string($value) && str_starts_with($value, '#') => (int) $this->database->table(substr($value, 1))->max('id') + 1000,
            default => $value,
        }, $values);
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid row was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0), $error->getMessage());
        }
    }

    private function assertStored(string $table, int $id, array $row): void
    {
        $stored = (array) $this->database->table($table)->where('id', $id)->first();
        foreach ($row as $column => $value) {
            $this->assertSame($value === null ? null : (string) $value, $stored[$column] === null ? null : (string) $stored[$column], $column);
        }
    }

    public function test_storage_contract_matches_columns_types_and_no_defaults(): void
    {
        $id = ['bigint(20) unsigned', 'NO', null, ''];
        $pk = ['bigint(20) unsigned', 'NO', null, 'auto_increment'];
        $money = ['decimal(18,3)', 'NO', null, ''];
        $bin = fn (int $length, string $null = 'NO') => ["varchar($length)", $null, 'utf8mb4_bin', ''];
        $text = fn (int $length, string $null = 'NO') => ["varchar($length)", $null, 'utf8mb4_unicode_ci', ''];
        $time = ['datetime(6)', 'NO', null, ''];
        $expected = [
            'reservation_suppliers' => [
                'id' => $pk, 'name_ar' => $text(190), 'name_en' => $text(190, 'YES'), 'normalized_name' => $bin(190), 'status' => $bin(20),
                'created_at' => $time, 'updated_at' => $time,
            ],
            'air_tickets' => [
                'id' => $pk, 'public_id' => $bin(120), 'creator_user_id' => $id, 'department_id' => $id, 'operation_type' => $bin(20),
                'payment_status' => $bin(20), 'cash_location' => $bin(20, 'YES'),
                'cash_method' => ['varchar(10)', 'YES', 'ascii_bin', ''], 'cash_channel' => ['varchar(10)', 'YES', 'ascii_bin', ''],
                'customer_type' => $bin(30), 'agent_rep_name' => $text(190, 'YES'),
                'customer_name' => $text(190, 'YES'), 'passenger_name' => $text(190), 'supplier_id' => $id, 'supplier_name_snapshot' => $text(190),
                'pnr' => $text(50), 'booking_reference' => $text(50, 'YES'), 'flight_at_utc' => $time, 'currency' => ['char(3)', 'NO', 'utf8mb4_bin', ''], 'adult_count' => $id,
                'child_count' => $id, 'infant_count' => $id, 'fare_mode' => $bin(20), 'total_sale_amount' => $money, 'total_cost_amount' => $money,
                'refund_to_customer' => $money, 'refund_from_supplier' => $money, 'notes' => ['text', 'YES', 'utf8mb4_unicode_ci', ''],
                'version' => $id, 'creation_command_id' => ['bigint(20) unsigned', 'YES', null, ''], 'created_at' => $time, 'updated_at' => $time,
            ],
            'ticket_fare_lines' => [
                'id' => $pk, 'air_ticket_id' => $id, 'fare_mode' => $bin(20), 'passenger_category' => $bin(10), 'passenger_count_snapshot' => $id,
                'unit_sale_amount' => $money, 'unit_cost_amount' => $money, 'line_sale_amount' => $money, 'line_cost_amount' => $money,
            ],
        ];
        foreach ($expected as $table => $columns) {
            $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION], $table);
            $actual = [];
            foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]) as $column) {
                $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $column->COLLATION_NAME, $column->EXTRA];
                // Every business value is written explicitly by the future command; nothing may silently default.
                $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL', "$table.$column->COLUMN_NAME");
            }
            ksort($actual);
            ksort($columns);
            $this->assertSame($columns, $actual, $table);
        }
    }

    public function test_indexes_restrictive_foreign_keys_and_named_checks_match_contract(): void
    {
        $expected = [
            'reservation_suppliers' => [
                'PRIMARY:0' => ['id'],
                'reservation_suppliers_normalized_name_unique:0' => ['normalized_name'],
                'reservation_suppliers_status_name_id_index:1' => ['status', 'normalized_name', 'id'],
            ],
            'air_tickets' => [
                'PRIMARY:0' => ['id'],
                'air_tickets_public_id_unique:0' => ['public_id'],
                'air_tickets_creation_command_unique:0' => ['creation_command_id'],
                'air_tickets_id_fare_mode_unique:0' => ['id', 'fare_mode'],
                'air_tickets_creator_created_index:1' => ['creator_user_id', 'created_at', 'id'],
                'air_tickets_department_created_index:1' => ['department_id', 'created_at', 'id'],
                'air_tickets_department_operation_created_index:1' => ['department_id', 'operation_type', 'created_at', 'id'],
                'air_tickets_pnr_created_index:1' => ['pnr', 'created_at', 'id'],
                'air_tickets_booking_reference_created_index:1' => ['booking_reference', 'created_at', 'id'],
                'air_tickets_supplier_created_index:1' => ['supplier_id', 'created_at'],
                'air_tickets_flight_index:1' => ['flight_at_utc', 'id'],
            ],
            'ticket_fare_lines' => [
                'PRIMARY:0' => ['id'],
                'ticket_fare_lines_ticket_category_unique:0' => ['air_ticket_id', 'passenger_category'],
                'ticket_fare_lines_ticket_mode_index:1' => ['air_ticket_id', 'fare_mode'],
            ],
        ];
        foreach ($expected as $table => $keys) {
            $indexes = [];
            foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $index) {
                $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
            }
            // Every foreign key is backed by an explicit key, so InnoDB generates no extra index.
            ksort($indexes, SORT_STRING);
            ksort($keys, SORT_STRING);
            $this->assertSame($keys, $indexes, $table);
        }

        $references = $this->database->select("SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS columns, k.REFERENCED_TABLE_NAME, GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS referenced, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME IN ('reservation_suppliers', 'air_tickets', 'ticket_fare_lines') AND k.REFERENCED_TABLE_NAME IS NOT NULL GROUP BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE, r.UPDATE_RULE ORDER BY BINARY k.CONSTRAINT_NAME");
        $this->assertSame([
            ['air_tickets', 'air_tickets_creation_command_foreign', 'creation_command_id', 'command_attempts', 'id', 'RESTRICT', 'RESTRICT'],
            ['air_tickets', 'air_tickets_creator_foreign', 'creator_user_id', 'users', 'id', 'RESTRICT', 'RESTRICT'],
            ['air_tickets', 'air_tickets_department_foreign', 'department_id', 'departments', 'id', 'RESTRICT', 'RESTRICT'],
            ['air_tickets', 'air_tickets_supplier_foreign', 'supplier_id', 'reservation_suppliers', 'id', 'RESTRICT', 'RESTRICT'],
            ['ticket_fare_lines', 'ticket_fare_lines_ticket_mode_foreign', 'air_ticket_id,fare_mode', 'air_tickets', 'id,fare_mode', 'RESTRICT', 'RESTRICT'],
        ], array_map(fn ($reference) => array_values((array) $reference), $references));

        $checks = array_map(fn ($check) => $check->CONSTRAINT_NAME, $this->database->select("SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('reservation_suppliers', 'air_tickets', 'ticket_fare_lines') AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY CONSTRAINT_NAME"));
        $this->assertSame([
            'chk_air_tickets_agent_rep_name', 'chk_air_tickets_amounts', 'chk_air_tickets_booking_reference', 'chk_air_tickets_cash_detail', 'chk_air_tickets_cash_location', 'chk_air_tickets_counts',
            'chk_air_tickets_currency', 'chk_air_tickets_customer_name', 'chk_air_tickets_customer_type', 'chk_air_tickets_fare_mode',
            'chk_air_tickets_notes', 'chk_air_tickets_operation_amounts', 'chk_air_tickets_operation_type', 'chk_air_tickets_passenger_name',
            'chk_air_tickets_payment_status', 'chk_air_tickets_pnr', 'chk_air_tickets_public_id', 'chk_air_tickets_supplier_name_snapshot',
            'chk_air_tickets_version',
            'chk_reservation_suppliers_name_ar', 'chk_reservation_suppliers_name_en', 'chk_reservation_suppliers_normalized_name', 'chk_reservation_suppliers_status',
            'chk_ticket_fare_lines_amounts', 'chk_ticket_fare_lines_category', 'chk_ticket_fare_lines_count', 'chk_ticket_fare_lines_fare_mode',
            'chk_ticket_fare_lines_line_totals',
        ], $checks);
    }

    public static function invalidSuppliers(): array
    {
        return [
            'capitalized status' => [['status' => 'Active'], 4025],
            'unknown status' => [['status' => 'archived'], 4025],
            'blank arabic name' => [['name_ar' => '  '], 4025],
            'null arabic name' => [['name_ar' => null], 1048],
            'blank english name' => [['name_en' => ''], 4025],
            'empty normalized name' => [['normalized_name' => ''], 4025],
            'padded normalized name' => [['normalized_name' => ' مورد'], 4025],
            'name over 190 characters' => [['name_ar' => str_repeat('م', 191)], 1406],
            'duplicate normalized name' => [['name_ar' => 'آخر'], 1062],
        ];
    }

    #[DataProvider('invalidSuppliers')]
    public function test_invalid_suppliers_are_rejected(array $overrides, int $code): void
    {
        $this->assertRejected(fn () => $this->database->table('reservation_suppliers')->insert($this->supplier($overrides)), $code);
    }

    public static function validTickets(): array
    {
        return [
            'issued for a cash customer' => [[]],
            'account without receipt' => [['payment_status' => 'on_account', 'cash_location' => null]],
            'Syria transfer' => [['cash_method' => 'transfer', 'cash_channel' => 'sham_cash']],
            'change on installment' => [['operation_type' => 'change', 'payment_status' => 'installment', 'cash_location' => null]],
            'split by an agency keeping its customer name' => [['operation_type' => 'split', 'cash_location' => 'erbil'] + self::AGENCY],
            'agency without a customer name' => [['customer_name' => null, 'currency' => 'IQD'] + self::AGENCY],
            'ordinary per category' => [['fare_mode' => 'per_category', 'currency' => 'SYP', 'cash_location' => 'uae']],
            'full refund' => [self::REFUND],
            'partial refund by an agency on installment' => [array_merge(self::REFUND, self::AGENCY, ['operation_type' => 'partial_refund', 'payment_status' => 'installment', 'cash_location' => null])],
            'refund with zero amounts' => [array_merge(self::REFUND, ['refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000'])],
            'maximum counts and amounts' => [['adult_count' => self::MAX_COUNT, 'child_count' => self::MAX_COUNT, 'infant_count' => self::MAX_COUNT, 'total_sale_amount' => '999999999999999.999']],
            'only an infant' => [['adult_count' => 0, 'infant_count' => 1, 'currency' => 'JOD']],
            'column-length text' => [['customer_name' => str_repeat('ع', 190), 'passenger_name' => str_repeat("\u{E9}", 190), 'pnr' => str_repeat('a', 50), 'supplier_name_snapshot' => str_repeat('م', 190), 'notes' => str_repeat('ع', 32767).'a']],
            'booking reference beside the pnr' => [['booking_reference' => str_repeat('b', 50)]],
            'loss and later version' => [['total_sale_amount' => '1.000', 'total_cost_amount' => '2.000', 'version' => 7, 'currency' => 'AED']],
        ];
    }

    #[DataProvider('validTickets')]
    public function test_valid_tickets_are_stored_exactly(array $overrides): void
    {
        $row = $this->ticket($overrides);
        $this->assertStored('air_tickets', $this->database->table('air_tickets')->insertGetId($row), $row);
    }

    public static function invalidTickets(): array
    {
        $long = fn (string $char, int $length) => str_repeat($char, $length);

        return [
            'capitalized operation' => [['operation_type' => 'Issued'], 4025],
            'unknown operation' => [['operation_type' => 'void'], 4025],
            'unknown payment' => [['payment_status' => 'cash'], 4025],
            'capitalized customer type' => [['customer_type' => 'Cash_customer'], 4025],
            'lowercase currency' => [['currency' => 'usd'], 4025],
            'unsupported currency' => [['currency' => 'EUR'], 4025],
            'capitalized fare mode' => [['fare_mode' => 'TOTAL_ONLY'], 4025],
            'foreign channel' => [['cash_method' => 'transfer', 'cash_channel' => 'fib'], 4025],
            'channel without method' => [['cash_channel' => 'hawala'], 4025],
            'cash without location' => [['cash_location' => null], 4025],
            'cash with capitalized location' => [['cash_location' => 'Syria'], 4025],
            'installment with location' => [['payment_status' => 'installment'], 4025],
            'agency without agent name' => [['customer_type' => 'agent_representative'], 4025],
            'agency with blank agent name' => [['agent_rep_name' => '   '] + self::AGENCY, 4025],
            'cash customer with agent name' => [['agent_rep_name' => 'وكيل'], 4025],
            'cash customer without name' => [['customer_name' => null], 4025],
            'agency with blank customer name' => [['customer_name' => ' '] + self::AGENCY, 4025],
            'blank passenger' => [['passenger_name' => ' '], 4025],
            'null passenger' => [['passenger_name' => null], 1048],
            'blank pnr' => [['pnr' => ''], 4025],
            'null pnr' => [['pnr' => null], 1048],
            'pnr over 50 characters' => [['pnr' => $long('A', 51)], 1406],
            'blank booking reference' => [['booking_reference' => '  '], 4025],
            'booking reference over 50 characters' => [['booking_reference' => $long('B', 51)], 1406],
            'passenger over 190 characters' => [['passenger_name' => $long("\u{E9}", 191)], 1406],
            'blank supplier snapshot' => [['supplier_name_snapshot' => ' '], 4025],
            'public id prefix only' => [['public_id' => 'TKT-'], 4025],
            'lowercase public id prefix' => [['public_id' => 'tkt-1'], 4025],
            'public id with space' => [['public_id' => 'TKT- 1'], 4025],
            'public id without prefix' => [['public_id' => '1'], 4025],
            'no passengers' => [['adult_count' => 0], 4025],
            'count above arithmetic bound' => [['adult_count' => self::MAX_COUNT + 1], 4025],
            'negative count' => [['child_count' => -1], 1264],
            'negative sale' => [['total_sale_amount' => '-0.001'], 4025],
            'negative refund' => [array_merge(self::REFUND, ['refund_to_customer' => '-1.000']), 4025],
            'amount above DECIMAL(18,3)' => [['total_cost_amount' => '1000000000000000.000'], 1264],
            'ordinary with customer refund' => [['refund_to_customer' => '0.001'], 4025],
            'ordinary with supplier refund' => [['operation_type' => 'split', 'refund_from_supplier' => '1.000'], 4025],
            'refund with sale' => [array_merge(self::REFUND, ['total_sale_amount' => '1.000']), 4025],
            'refund with cost' => [array_merge(self::REFUND, ['operation_type' => 'partial_refund', 'total_cost_amount' => '1.000']), 4025],
            'refund per category' => [array_merge(self::REFUND, ['fare_mode' => 'per_category']), 4025],
            'version zero' => [['version' => 0], 4025],
            'blank notes' => [['notes' => '  '], 4025],
            'null payment' => [['payment_status' => null], 1048],
            'null flight time' => [['flight_at_utc' => null], 1048],
            'impossible flight time' => [['flight_at_utc' => '2026-02-30 10:00:00'], 1292],
            'missing creator' => [['creator_user_id' => '#users'], 1452],
            'missing department' => [['department_id' => '#departments'], 1452],
            'missing supplier' => [['supplier_id' => '#reservation_suppliers'], 1452],
        ];
    }

    #[DataProvider('invalidTickets')]
    public function test_invalid_tickets_are_rejected_with_exact_error(array $overrides, int $code): void
    {
        $before = $this->database->table('air_tickets')->count();
        $this->assertRejected(fn () => $this->database->table('air_tickets')->insert($this->ticket($overrides)), $code);
        $this->assertSame($before, $this->database->table('air_tickets')->count());
    }

    public function test_every_operation_shares_a_pnr_without_parent_and_public_ids_are_unique(): void
    {
        foreach (['issued', 'change', 'split'] as $operation) {
            $this->ticketId(['operation_type' => $operation]);
        }
        foreach (['full_refund', 'partial_refund'] as $operation) {
            $this->ticketId(array_merge(self::REFUND, ['operation_type' => $operation]));
        }
        $this->assertSame(5, $this->database->table('air_tickets')->where('pnr', 'AB12CD')->count());
        $this->assertRejected(fn () => $this->ticketId(['public_id' => 'TKT-1']), 1062);
        // Public IDs compare exactly; ordinary and refund records never share one.
        $this->assertRejected(fn () => $this->ticketId(array_merge(self::REFUND, ['public_id' => 'TKT-5'])), 1062);
        // TKT-PDF-INTAKE: like the PNR, a booking reference may repeat across tickets.
        $this->ticketId(['booking_reference' => '774412']);
        $this->ticketId(array_merge(self::REFUND, ['booking_reference' => '774412']));
        $this->assertSame(2, $this->database->table('air_tickets')->where('booking_reference', '774412')->count());
    }

    public function test_receipt_rollback_refuses_to_lose_a_transfer(): void
    {
        $legacy = $this->ticketId();
        $new = $this->ticketId(['cash_method' => 'transfer', 'cash_channel' => 'sham_cash']);
        $migration = require base_path('database/migrations/2026_12_28_000095_add_reservation_cash_details.php');
        try {
            $migration->down();
            $this->fail('Rollback must refuse recorded receipts.');
        } catch (RuntimeException $error) {
            $this->assertSame('Reservation receipt data exists. Rollback refused.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertNull($this->database->table('air_tickets')->where('id', $legacy)->value('cash_method'));
        $this->assertSame('sham_cash', $this->database->table('air_tickets')->where('id', $new)->value('cash_channel'));
    }

    public function test_booking_reference_rollback_refuses_to_lose_recorded_references(): void
    {
        // Every ticket saved without one keeps NULL; nothing is backfilled from the PNR.
        $legacy = $this->ticketId();
        $this->assertNull($this->database->table('air_tickets')->where('id', $legacy)->value('booking_reference'));
        $this->ticketId(['booking_reference' => '774412']);

        $migration = require base_path('database/migrations/2026_11_17_000074_add_booking_reference_to_air_tickets.php');
        try {
            $migration->down();
            $this->fail('Rollback must refuse tickets that record a booking reference.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Refusing rollback of booking references', $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertSame(1, (int) $this->database->selectOne("SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'air_tickets' AND COLUMN_NAME = 'booking_reference'")->c);
    }

    public function test_per_category_lines_store_exact_products_once_per_category(): void
    {
        $ticket = $this->perCategoryTicketId();
        $lines = [
            $this->line($ticket),
            $this->line($ticket, ['passenger_category' => 'child', 'passenger_count_snapshot' => 1, 'unit_sale_amount' => '75.250', 'unit_cost_amount' => '70.000', 'line_sale_amount' => '75.250', 'line_cost_amount' => '70.000']),
        ];
        foreach ($lines as $line) {
            $this->assertStored('ticket_fare_lines', $this->database->table('ticket_fare_lines')->insertGetId($line), $line);
        }
        $this->assertRejected(fn () => $this->database->table('ticket_fare_lines')->insert($this->line($ticket)), 1062);

        // The product is exact at the arithmetic bound: no rounding or overflow is tolerated.
        $bound = $this->ticketId(['fare_mode' => 'per_category', 'adult_count' => 0, 'infant_count' => self::MAX_COUNT]);
        $extreme = $this->line($bound, [
            'passenger_category' => 'infant', 'passenger_count_snapshot' => self::MAX_COUNT, 'unit_sale_amount' => '0.001', 'unit_cost_amount' => '0.000',
            'line_sale_amount' => '999999999999999.999', 'line_cost_amount' => '0.000',
        ]);
        $this->assertStored('ticket_fare_lines', $this->database->table('ticket_fare_lines')->insertGetId($extreme), $extreme);
    }

    public static function invalidLines(): array
    {
        return [
            'sale off by one thousandth' => [['line_sale_amount' => '201.001'], 4025],
            'cost not multiplied' => [['line_cost_amount' => '80.000'], 4025],
            'zero count' => [['passenger_count_snapshot' => 0, 'line_sale_amount' => '0.000', 'line_cost_amount' => '0.000'], 4025],
            'count above arithmetic bound' => [['passenger_count_snapshot' => self::MAX_COUNT + 1], 4025],
            'negative unit' => [['unit_cost_amount' => '-80.000', 'line_cost_amount' => '-160.000'], 4025],
            'capitalized category' => [['passenger_category' => 'Adult'], 4025],
            'unknown category' => [['passenger_category' => 'senior'], 4025],
            'total_only discriminator' => [['fare_mode' => 'total_only'], 4025],
            'missing ticket' => [['air_ticket_id' => '#air_tickets'], 1452],
            'null ticket' => [['air_ticket_id' => null], 1048],
        ];
    }

    #[DataProvider('invalidLines')]
    public function test_invalid_lines_are_rejected_with_exact_error(array $overrides, int $code): void
    {
        $ticket = $this->perCategoryTicketId();
        $this->assertRejected(fn () => $this->database->table('ticket_fare_lines')->insert($this->line($ticket, $overrides)), $code);
        $this->assertSame(0, $this->database->table('ticket_fare_lines')->where('air_ticket_id', $ticket)->count());
    }

    public function test_lines_cannot_attach_to_total_only_or_refund_tickets_or_move_their_parent_mode(): void
    {
        $totalOnly = $this->ticketId();
        $refund = $this->ticketId(self::REFUND);
        $this->assertRejected(fn () => $this->database->table('ticket_fare_lines')->insert($this->line($totalOnly)), 1452);
        $this->assertRejected(fn () => $this->database->table('ticket_fare_lines')->insert($this->line($refund)), 1452);

        $ticket = $this->perCategoryTicketId();
        $this->database->table('ticket_fare_lines')->insert($this->line($ticket));
        $this->assertRejected(fn () => $this->database->table('air_tickets')->where('id', $ticket)->update(['fare_mode' => 'total_only']), 1451);
        $this->assertRejected(fn () => $this->database->table('air_tickets')->where('id', $ticket)->delete(), 1451);
        // Refund rules still hold for the parent itself.
        $this->assertRejected(fn () => $this->database->table('air_tickets')->where('id', $totalOnly)->update(['operation_type' => 'full_refund']), 4025);
    }

    public function test_schema_does_not_prove_line_agreement_or_supplier_activity(): void
    {
        // Documented limit: the future locked create command must refuse both rows below; the schema alone accepts them.
        $ticket = $this->perCategoryTicketId();
        $line = $this->line($ticket, ['passenger_count_snapshot' => 5, 'line_sale_amount' => '502.500', 'line_cost_amount' => '400.000']);
        $this->assertTrue($this->database->table('ticket_fare_lines')->insert($line));
        $this->database->table('reservation_suppliers')->where('id', $this->ids['supplier'])->update(['status' => 'inactive']);
        $this->assertGreaterThan(0, $this->ticketId());
    }

    public function test_supplier_snapshot_is_kept_after_rename_or_deactivation(): void
    {
        $ticket = $this->ticketId();
        $this->assertSame(1, $this->database->table('reservation_suppliers')->where('id', $this->ids['supplier'])->update([
            'name_ar' => 'اسم جديد', 'name_en' => null, 'normalized_name' => 'اسم جديد', 'status' => 'inactive', 'updated_at' => '2026-10-27 07:00:00.000000',
        ]));
        $this->assertSame('مورد الطيران', $this->database->table('air_tickets')->where('id', $ticket)->value('supplier_name_snapshot'));
    }

    public function test_parents_are_restricted_not_cascaded(): void
    {
        $ticket = $this->ticketId();
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->ids['user'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->ids['user'])->update(['id' => $this->ids['user'] + 1000]), 1451);
        $this->assertRejected(fn () => $this->database->table('reservation_suppliers')->where('id', $this->ids['supplier'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('reservation_suppliers')->where('id', $this->ids['supplier'])->update(['id' => $this->ids['supplier'] + 1000]), 1451);
        // The fixture department is also the user's; a second department referenced only by a ticket proves the ticket blocks it.
        $this->ids['other_department'] = $this->database->table('departments')->insertGetId([
            'code' => 'RESTKX', 'name_ar' => 'قسم آخر', 'name_en' => 'Other', 'status' => 'active', 'display_order' => 2,
            'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ]);
        $other = $this->ticketId(['department_id' => '@other_department']);
        $this->assertRejected(fn () => $this->database->table('departments')->where('id', $this->ids['other_department'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('departments')->where('id', $this->ids['other_department'])->update(['id' => $this->ids['other_department'] + 1000]), 1451);
        $this->assertSame(2, $this->database->table('air_tickets')->whereIn('id', [$ticket, $other])->count());
    }

    public static function migrations(): array
    {
        return [
            'fare lines' => ['2026_10_26_000048_create_ticket_fare_lines_table.php', 'Refusing rollback of populated ticket fare lines.'],
            'air tickets' => ['2026_10_26_000047_create_air_tickets_table.php', 'Refusing rollback of populated air tickets.'],
            'suppliers' => ['2026_10_26_000046_create_reservation_suppliers_table.php', 'Refusing rollback of populated reservation suppliers.'],
        ];
    }

    #[DataProvider('migrations')]
    public function test_populated_reverse_migration_refuses_before_ddl(string $file, string $message): void
    {
        $ticket = $this->perCategoryTicketId();
        $this->database->table('ticket_fare_lines')->insert($this->line($ticket));
        $migration = require database_path('migrations/'.$file);
        try {
            $migration->down();
            $this->fail('Populated reservation table rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
        }
        $this->assertSame([1, 1, 1], [
            $this->database->table('ticket_fare_lines')->count(), $this->database->table('air_tickets')->count(), $this->database->table('reservation_suppliers')->count(),
        ]);
        $this->assertSame(1, $this->database->transactionLevel());
    }
}
