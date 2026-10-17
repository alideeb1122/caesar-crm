<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class VisaCatalogSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-17 00:00:00.123456';

    private const TABLES = ['visa_countries', 'visa_suppliers', 'visa_types', 'visa_services'];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Visa catalog schema requires isolated MariaDB CI.');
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
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function row(string $table, array $overrides = []): array
    {
        $row = [
            'name_ar' => 'اسم', 'name_en' => 'Name', 'normalized_name' => 'اسم',
            'status' => 'active', 'display_order' => 1, 'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ];
        if (in_array($table, ['visa_types', 'visa_services'], true)) {
            $row['country_id'] = $overrides['country_id'] ?? $this->country();
        }
        if ($table === 'visa_services') {
            $row['requires_transport_route'] = 0;
        }

        return array_replace($row, $overrides);
    }

    private function country(string $normalizedName = 'دولة'): int
    {
        return $this->database->table('visa_countries')->insertGetId($this->row('visa_countries', ['normalized_name' => $normalizedName]));
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid visa catalog row was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0));
        }
    }

    public function test_storage_contract_matches_catalog_tables(): void
    {
        $common = [
            'id' => ['bigint(20) unsigned', 'NO', null], 'name_ar' => ['varchar(120)', 'NO', 'utf8mb4_unicode_ci'],
            'name_en' => ['varchar(120)', 'YES', 'utf8mb4_unicode_ci'], 'normalized_name' => ['varchar(120)', 'NO', 'utf8mb4_bin'],
            'status' => ['varchar(20)', 'NO', 'utf8mb4_bin'], 'display_order' => ['smallint(5) unsigned', 'NO', null],
            'created_at' => ['datetime(6)', 'NO', null], 'updated_at' => ['datetime(6)', 'NO', null],
        ];
        $country = ['country_id' => ['bigint(20) unsigned', 'NO', null]];
        $expected = [
            'visa_countries' => $common,
            'visa_suppliers' => $common,
            'visa_types' => $common + $country,
            'visa_services' => $common + $country + ['requires_transport_route' => ['tinyint(1)', 'NO', null]],
        ];
        foreach ($expected as $table => $columns) {
            $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION], $table);
            $actual = [];
            foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]) as $column) {
                $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $column->COLLATION_NAME];
                if ($column->COLUMN_NAME !== 'name_en') {
                    $this->assertNull($column->COLUMN_DEFAULT, "$table.$column->COLUMN_NAME");
                }
            }
            ksort($actual);
            ksort($columns);
            $this->assertSame($columns, $actual, $table);
            $indexes = [];
            foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $index) {
                $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
            }
            // information_schema orders index names by collation; compare keys in byte order.
            ksort($indexes, SORT_STRING);
            $unique = isset($columns['country_id'])
                ? [$table.'_country_normalized_name_unique:0' => ['country_id', 'normalized_name']]
                : [$table.'_normalized_name_unique:0' => ['normalized_name']];
            $expectedIndexes = ['PRIMARY:0' => ['id']] + $unique + [$table.'_status_display_order_id_index:1' => ['status', 'display_order', 'id']];
            ksort($expectedIndexes, SORT_STRING);
            $this->assertSame($expectedIndexes, $indexes, $table);
        }
    }

    public function test_only_types_and_services_restrict_their_country(): void
    {
        $references = $this->database->select("SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME IN ('visa_countries', 'visa_suppliers', 'visa_types', 'visa_services') AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.TABLE_NAME");
        $this->assertSame([
            ['visa_services', 'country_id', 'visa_countries', 'id', 'RESTRICT', 'RESTRICT'],
            ['visa_types', 'country_id', 'visa_countries', 'id', 'RESTRICT', 'RESTRICT'],
        ], array_map(fn ($reference) => array_values((array) $reference), $references));
    }

    public static function invalidRows(): array
    {
        $cases = [];
        foreach (self::TABLES as $table) {
            $cases += [
                "$table unknown status" => [$table, ['status' => 'deleted'], 4025],
                "$table padded status" => [$table, ['status' => 'active '], 4025],
                "$table noncanonical status case" => [$table, ['status' => 'Active'], 4025],
                "$table missing arabic name" => [$table, ['name_ar' => null], 1048],
                "$table blank arabic name" => [$table, ['name_ar' => '   '], 4025],
                "$table empty optional english name" => [$table, ['name_en' => ''], 4025],
                "$table blank optional english name" => [$table, ['name_en' => '  '], 4025],
                "$table empty normalized name" => [$table, ['normalized_name' => ''], 4025],
                "$table padded normalized name" => [$table, ['normalized_name' => ' اسم'], 4025],
                "$table trailing space normalized name" => [$table, ['normalized_name' => 'اسم '], 4025],
            ];
        }

        return $cases + [
            'service null transport flag' => ['visa_services', ['requires_transport_route' => null], 1048],
            'service non boolean transport flag' => ['visa_services', ['requires_transport_route' => 2], 4025],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_catalog_rows_are_rejected(string $table, array $overrides, int $expectedCode): void
    {
        $row = $this->row($table, $overrides);
        $this->assertRejected(fn () => $this->database->table($table)->insert($row), $expectedCode);
        $this->assertSame(0, $this->database->table($table)->count());
    }

    public function test_service_transport_flag_must_be_explicit_and_keeps_both_states(): void
    {
        $countryId = $this->country();
        $omitted = $this->row('visa_services', ['country_id' => $countryId]);
        unset($omitted['requires_transport_route']);
        $this->assertRejected(fn () => $this->database->table('visa_services')->insert($omitted), 1364);
        $plain = $this->database->table('visa_services')->insertGetId($this->row('visa_services', ['country_id' => $countryId, 'normalized_name' => 'عادية']));
        $route = $this->database->table('visa_services')->insertGetId($this->row('visa_services', ['country_id' => $countryId, 'normalized_name' => 'نقل', 'requires_transport_route' => 1]));
        $this->assertSame(0, (int) $this->database->table('visa_services')->where('id', $plain)->value('requires_transport_route'));
        $this->assertSame(1, (int) $this->database->table('visa_services')->where('id', $route)->value('requires_transport_route'));
    }

    public function test_optional_english_name_and_inactive_status_are_accepted(): void
    {
        $countryId = $this->country();
        foreach (self::TABLES as $table) {
            $scope = in_array($table, ['visa_types', 'visa_services'], true) ? ['country_id' => $countryId] : [];
            $id = $this->database->table($table)->insertGetId($this->row($table, $scope + ['name_en' => null, 'status' => 'inactive', 'normalized_name' => "بلا $table"]));
            $this->assertNull($this->database->table($table)->where('id', $id)->value('name_en'), $table);
        }
    }

    public function test_country_and_supplier_names_are_globally_unique(): void
    {
        foreach (['visa_countries', 'visa_suppliers'] as $table) {
            $this->database->table($table)->insert($this->row($table, ['normalized_name' => 'مكرر']));
            $this->assertRejected(fn () => $this->database->table($table)->insert($this->row($table, ['normalized_name' => 'مكرر', 'name_ar' => 'آخر'])), 1062);
        }
    }

    public function test_type_and_service_names_are_unique_only_within_their_country(): void
    {
        $first = $this->country('أولى');
        $second = $this->country('ثانية');
        foreach (['visa_types', 'visa_services'] as $table) {
            $this->database->table($table)->insert($this->row($table, ['country_id' => $first, 'normalized_name' => 'سياحية']));
            $this->assertRejected(fn () => $this->database->table($table)->insert($this->row($table, ['country_id' => $first, 'normalized_name' => 'سياحية'])), 1062);
            $this->database->table($table)->insert($this->row($table, ['country_id' => $second, 'normalized_name' => 'سياحية']));
            $this->assertSame(2, $this->database->table($table)->where('normalized_name', 'سياحية')->count(), $table);
        }
    }

    public function test_country_reference_is_required_and_restricted(): void
    {
        foreach (['visa_types', 'visa_services'] as $table) {
            $countryId = $this->country("دولة $table");
            $this->assertRejected(fn () => $this->database->table($table)->insert($this->row($table, ['country_id' => 1000000])), 1452);
            $this->database->table($table)->insert($this->row($table, ['country_id' => $countryId]));
            $this->assertRejected(fn () => $this->database->table('visa_countries')->where('id', $countryId)->delete(), 1451);
            $this->assertRejected(fn () => $this->database->table('visa_countries')->where('id', $countryId)->update(['id' => 1000000]), 1451);
        }
    }

    public static function catalogMigrations(): array
    {
        return [
            'countries' => ['2026_10_17_000015_create_visa_countries_table.php', 'visa_countries', 'Refusing rollback of populated visa countries.'],
            'suppliers' => ['2026_10_17_000016_create_visa_suppliers_table.php', 'visa_suppliers', 'Refusing rollback of populated visa suppliers.'],
            'types' => ['2026_10_17_000017_create_visa_types_table.php', 'visa_types', 'Refusing rollback of populated visa types.'],
            'services' => ['2026_10_17_000018_create_visa_services_table.php', 'visa_services', 'Refusing rollback of populated visa services.'],
        ];
    }

    #[DataProvider('catalogMigrations')]
    public function test_populated_rollback_keeps_rows_and_transaction(string $file, string $table, string $message): void
    {
        $id = $this->database->table($table)->insertGetId($this->row($table, ['normalized_name' => 'محفوظ']));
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
