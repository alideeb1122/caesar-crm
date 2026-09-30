<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountCodeSequencesSchemaTest extends TestCase
{
    private function ciDatabase(): ConnectionInterface
    {
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Account code schema requires isolated MariaDB CI.');
        }

        $this->assertSame('crm_ci_test', getenv('CRM_MARIADB_DATABASE'), 'Refusing a non-CI database.');
        $this->assertSame(getenv('CRM_MARIADB_DATABASE'), getenv('DB_DATABASE'), 'Migration and test must use the same database.');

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

    public function test_account_code_table_has_private_namespace_and_positive_counter_constraints(): void
    {
        $database = $this->ciDatabase();
        $table = $database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'account_code_sequences'");
        $this->assertNotNull($table, 'Run migrate on the isolated CI database before this test.');
        $this->assertSame('InnoDB', $table->ENGINE);
        $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);

        $columns = $database->select("SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, DATETIME_PRECISION, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'account_code_sequences'");
        $byName = [];
        foreach ($columns as $column) {
            $byName[$column->COLUMN_NAME] = $column;
        }
        $this->assertSame('utf8mb4_bin', $byName['namespace']->COLLATION_NAME);
        $this->assertSame('varchar(12)', $byName['namespace']->COLUMN_TYPE);
        $this->assertSame('bigint', $byName['next_value']->DATA_TYPE);
        $this->assertSame('bigint(20) unsigned', $byName['next_value']->COLUMN_TYPE);
        $this->assertSame('NO', $byName['next_value']->IS_NULLABLE);
        $this->assertSame(6, (int) $byName['updated_at']->DATETIME_PRECISION);

        $checks = $database->select("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'account_code_sequences' AND CONSTRAINT_TYPE = 'CHECK'");
        $names = array_map(fn (object $row): string => $row->CONSTRAINT_NAME, $checks);
        $this->assertContains('chk_account_code_namespace', $names);
        $this->assertContains('chk_account_code_next_value', $names);
    }

    public function test_account_code_table_rejects_duplicate_unknown_and_nonpositive_values(): void
    {
        $database = $this->ciDatabase();
        $timestamp = '2026-09-30 00:00:00.123456';
        $database->beginTransaction();
        try {
            $database->table('account_code_sequences')->insert(['namespace' => 'CR', 'next_value' => 1, 'updated_at' => $timestamp]);
            $this->assertSame('1', (string) $database->table('account_code_sequences')->where('namespace', 'CR')->value('next_value'));
            $this->assertRejected(fn () => $database->table('account_code_sequences')->insert(['namespace' => 'CR', 'next_value' => 2, 'updated_at' => $timestamp]), 1062);
            $this->assertRejected(fn () => $database->table('account_code_sequences')->insert(['namespace' => 'cr', 'next_value' => 1, 'updated_at' => $timestamp]), 4025);
            $this->assertRejected(fn () => $database->table('account_code_sequences')->insert(['namespace' => 'CR ', 'next_value' => 1, 'updated_at' => $timestamp]), 4025);
            $this->assertRejected(fn () => $database->table('account_code_sequences')->insert(['namespace' => 'OTHER', 'next_value' => 1, 'updated_at' => $timestamp]), 4025);
            $this->assertRejected(fn () => $database->table('account_code_sequences')->insert(['namespace' => 'HR', 'next_value' => 0, 'updated_at' => $timestamp]), 4025);
            $database->table('account_code_sequences')->insert(['namespace' => 'HR', 'next_value' => 1, 'updated_at' => $timestamp]);
            $database->table('account_code_sequences')->insert(['namespace' => 'OWN', 'next_value' => 1, 'updated_at' => $timestamp]);
            $this->assertSame(3, $database->table('account_code_sequences')->count());
        } finally {
            $database->rollBack();
        }
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid account code counter was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0));
        }
    }
}
