<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IdentitySchemaTest extends TestCase
{
    private function ciDatabase(): ConnectionInterface
    {
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Identity schema requires isolated MariaDB CI.');
        }

        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'), 'Refusing a non-CI database.');

        config()->set('database.connections.mariadb', array_merge(
            config('database.connections.mariadb'),
            [
                'url' => null,
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'crm_ci_test',
                'username' => getenv('CRM_MARIADB_USERNAME'),
                'password' => getenv('CRM_MARIADB_PASSWORD'),
                'unix_socket' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
        ));
        DB::purge('mariadb');

        return DB::connection('mariadb');
    }

    public function test_tables_have_explicit_mariadb_storage_columns_and_constraints(): void
    {
        $database = $this->ciDatabase();

        $tables = $database->select(
            "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('departments', 'roles') ORDER BY TABLE_NAME",
        );
        $this->assertCount(2, $tables, 'Run migrate on the isolated CI database before this test.');
        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $table->ENGINE);
            $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);
        }

        $columns = $database->select(
            "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, DATETIME_PRECISION, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('departments', 'roles')",
        );
        $byName = [];
        foreach ($columns as $column) {
            $byName[$column->TABLE_NAME.'.'.$column->COLUMN_NAME] = $column;
        }
        foreach (['departments', 'roles'] as $table) {
            foreach (['created_at', 'updated_at'] as $name) {
                $this->assertSame('datetime', $byName[$table.'.'.$name]->DATA_TYPE);
                $this->assertSame(6, (int) $byName[$table.'.'.$name]->DATETIME_PRECISION);
            }
        }
        foreach (['departments.code', 'departments.status', 'roles.key'] as $name) {
            $this->assertSame('utf8mb4_bin', $byName[$name]->COLLATION_NAME);
        }

        $checks = $database->select(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND CONSTRAINT_TYPE = 'CHECK' AND TABLE_NAME IN ('departments', 'roles')",
        );
        $names = array_map(fn (object $row): string => $row->CONSTRAINT_NAME, $checks);
        foreach (['chk_departments_code_upper', 'chk_departments_status', 'chk_departments_name_ar', 'chk_departments_name_en', 'chk_roles_key', 'chk_roles_name_ar', 'chk_roles_name_en', 'chk_roles_is_system'] as $name) {
            $this->assertContains($name, $names);
        }
    }

    public function test_database_rejects_invalid_codes_names_status_and_role_keys(): void
    {
        $database = $this->ciDatabase();
        $now = '2026-09-30 00:00:00.123456';
        $department = [
            'code' => 'VISA',
            'name_ar' => 'الفيزا',
            'name_en' => 'Visa',
            'status' => 'inactive',
            'display_order' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $database->table('departments')->insert($department);
        $this->assertSame($now, $database->table('departments')->where('code', 'VISA')->value('created_at'));

        $this->assertRejected(fn () => $database->table('departments')->insert($department));
        $this->assertRejected(fn () => $database->table('departments')->insert(array_replace($department, ['code' => 'visa'])));
        $this->assertRejected(fn () => $database->table('departments')->insert(array_replace($department, ['code' => 'HR', 'status' => 'ACTIVE'])));
        $this->assertRejected(fn () => $database->table('departments')->insert(array_replace($department, ['code' => 'HR', 'name_ar' => '   '])));

        $role = [
            'key' => 'employee',
            'name_ar' => 'موظف',
            'name_en' => 'Employee',
            'is_system' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $database->table('roles')->insert($role);
        $this->assertRejected(fn () => $database->table('roles')->insert($role));
        $this->assertRejected(fn () => $database->table('roles')->insert(array_replace($role, ['key' => 'admin'])));
        $this->assertRejected(fn () => $database->table('roles')->insert(array_replace($role, ['key' => 'OWNER'])));
    }

    private function assertRejected(callable $write): void
    {
        try {
            $write();
            $this->fail('MariaDB accepted a value forbidden by the identity schema.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', $exception->errorInfo[0]);
        }
    }
}
