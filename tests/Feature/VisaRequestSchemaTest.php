<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class VisaRequestSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-17 00:00:00.123456';

    private const STATUSES = ['submitted', 'under_review', 'issued', 'rejected', 'rejected_non_refundable', 'cancelled'];

    /** @var array<string, int> */
    private array $ids = [];

    private int $publicNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Visa request schema requires isolated MariaDB CI.');
        }
        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'));
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'));
        config()->set('database.connections.mariadb', array_merge(config('database.connections.mariadb'), [
            'url' => null, 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'crm_ci_test',
            'username' => getenv('CRM_MARIADB_USERNAME'), 'password' => getenv('CRM_MARIADB_PASSWORD'),
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]));
        DB::purge('mariadb');
        $this->database = DB::connection('mariadb');
        $this->database->beginTransaction();
        $this->createFixtures();
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function createFixtures(): void
    {
        $times = ['created_at' => self::CREATED, 'updated_at' => self::CREATED];
        $roleId = $this->database->table('roles')->where('key', 'employee')->value('id')
            ?? $this->database->table('roles')->insertGetId(['key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1] + $times);
        $this->ids['department'] = $this->database->table('departments')->insertGetId([
            'code' => 'VRSCHEMA', 'name_ar' => 'قسم اختبار', 'name_en' => 'Schema department', 'status' => 'active', 'display_order' => 1,
        ] + $times);
        $this->ids['user'] = $this->database->table('users')->insertGetId([
            'account_code' => 'CR-VRSCHEMA', 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'must_change_password' => 0,
            'current_department_id' => $this->ids['department'], 'current_role_id' => $roleId, 'status' => 'active',
        ] + $times);
        $catalog = fn (string $name, array $extra = []) => ['name_ar' => $name, 'name_en' => null, 'normalized_name' => $name, 'status' => 'active', 'display_order' => 1] + $extra + $times;
        $this->ids['country'] = $this->database->table('visa_countries')->insertGetId($catalog('دولة طلبات'));
        $this->ids['type'] = $this->database->table('visa_types')->insertGetId($catalog('سياحية', ['country_id' => $this->ids['country']]));
        $this->ids['service'] = $this->database->table('visa_services')->insertGetId($catalog('خدمة', ['country_id' => $this->ids['country'], 'requires_transport_route' => 0]));
        $this->ids['routeService'] = $this->database->table('visa_services')->insertGetId($catalog('نقل بري', ['country_id' => $this->ids['country'], 'requires_transport_route' => 1]));
        $this->ids['supplier'] = $this->database->table('visa_suppliers')->insertGetId($catalog('مورد'));
    }

    /** Values written as "@name" in data providers are replaced by fixture IDs created for this test. */
    private function resolve(array $values): array
    {
        return array_map(fn ($value) => is_string($value) && str_starts_with($value, '@') ? $this->ids[substr($value, 1)] : $value, $values);
    }

    private function request(string $shape = 'visa', array $overrides = []): array
    {
        $this->publicNumber++;
        $row = [
            'public_id' => sprintf('VIS-%06d', $this->publicNumber), 'creator_user_id' => $this->ids['user'], 'department_id' => $this->ids['department'],
            'request_mode' => 'visa', 'country_id' => $this->ids['country'], 'visa_type_id' => $this->ids['type'], 'service_id' => null,
            'supplier_id' => null, 'custom_supplier_name' => null,
            'country_name_ar_snapshot' => 'دولة طلبات', 'country_name_en_snapshot' => 'Country',
            'visa_type_name_ar_snapshot' => 'سياحية', 'visa_type_name_en_snapshot' => null,
            'service_name_ar_snapshot' => null, 'service_name_en_snapshot' => null,
            'supplier_name_ar_snapshot' => null, 'supplier_name_en_snapshot' => null,
            'requires_transport_route_snapshot' => 0, 'transport_from' => null, 'transport_to' => null,
            'payment_status' => 'cash_customer', 'cash_location' => null, 'cash_method' => null, 'cash_channel' => null,
            'customer_type' => 'regular_customer', 'customer_name' => 'عميل', 'phone' => null,
            'submission_date' => '2026-10-17', 'status' => 'submitted', 'currency_code' => 'USD',
            'sale_amount' => '100.000', 'cost_amount' => '40.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1, 'preparation_status' => 'preparing',
            'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ];
        $withoutType = ['visa_type_id' => null, 'visa_type_name_ar_snapshot' => null];
        $shapes = [
            'visa' => [],
            'service' => $withoutType + ['request_mode' => 'service', 'service_id' => $this->ids['service'], 'service_name_ar_snapshot' => 'خدمة'],
            'route' => $withoutType + [
                'request_mode' => 'service', 'service_id' => $this->ids['routeService'], 'service_name_ar_snapshot' => 'نقل بري',
                'requires_transport_route_snapshot' => 1, 'transport_from' => 'دمشق', 'transport_to' => 'عمان',
            ],
            'other' => $withoutType + ['request_mode' => 'other'],
            'otherWithoutCountry' => $withoutType + ['request_mode' => 'other', 'country_id' => null, 'country_name_ar_snapshot' => null, 'country_name_en_snapshot' => null],
        ];

        return array_replace($row, $shapes[$shape], $this->resolve($overrides));
    }

    private function insertRequest(string $shape = 'visa', array $overrides = []): int
    {
        return $this->database->table('visa_requests')->insertGetId($this->request($shape, $overrides));
    }

    private function traveler(int $requestId, array $overrides = []): array
    {
        return array_replace(['visa_request_id' => $requestId, 'passport_number' => 'n1234567', 'normalized_passport_number' => 'N1234567', 'display_order' => 1], $overrides);
    }

    private function version(int $requestId, array $overrides = []): array
    {
        return array_replace([
            'visa_request_id' => $requestId, 'version_number' => 1, 'approved_snapshot' => '{"request_mode":"visa"}',
            'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
            'approved_by_user_id' => $this->ids['user'], 'approved_at' => self::CREATED, 'locked_at' => null,
        ], $overrides);
    }

    private function transition(int $requestId, array $overrides = []): array
    {
        return array_replace([
            'visa_request_id' => $requestId, 'from_status' => null, 'to_status' => 'submitted', 'event_type' => 'created',
            'source_kind' => null, 'source_id' => null, 'actor_user_id' => $this->ids['user'], 'actor_role_snapshot' => 'employee',
            'reason' => null, 'occurred_at' => self::CREATED, 'command_id' => $this->command(),
        ], $overrides);
    }

    /** Each transition references its own real completed command (UNIQUE command_id). */
    private function command(): int
    {
        static $sequence = 0;
        $sequence++;

        return $this->database->table('command_attempts')->insertGetId([
            'actor_user_id' => $this->ids['user'], 'command_type' => 'visa_request.schema_test', 'scope_key' => 'new',
            'idempotency_key' => sprintf('schema-test-%012d', $sequence), 'payload_hash' => str_repeat('a', 64), 'state' => 'completed',
            'result_kind' => 'visa_request', 'result_id' => 1, 'created_at' => self::CREATED, 'completed_at' => self::CREATED,
        ]);
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid visa request row was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0), $error->getMessage());
        }
    }

    private function missingId(string $table): int
    {
        return (int) $this->database->table($table)->max('id') + 1000;
    }

    public function test_storage_contract_matches_request_tables(): void
    {
        $id = ['bigint(20) unsigned', 'NO', null];
        $ref = ['bigint(20) unsigned', 'YES', null];
        $name = ['varchar(120)', 'YES', 'utf8mb4_unicode_ci'];
        $time = ['datetime(6)', 'NO', null];
        $json = ['longtext', 'NO', '*'];
        $expected = [
            'visa_requests' => [
                'id' => $id, 'public_id' => ['varchar(24)', 'NO', 'ascii_bin'], 'creator_user_id' => $id, 'department_id' => $id,
                'request_mode' => ['varchar(10)', 'NO', 'ascii_bin'], 'country_id' => $ref, 'visa_type_id' => $ref, 'service_id' => $ref, 'supplier_id' => $ref,
                'custom_supplier_name' => $name, 'country_name_ar_snapshot' => $name, 'country_name_en_snapshot' => $name,
                'visa_type_name_ar_snapshot' => $name, 'visa_type_name_en_snapshot' => $name, 'service_name_ar_snapshot' => $name,
                'service_name_en_snapshot' => $name, 'supplier_name_ar_snapshot' => $name, 'supplier_name_en_snapshot' => $name,
                'requires_transport_route_snapshot' => ['tinyint(1)', 'NO', null], 'transport_from' => $name, 'transport_to' => $name,
                'payment_status' => ['varchar(20)', 'NO', 'ascii_bin'], 'cash_location' => ['varchar(10)', 'YES', 'ascii_bin'],
                'cash_method' => ['varchar(10)', 'YES', 'ascii_bin'], 'cash_channel' => ['varchar(10)', 'YES', 'ascii_bin'], 'customer_type' => ['varchar(30)', 'NO', 'ascii_bin'],
                'customer_name' => ['varchar(200)', 'NO', 'utf8mb4_unicode_ci'], 'phone' => ['varchar(40)', 'YES', 'utf8mb4_unicode_ci'],
                'submission_date' => ['date', 'NO', null], 'status' => ['varchar(32)', 'NO', 'ascii_bin'], 'currency_code' => ['varchar(8)', 'NO', 'ascii_bin'],
                'sale_amount' => ['decimal(18,3)', 'NO', null], 'cost_amount' => ['decimal(18,3)', 'NO', null],
                'refund_to_customer' => ['decimal(18,3)', 'YES', null], 'refund_from_supplier' => ['decimal(18,3)', 'YES', null],
                'initial_notes' => ['text', 'NO', 'utf8mb4_unicode_ci'], 'current_version' => ['int(10) unsigned', 'NO', null],
                'preparation_status' => ['varchar(16)', 'NO', 'ascii_bin'], 'created_at' => $time, 'updated_at' => $time,
            ],
            'visa_travelers' => [
                'id' => $id, 'visa_request_id' => $id, 'passport_number' => ['varchar(80)', 'NO', 'utf8mb4_unicode_ci'],
                'normalized_passport_number' => ['varchar(80)', 'NO', 'ascii_bin'], 'display_order' => ['tinyint(3) unsigned', 'NO', null],
            ],
            'visa_request_versions' => [
                'id' => $id, 'visa_request_id' => $id, 'version_number' => ['int(10) unsigned', 'NO', null],
                'approved_snapshot' => $json, 'traveler_passports_snapshot' => $json, 'attachment_ids_snapshot' => $json,
                'source_kind' => ['varchar(40)', 'NO', 'ascii_bin'], 'source_id' => $ref, 'approved_by_user_id' => $id,
                'approved_at' => $time, 'locked_at' => ['datetime(6)', 'YES', null],
            ],
            'visa_state_transitions' => [
                'id' => $id, 'visa_request_id' => $id, 'from_status' => ['varchar(32)', 'YES', 'ascii_bin'], 'to_status' => ['varchar(32)', 'NO', 'ascii_bin'],
                'event_type' => ['varchar(64)', 'NO', 'ascii_bin'], 'source_kind' => ['varchar(40)', 'YES', 'ascii_bin'], 'source_id' => $ref,
                'actor_user_id' => $id, 'actor_role_snapshot' => ['varchar(40)', 'NO', 'ascii_bin'], 'reason' => ['text', 'YES', 'utf8mb4_unicode_ci'],
                'occurred_at' => $time, 'command_id' => $id,
            ],
        ];
        foreach ($expected as $table => $columns) {
            $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION], $table);
            $actual = [];
            foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]) as $column) {
                $collation = ($columns[$column->COLUMN_NAME][2] ?? null) === '*' ? '*' : $column->COLLATION_NAME;
                $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $collation];
                // No column carries a default: required values must be written explicitly by the create service.
                $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL', "$table.$column->COLUMN_NAME");
                if ($column->IS_NULLABLE === 'NO') {
                    $this->assertNull($column->COLUMN_DEFAULT, "$table.$column->COLUMN_NAME");
                }
            }
            ksort($actual);
            ksort($columns);
            $this->assertSame($columns, $actual, $table);
        }
    }

    public function test_indexes_foreign_keys_and_named_checks_match_contract(): void
    {
        $expectedIndexes = [
            'visa_requests' => [
                'PRIMARY:0' => ['id'], 'visa_requests_public_id_unique:0' => ['public_id'],
                'visa_requests_creator_created_id_index:1' => ['creator_user_id', 'created_at', 'id'],
                'visa_requests_department_status_created_id_index:1' => ['department_id', 'status', 'created_at', 'id'],
                'visa_requests_country_id_index:1' => ['country_id'], 'visa_requests_visa_type_id_index:1' => ['visa_type_id'],
                'visa_requests_service_id_index:1' => ['service_id'], 'visa_requests_supplier_id_index:1' => ['supplier_id'],
            ],
            'visa_travelers' => [
                'PRIMARY:0' => ['id'], 'visa_travelers_request_passport_unique:0' => ['visa_request_id', 'normalized_passport_number'],
                'visa_travelers_request_order_unique:0' => ['visa_request_id', 'display_order'],
                'visa_travelers_passport_request_index:1' => ['normalized_passport_number', 'visa_request_id'],
            ],
            'visa_request_versions' => [
                'PRIMARY:0' => ['id'], 'visa_request_versions_request_version_unique:0' => ['visa_request_id', 'version_number'],
                'visa_request_versions_approved_by_index:1' => ['approved_by_user_id'],
            ],
            'visa_state_transitions' => [
                'PRIMARY:0' => ['id'], 'visa_state_transitions_request_occurred_id_index:1' => ['visa_request_id', 'occurred_at', 'id'],
                'visa_state_transitions_actor_index:1' => ['actor_user_id'], 'visa_state_transitions_command_unique:0' => ['command_id'],
            ],
        ];
        foreach ($expectedIndexes as $table => $expected) {
            $indexes = [];
            foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $index) {
                $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
            }
            ksort($indexes, SORT_STRING);
            ksort($expected, SORT_STRING);
            $this->assertSame($expected, $indexes, $table);
        }

        $references = $this->database->select("SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME IN ('visa_requests', 'visa_travelers', 'visa_request_versions', 'visa_state_transitions') AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY BINARY k.TABLE_NAME, BINARY k.COLUMN_NAME");
        $restrict = fn (string $table, string $column, string $target) => [$table, $column, $target, 'id', 'RESTRICT', 'RESTRICT'];
        $this->assertSame([
            $restrict('visa_request_versions', 'approved_by_user_id', 'users'),
            $restrict('visa_request_versions', 'visa_request_id', 'visa_requests'),
            $restrict('visa_requests', 'country_id', 'visa_countries'),
            $restrict('visa_requests', 'creator_user_id', 'users'),
            $restrict('visa_requests', 'department_id', 'departments'),
            $restrict('visa_requests', 'service_id', 'visa_services'),
            $restrict('visa_requests', 'supplier_id', 'visa_suppliers'),
            $restrict('visa_requests', 'visa_type_id', 'visa_types'),
            $restrict('visa_state_transitions', 'actor_user_id', 'users'),
            $restrict('visa_state_transitions', 'command_id', 'command_attempts'),
            $restrict('visa_state_transitions', 'visa_request_id', 'visa_requests'),
            $restrict('visa_travelers', 'visa_request_id', 'visa_requests'),
        ], array_map(fn ($reference) => array_values((array) $reference), $references));

        $checks = $this->database->select("SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('visa_requests', 'visa_travelers', 'visa_request_versions', 'visa_state_transitions') AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY TABLE_NAME, BINARY CONSTRAINT_NAME");
        $named = [];
        foreach ($checks as $check) {
            $named[$check->TABLE_NAME][] = $check->CONSTRAINT_NAME;
        }
        $prefixed = fn (string $prefix, array $names) => array_map(fn ($name) => "chk_{$prefix}_$name", $names);
        $this->assertSame([
            'visa_request_versions' => $prefixed('visa_request_versions', ['approved_snapshot', 'attachments_snapshot', 'number', 'source_id', 'source_kind', 'travelers_snapshot']),
            'visa_requests' => $prefixed('visa_requests', [
                'amounts', 'cash_detail', 'cash_location', 'country_snapshot', 'currency', 'current_version', 'custom_supplier', 'customer_name', 'customer_type', 'initial_notes',
                'mode', 'payment_status', 'phone', 'preparation_status', 'public_id', 'refund', 'route', 'service_snapshot', 'status', 'supplier_choice', 'supplier_snapshot', 'visa_type_snapshot',
            ]),
            'visa_state_transitions' => $prefixed('visa_state_transitions', ['actor_role', 'event_type', 'path', 'reason', 'source', 'to_status']),
            'visa_travelers' => $prefixed('visa_travelers', ['display_order', 'normalized_passport', 'passport_number']),
        ], $named);
    }

    public static function validRequestShapes(): array
    {
        return [
            'visa with english snapshot' => ['visa', []],
            'visa with managed supplier' => ['visa', ['supplier_id' => '@supplier', 'supplier_name_ar_snapshot' => 'مورد', 'supplier_name_en_snapshot' => 'Supplier']],
            'visa with custom supplier' => ['visa', ['custom_supplier_name' => 'مورد خارجي']],
            'plain service' => ['service', []],
            'route service' => ['route', ['phone' => '+963 11 000']],
            'other with optional country' => ['other', []],
            'other without country' => ['otherWithoutCountry', []],
            'installment agent in another currency and later status' => ['visa', ['payment_status' => 'installment', 'customer_type' => 'agent_representative', 'currency_code' => 'JOD', 'status' => 'rejected_non_refundable', 'current_version' => 3, 'preparation_status' => 'ready']],
            'new cash in syria' => ['visa', ['cash_location' => 'syria']],
            'new cash in erbil for an agency' => ['visa', ['cash_location' => 'erbil', 'customer_type' => 'agency']],
            'new cash in uae' => ['service', ['cash_location' => 'uae']],
            'new on account agency without location' => ['visa', ['payment_status' => 'on_account', 'customer_type' => 'agency']],
            'new on account customer without location' => ['other', ['payment_status' => 'on_account']],
            'historical cash with unknown location' => ['visa', ['cash_location' => null]],
            'historical cash with location and unrecorded method' => ['visa', ['cash_location' => 'erbil']],
            'syria cash' => ['visa', ['cash_location' => 'syria', 'cash_method' => 'cash']],
            'syria sham cash transfer' => ['visa', ['cash_location' => 'syria', 'cash_method' => 'transfer', 'cash_channel' => 'sham_cash']],
            'syria hawala transfer' => ['visa', ['cash_location' => 'syria', 'cash_method' => 'transfer', 'cash_channel' => 'hawala']],
            'erbil cash' => ['visa', ['cash_location' => 'erbil', 'cash_method' => 'cash']],
            'erbil fib transfer' => ['visa', ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'fib']],
            'erbil super qi transfer' => ['visa', ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'super_qi']],
            'erbil hawala transfer' => ['visa', ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'hawala']],
            'uae cash' => ['visa', ['cash_location' => 'uae', 'cash_method' => 'cash']],
            'uae bank' => ['visa', ['cash_location' => 'uae', 'cash_method' => 'bank']],
            'historical installment customer' => ['visa', ['payment_status' => 'installment', 'customer_type' => 'regular_customer']],
            'cash agent representative' => ['visa', ['customer_type' => 'agent_representative']],
        ];
    }

    #[DataProvider('validRequestShapes')]
    public function test_valid_request_shapes_are_stored(string $shape, array $overrides): void
    {
        $row = $this->request($shape, $overrides);
        $id = $this->database->table('visa_requests')->insertGetId($row);
        $stored = (array) $this->database->table('visa_requests')->find($id);
        foreach (['request_mode', 'country_id', 'visa_type_id', 'service_id', 'supplier_id', 'custom_supplier_name', 'transport_from', 'transport_to', 'status', 'currency_code', 'preparation_status', 'payment_status', 'cash_location', 'cash_method', 'cash_channel', 'customer_type'] as $column) {
            $this->assertSame($row[$column] === null ? null : (string) $row[$column], $stored[$column] === null ? null : (string) $stored[$column], $column);
        }
    }

    public static function invalidRequests(): array
    {
        $noType = ['visa_type_id' => null, 'visa_type_name_ar_snapshot' => null];
        $noCountry = ['country_id' => null, 'country_name_ar_snapshot' => null, 'country_name_en_snapshot' => null];
        $service = ['service_id' => '@service', 'service_name_ar_snapshot' => 'خدمة'];
        $type = ['visa_type_id' => '@type', 'visa_type_name_ar_snapshot' => 'سياحية'];

        return [
            'visa without type' => ['visa', $noType, 4025],
            'visa without country' => ['visa', $noCountry, 4025],
            'visa with service' => ['visa', $service, 4025],
            'service without service' => ['service', ['service_id' => null, 'service_name_ar_snapshot' => null], 4025],
            'service without country' => ['service', $noCountry, 4025],
            'service with type' => ['service', $type, 4025],
            'other with type' => ['other', $type, 4025],
            'other with service' => ['other', $service, 4025],
            'unknown mode' => ['other', ['request_mode' => 'transport'], 4025],
            'padded mode' => ['other', ['request_mode' => 'other '], 4025],
            'mode case' => ['other', ['request_mode' => 'Other'], 4025],
            'missing mode' => ['visa', ['request_mode' => null], 1048],
            'reference without arabic snapshot' => ['visa', ['country_name_ar_snapshot' => null], 4025],
            'blank arabic snapshot' => ['visa', ['visa_type_name_ar_snapshot' => '   '], 4025],
            'empty english snapshot' => ['visa', ['country_name_en_snapshot' => ''], 4025],
            'snapshot without reference' => ['otherWithoutCountry', ['country_name_ar_snapshot' => 'دولة'], 4025],
            'english snapshot without reference' => ['otherWithoutCountry', ['country_name_en_snapshot' => 'Country'], 4025],
            'service snapshot without service' => ['visa', ['service_name_ar_snapshot' => 'خدمة'], 4025],
            'managed and custom supplier' => ['visa', ['supplier_id' => '@supplier', 'supplier_name_ar_snapshot' => 'مورد', 'custom_supplier_name' => 'آخر'], 4025],
            'supplier without snapshot' => ['visa', ['supplier_id' => '@supplier'], 4025],
            'supplier snapshot without supplier' => ['visa', ['supplier_name_ar_snapshot' => 'مورد'], 4025],
            'blank custom supplier' => ['visa', ['custom_supplier_name' => '  '], 4025],
            'route flag outside service' => ['visa', ['requires_transport_route_snapshot' => 1, 'transport_from' => 'دمشق', 'transport_to' => 'عمان'], 4025],
            'route without destination' => ['route', ['transport_to' => null], 4025],
            'route without origin' => ['route', ['transport_from' => null], 4025],
            'route blank endpoint' => ['route', ['transport_from' => ' '], 4025],
            'route same endpoints' => ['route', ['transport_from' => 'عمان'], 4025],
            'route same endpoints ignoring case' => ['route', ['transport_from' => 'Amman', 'transport_to' => 'amman'], 4025],
            'endpoints without route flag' => ['service', ['transport_from' => 'دمشق', 'transport_to' => 'عمان'], 4025],
            'non boolean route flag' => ['service', ['requires_transport_route_snapshot' => 2], 4025],
            'null route flag' => ['service', ['requires_transport_route_snapshot' => null], 1048],
            'unknown payment status' => ['visa', ['payment_status' => 'paid'], 4025],
            'padded payment status' => ['visa', ['payment_status' => 'installment '], 4025],
            'payment status case' => ['visa', ['payment_status' => 'Installment'], 4025],
            'unknown customer type' => ['visa', ['customer_type' => 'vip'], 4025],
            'customer type case' => ['visa', ['customer_type' => 'Regular_customer'], 4025],
            'padded on account' => ['visa', ['payment_status' => 'on_account '], 4025],
            'on account case' => ['visa', ['payment_status' => 'On_account'], 4025],
            'padded agency' => ['visa', ['customer_type' => 'agency '], 4025],
            'agency case' => ['visa', ['customer_type' => 'Agency'], 4025],
            'on account with cash location' => ['visa', ['payment_status' => 'on_account', 'cash_location' => 'syria'], 4025],
            'installment with cash location' => ['visa', ['payment_status' => 'installment', 'cash_location' => 'erbil'], 4025],
            'unknown cash location' => ['visa', ['cash_location' => 'amman'], 4025],
            'empty cash location' => ['visa', ['cash_location' => ''], 4025],
            'padded cash location' => ['visa', ['cash_location' => 'uae '], 4025],
            'leading space cash location' => ['visa', ['cash_location' => ' uae'], 4025],
            'cash location case' => ['visa', ['cash_location' => 'Syria'], 4025],
            'cash location over storage bound' => ['visa', ['cash_location' => 'syriasyrias'], 1406],
            'non ascii cash location' => ['visa', ['cash_location' => 'سوريا'], 1366],
            'cash method without location' => ['visa', ['cash_method' => 'cash'], 4025],
            'colon method faking a combination without location' => ['visa', ['cash_method' => 'syria:cash'], 4025],
            'channel without method' => ['visa', ['cash_location' => 'syria', 'cash_channel' => 'hawala'], 4025],
            // NULL truth table: a NULL method must never let a channel spell a recorded combination (CONCAT_WS-style bypass).
            'null method with cash as channel in syria' => ['visa', ['cash_location' => 'syria', 'cash_channel' => 'cash'], 4025],
            'null method with bank as channel in uae' => ['visa', ['cash_location' => 'uae', 'cash_channel' => 'bank'], 4025],
            'null method with transfer as channel in erbil' => ['visa', ['cash_location' => 'erbil', 'cash_channel' => 'transfer'], 4025],
            'null location and method with channel' => ['visa', ['cash_channel' => 'hawala'], 4025],
            'null location with transfer and channel' => ['visa', ['cash_method' => 'transfer', 'cash_channel' => 'hawala'], 4025],
            'empty channel on plain cash' => ['visa', ['cash_location' => 'syria', 'cash_method' => 'cash', 'cash_channel' => ''], 4025],
            'empty method' => ['visa', ['cash_location' => 'syria', 'cash_method' => ''], 4025],
            'on account null location with channel only' => ['visa', ['payment_status' => 'on_account', 'customer_type' => 'agency', 'cash_channel' => 'hawala'], 4025],
            'transfer without channel' => ['visa', ['cash_location' => 'syria', 'cash_method' => 'transfer'], 4025],
            'channel on plain cash' => ['visa', ['cash_location' => 'syria', 'cash_method' => 'cash', 'cash_channel' => 'hawala'], 4025],
            'erbil channel in syria' => ['visa', ['cash_location' => 'syria', 'cash_method' => 'transfer', 'cash_channel' => 'fib'], 4025],
            'syria channel in erbil' => ['visa', ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'sham_cash'], 4025],
            'transfer in uae' => ['visa', ['cash_location' => 'uae', 'cash_method' => 'transfer', 'cash_channel' => 'hawala'], 4025],
            'bank outside uae' => ['visa', ['cash_location' => 'erbil', 'cash_method' => 'bank'], 4025],
            'channel on uae bank' => ['visa', ['cash_location' => 'uae', 'cash_method' => 'bank', 'cash_channel' => 'hawala'], 4025],
            'cash method on account' => ['visa', ['payment_status' => 'on_account', 'customer_type' => 'agency', 'cash_method' => 'cash'], 4025],
            'cash method on installment' => ['visa', ['payment_status' => 'installment', 'cash_method' => 'cash'], 4025],
            'cash method case' => ['visa', ['cash_location' => 'uae', 'cash_method' => 'Bank'], 4025],
            'padded cash channel' => ['visa', ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'fib '], 4025],
            'unknown cash channel' => ['visa', ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'paypal'], 4025],
            'legacy pending manager status' => ['visa', ['status' => 'pending_manager'], 4025],
            'legacy approved status' => ['visa', ['status' => 'approved'], 4025],
            'padded status' => ['visa', ['status' => 'submitted '], 4025],
            'status case' => ['visa', ['status' => 'Submitted'], 4025],
            'lowercase currency' => ['visa', ['currency_code' => 'usd'], 4025],
            'padded currency' => ['visa', ['currency_code' => 'USD '], 4025],
            'padded short currency' => ['visa', ['currency_code' => 'US '], 4025],
            'unsupported currency' => ['visa', ['currency_code' => 'EUR'], 4025],
            'negative sale' => ['visa', ['sale_amount' => '-0.001'], 4025],
            'negative cost' => ['visa', ['cost_amount' => '-1.000'], 4025],
            'blank customer name' => ['visa', ['customer_name' => '  '], 4025],
            'empty phone' => ['visa', ['phone' => ''], 4025],
            'blank notes' => ['visa', ['initial_notes' => ' '], 4025],
            'zero current version' => ['visa', ['current_version' => 0], 4025],
            'short public id' => ['visa', ['public_id' => 'VIS-00001'], 4025],
            'lowercase public id' => ['visa', ['public_id' => 'vis-000001'], 4025],
            'public id without separator' => ['visa', ['public_id' => 'VIS0000001'], 4025],
            'public id with letter' => ['visa', ['public_id' => 'VIS-00000A'], 4025],
            'public id with newline' => ['visa', ['public_id' => "VIS-000001\n"], 4025],
            'public id over storage bound' => ['visa', ['public_id' => 'VIS-'.str_repeat('1', 21)], 1406],
            'missing creator' => ['visa', ['creator_user_id' => null], 1048],
            'missing department' => ['visa', ['department_id' => null], 1048],
            'unknown preparation status' => ['visa', ['preparation_status' => 'scanned'], 4025],
            'padded preparation status' => ['visa', ['preparation_status' => 'ready '], 4025],
            'preparation status case' => ['visa', ['preparation_status' => 'Preparing'], 4025],
            'missing preparation status' => ['visa', ['preparation_status' => null], 1048],
        ];
    }

    #[DataProvider('invalidRequests')]
    public function test_invalid_requests_are_rejected(string $shape, array $overrides, int $expectedCode): void
    {
        $row = $this->request($shape, $overrides);
        $this->assertRejected(fn () => $this->database->table('visa_requests')->insert($row), $expectedCode);
        $this->assertSame(0, $this->database->table('visa_requests')->count());
    }

    public function test_cash_location_rollback_refuses_to_lose_new_values_before_any_schema_change(): void
    {
        $migration = require base_path('database/migrations/2026_10_20_000029_add_cash_location_to_visa_requests.php');
        foreach ([['cash_location' => 'erbil'], ['payment_status' => 'on_account'], ['customer_type' => 'agency']] as $overrides) {
            $id = $this->insertRequest('visa', $overrides);
            try {
                $migration->down();
                $this->fail('Rollback must refuse rows that use the new values.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Refusing rollback of cash location', $error->getMessage());
            }
            // The refusal happens before any DDL, so the open test transaction and the column are untouched.
            $this->assertSame(1, $this->database->transactionLevel());
            $this->assertSame(1, (int) $this->database->selectOne("SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'visa_requests' AND COLUMN_NAME = 'cash_location'")->c);
            $this->database->table('visa_requests')->where('id', $id)->delete();
        }
    }

    public function test_cash_detail_rollback_refuses_to_lose_a_recorded_method_or_channel_before_any_schema_change(): void
    {
        $migration = require base_path('database/migrations/2026_11_09_000072_add_cash_detail_to_visa_requests.php');
        foreach ([['cash_location' => 'uae', 'cash_method' => 'bank'], ['cash_location' => 'erbil', 'cash_method' => 'transfer', 'cash_channel' => 'super_qi']] as $overrides) {
            $id = $this->insertRequest('visa', $overrides);
            try {
                $migration->down();
                $this->fail('Rollback must refuse rows that record cash detail.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Refusing rollback of cash detail', $error->getMessage());
            }
            $this->assertSame(1, $this->database->transactionLevel());
            $this->assertSame(2, (int) $this->database->selectOne("SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'visa_requests' AND COLUMN_NAME IN ('cash_method', 'cash_channel')")->c);
            $this->assertSame($overrides['cash_method'], $this->database->table('visa_requests')->where('id', $id)->value('cash_method'));
            $this->database->table('visa_requests')->where('id', $id)->delete();
        }
        // Historical rows without detail are not backfilled by the migration: a NULL method stays NULL.
        $legacy = $this->insertRequest('visa', ['cash_location' => 'syria']);
        $this->assertNull($this->database->table('visa_requests')->where('id', $legacy)->value('cash_method'));
    }

    public function test_refund_pair_is_held_to_a_refundable_rejection_and_rollback_refuses_to_lose_it(): void
    {
        // Every existing row, including a rejection approved before the pair existed, stays without one.
        $legacy = $this->insertRequest('visa', ['status' => 'rejected']);
        $this->assertSame([null, null], array_values((array) $this->database->table('visa_requests')->where('id', $legacy)->first(['refund_to_customer', 'refund_from_supplier'])));
        foreach ([
            ['status' => 'rejected', 'refund_to_customer' => '1.000'], ['status' => 'rejected', 'refund_from_supplier' => '1.000'],
            ['status' => 'rejected', 'refund_to_customer' => '-0.001', 'refund_from_supplier' => '1.000'],
            ['status' => 'issued', 'refund_to_customer' => '1.000', 'refund_from_supplier' => '1.000'],
            ['status' => 'rejected_non_refundable', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000'],
        ] as $overrides) {
            $this->assertRejected(fn () => $this->insertRequest('visa', $overrides), 4025);
        }
        $id = $this->insertRequest('visa', ['status' => 'rejected', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '999999999999999.999']);
        $this->assertSame('999999999999999.999', $this->database->table('visa_requests')->where('id', $id)->value('refund_from_supplier'));

        $migration = require base_path('database/migrations/2026_11_13_000073_add_refund_amounts_to_visa_requests.php');
        try {
            $migration->down();
            $this->fail('Rollback must refuse rows that record refund amounts.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Refusing rollback of refund amounts', $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertSame(2, (int) $this->database->selectOne("SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'visa_requests' AND COLUMN_NAME IN ('refund_to_customer', 'refund_from_supplier')")->c);
    }

    public function test_required_business_values_have_no_implicit_default(): void
    {
        foreach (['requires_transport_route_snapshot', 'status', 'request_mode', 'currency_code', 'current_version', 'payment_status', 'preparation_status'] as $column) {
            $row = $this->request();
            unset($row[$column]);
            $this->assertRejected(fn () => $this->database->table('visa_requests')->insert($row), 1364);
        }
        $this->assertSame(0, $this->database->table('visa_requests')->count());
    }

    public function test_money_is_exact_and_public_id_is_unique_up_to_storage_bound(): void
    {
        $id = $this->insertRequest('visa', ['public_id' => 'VIS-'.str_repeat('9', 20), 'sale_amount' => '999999999999999.999', 'cost_amount' => '0.001']);
        $stored = $this->database->table('visa_requests')->find($id);
        $this->assertSame(['999999999999999.999', '0.001', 'VIS-99999999999999999999'], [$stored->sale_amount, $stored->cost_amount, $stored->public_id]);
        $this->assertSame('1000000.000', $this->database->table('visa_requests')->where('id', $this->insertRequest('visa', ['sale_amount' => '1000000']))->value('sale_amount'));
        $duplicate = $this->request('visa', ['public_id' => 'VIS-'.str_repeat('9', 20)]);
        $this->assertRejected(fn () => $this->database->table('visa_requests')->insert($duplicate), 1062);
    }

    public function test_references_must_exist_and_restrict_removal_while_used(): void
    {
        foreach (['creator_user_id' => 'users', 'department_id' => 'departments', 'country_id' => 'visa_countries', 'visa_type_id' => 'visa_types'] as $column => $table) {
            $row = $this->request('visa', [$column => $this->missingId($table)]);
            $this->assertRejected(fn () => $this->database->table('visa_requests')->insert($row), 1452);
        }
        $this->insertRequest('visa', ['supplier_id' => '@supplier', 'supplier_name_ar_snapshot' => 'مورد']);
        $this->insertRequest('service');
        foreach (['users' => 'user', 'departments' => 'department', 'visa_types' => 'type', 'visa_services' => 'service', 'visa_suppliers' => 'supplier', 'visa_countries' => 'country'] as $table => $fixture) {
            $this->assertRejected(fn () => $this->database->table($table)->where('id', $this->ids[$fixture])->delete(), 1451);
        }
    }

    public function test_travelers_are_unique_within_request_only_and_bounded_to_twenty_positions(): void
    {
        $first = $this->insertRequest();
        $second = $this->insertRequest();
        for ($position = 1; $position <= 20; $position++) {
            $passport = sprintf('P%07d', $position);
            $this->database->table('visa_travelers')->insert($this->traveler($first, ['passport_number' => $passport, 'normalized_passport_number' => $passport, 'display_order' => $position]));
        }
        $this->assertSame(20, $this->database->table('visa_travelers')->where('visa_request_id', $first)->count());
        $this->database->table('visa_travelers')->insert($this->traveler($second, ['passport_number' => 'p0000001', 'normalized_passport_number' => 'P0000001']));
        $this->assertSame(2, $this->database->table('visa_travelers')->where('normalized_passport_number', 'P0000001')->count());
        $this->assertRejected(fn () => $this->database->table('visa_travelers')->insert($this->traveler($second, ['normalized_passport_number' => 'P0000001', 'display_order' => 2])), 1062);
        $this->assertRejected(fn () => $this->database->table('visa_travelers')->insert($this->traveler($second, ['normalized_passport_number' => 'P0000099', 'display_order' => 1])), 1062);
        $this->assertRejected(fn () => $this->database->table('visa_travelers')->insert($this->traveler($this->missingId('visa_requests'))), 1452);
        $this->assertRejected(fn () => $this->database->table('visa_requests')->where('id', $second)->delete(), 1451);
    }

    public static function invalidTravelers(): array
    {
        return [
            'position zero' => [['display_order' => 0], 4025],
            'position twenty one' => [['display_order' => 21], 4025],
            'lowercase canonical key' => [['normalized_passport_number' => 'n1234567'], 4025],
            'spaced canonical key' => [['normalized_passport_number' => 'N123 4567'], 4025],
            'punctuated canonical key' => [['normalized_passport_number' => 'N-1234567'], 4025],
            'canonical key with newline' => [['normalized_passport_number' => "N1234567\n"], 4025],
            'empty canonical key' => [['normalized_passport_number' => ''], 4025],
            'non ascii canonical key' => [['normalized_passport_number' => 'N١٢٣٤'], 1366],
            'canonical key over eighty' => [['normalized_passport_number' => str_repeat('A', 81)], 1406],
            'blank passport display' => [['passport_number' => '  '], 4025],
            'missing passport display' => [['passport_number' => null], 1048],
        ];
    }

    #[DataProvider('invalidTravelers')]
    public function test_invalid_travelers_are_rejected(array $overrides, int $expectedCode): void
    {
        $row = $this->traveler($this->insertRequest(), $overrides);
        $this->assertRejected(fn () => $this->database->table('visa_travelers')->insert($row), $expectedCode);
        $this->assertSame(0, $this->database->table('visa_travelers')->count());
    }

    public function test_versions_are_unique_per_request_and_keep_open_source_kind(): void
    {
        $requestId = $this->insertRequest();
        $twenty = json_encode(array_map(fn ($n) => sprintf('P%07d', $n), range(1, 20)));
        $this->database->table('visa_request_versions')->insert($this->version($requestId, ['traveler_passports_snapshot' => $twenty]));
        $this->database->table('visa_request_versions')->insert($this->version($requestId, ['version_number' => 2, 'source_kind' => 'later_review_path', 'source_id' => 7, 'attachment_ids_snapshot' => '[11, 12]', 'locked_at' => self::CREATED]));
        $this->assertSame(2, $this->database->table('visa_request_versions')->where('visa_request_id', $requestId)->count());
        $this->assertRejected(fn () => $this->database->table('visa_request_versions')->insert($this->version($requestId)), 1062);
        $this->database->table('visa_request_versions')->insert($this->version($this->insertRequest()));
        $this->assertRejected(fn () => $this->database->table('visa_request_versions')->insert($this->version($this->missingId('visa_requests'))), 1452);
        $this->assertRejected(fn () => $this->database->table('visa_request_versions')->insert($this->version($requestId, ['version_number' => 3, 'approved_by_user_id' => $this->missingId('users')])), 1452);
    }

    public static function invalidVersions(): array
    {
        return [
            'zero version' => [['version_number' => 0], 4025],
            'malformed snapshot' => [['approved_snapshot' => '{'], 4025],
            'array snapshot' => [['approved_snapshot' => '[]'], 4025],
            'json null snapshot' => [['approved_snapshot' => 'null'], 4025],
            'missing snapshot' => [['approved_snapshot' => null], 1048],
            'empty traveler snapshot' => [['traveler_passports_snapshot' => '[]'], 4025],
            'object traveler snapshot' => [['traveler_passports_snapshot' => '{"0":"N1"}'], 4025],
            'twenty one travelers' => [['traveler_passports_snapshot' => json_encode(array_map(fn ($n) => "P$n", range(1, 21)))], 4025],
            'object attachment snapshot' => [['attachment_ids_snapshot' => '{}'], 4025],
            'scalar attachment snapshot' => [['attachment_ids_snapshot' => '1'], 4025],
            'blank source kind' => [['source_kind' => ''], 4025],
            'padded source kind' => [['source_kind' => ' create'], 4025],
            'source kind case' => [['source_kind' => 'Create'], 4025],
            'zero source id' => [['source_id' => 0], 4025],
            'missing approver' => [['approved_by_user_id' => null], 1048],
        ];
    }

    #[DataProvider('invalidVersions')]
    public function test_invalid_versions_are_rejected(array $overrides, int $expectedCode): void
    {
        $row = $this->version($this->insertRequest(), $overrides);
        $this->assertRejected(fn () => $this->database->table('visa_request_versions')->insert($row), $expectedCode);
        $this->assertSame(0, $this->database->table('visa_request_versions')->count());
    }

    public function test_initial_and_later_transitions_are_accepted(): void
    {
        $requestId = $this->insertRequest();
        $this->database->table('visa_state_transitions')->insert($this->transition($requestId));
        foreach (array_diff(self::STATUSES, ['submitted']) as $status) {
            $this->database->table('visa_state_transitions')->insert($this->transition($requestId, ['from_status' => 'submitted', 'to_status' => $status, 'event_type' => 'status.changed', 'source_kind' => 'review', 'source_id' => 5, 'actor_role_snapshot' => 'department_head', 'reason' => 'سبب']));
        }
        $this->database->table('visa_state_transitions')->insert($this->transition($requestId, ['from_status' => 'issued', 'to_status' => 'submitted', 'event_type' => 'correction']));
        $this->assertSame(7, $this->database->table('visa_state_transitions')->where('visa_request_id', $requestId)->count());
        $this->assertRejected(fn () => $this->database->table('visa_state_transitions')->insert($this->transition($this->missingId('visa_requests'))), 1452);
        $this->assertRejected(fn () => $this->database->table('visa_state_transitions')->insert($this->transition($requestId, ['actor_user_id' => $this->missingId('users')])), 1452);
    }

    public function test_each_transition_references_one_real_command(): void
    {
        $requestId = $this->insertRequest();
        $command = $this->command();
        $this->database->table('visa_state_transitions')->insert($this->transition($requestId, ['command_id' => $command]));
        $this->assertRejected(fn () => $this->database->table('visa_state_transitions')->insert($this->transition($requestId, ['from_status' => 'submitted', 'to_status' => 'issued', 'command_id' => $command])), 1062);
        $this->assertRejected(fn () => $this->database->table('visa_state_transitions')->insert($this->transition($requestId, ['from_status' => 'submitted', 'to_status' => 'issued', 'command_id' => $this->missingId('command_attempts')])), 1452);
        $this->assertRejected(fn () => $this->database->table('visa_state_transitions')->insert($this->transition($requestId, ['from_status' => 'submitted', 'to_status' => 'issued', 'command_id' => null])), 1048);
        $this->assertRejected(fn () => $this->database->table('command_attempts')->where('id', $command)->delete(), 1451);
    }

    public static function invalidTransitions(): array
    {
        $cases = [];
        foreach (self::STATUSES as $status) {
            $cases["repeated $status"] = [['from_status' => $status, 'to_status' => $status], 4025];
        }
        foreach (array_diff(self::STATUSES, ['submitted']) as $status) {
            $cases["initial $status"] = [['to_status' => $status], 4025];
        }

        return $cases + [
            'legacy approved target' => [['from_status' => 'submitted', 'to_status' => 'approved'], 4025],
            'legacy pending source' => [['from_status' => 'pending_manager', 'to_status' => 'issued'], 4025],
            'padded source status' => [['from_status' => 'submitted ', 'to_status' => 'issued'], 4025],
            'source status case' => [['from_status' => 'Issued', 'to_status' => 'issued'], 4025],
            'target status case' => [['to_status' => 'Submitted'], 4025],
            'missing target' => [['to_status' => null], 1048],
            'blank event' => [['event_type' => ''], 4025],
            'event case' => [['event_type' => 'Created'], 4025],
            'source kind without id' => [['source_kind' => 'review'], 4025],
            'source id without kind' => [['source_id' => 5], 4025],
            'zero source id' => [['source_kind' => 'review', 'source_id' => 0], 4025],
            'blank source kind' => [['source_kind' => ' ', 'source_id' => 5], 4025],
            'unknown actor role' => [['actor_role_snapshot' => 'admin'], 4025],
            'padded actor role' => [['actor_role_snapshot' => 'employee '], 4025],
            'blank reason' => [['reason' => '  '], 4025],
            'missing actor' => [['actor_user_id' => null], 1048],
        ];
    }

    #[DataProvider('invalidTransitions')]
    public function test_invalid_transitions_are_rejected(array $overrides, int $expectedCode): void
    {
        $row = $this->transition($this->insertRequest(), $overrides);
        $this->assertRejected(fn () => $this->database->table('visa_state_transitions')->insert($row), $expectedCode);
        $this->assertSame(0, $this->database->table('visa_state_transitions')->count());
    }

    public static function requestMigrations(): array
    {
        return [
            'requests' => ['2026_10_17_000019_create_visa_requests_table.php', 'visa_requests', 'Refusing rollback of populated visa requests.'],
            'travelers' => ['2026_10_17_000020_create_visa_travelers_table.php', 'visa_travelers', 'Refusing rollback of populated visa travelers.'],
            'versions' => ['2026_10_17_000021_create_visa_request_versions_table.php', 'visa_request_versions', 'Refusing rollback of populated visa request versions.'],
            'transitions' => ['2026_10_17_000022_create_visa_state_transitions_table.php', 'visa_state_transitions', 'Refusing rollback of populated visa state transitions.'],
        ];
    }

    #[DataProvider('requestMigrations')]
    public function test_populated_rollback_keeps_rows_and_transaction(string $file, string $table, string $message): void
    {
        $requestId = $this->insertRequest();
        $rows = [
            'visa_requests' => null,
            'visa_travelers' => fn () => $this->traveler($requestId),
            'visa_request_versions' => fn () => $this->version($requestId),
            'visa_state_transitions' => fn () => $this->transition($requestId),
        ];
        $id = $rows[$table] === null ? $requestId : $this->database->table($table)->insertGetId($rows[$table]());
        $migration = require database_path("migrations/$file");
        try {
            $migration->down();
            $this->fail("Populated $table must survive rollback.");
        } catch (RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertNotNull($this->database->table($table)->find($id));
    }
}
