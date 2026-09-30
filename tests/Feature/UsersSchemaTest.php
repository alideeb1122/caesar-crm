<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UsersSchemaTest extends TestCase
{
    private function ciDatabase(): ConnectionInterface
    {
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Users schema requires isolated MariaDB CI.');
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

    public function test_users_table_has_expected_storage_indexes_checks_and_restricted_foreign_keys(): void
    {
        $database = $this->ciDatabase();
        $table = $database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'users'");
        $this->assertNotNull($table, 'Run migrate on the isolated CI database before this test.');
        $this->assertSame('InnoDB', $table->ENGINE);
        $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);

        $columns = $database->select("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, DATETIME_PRECISION, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'users'");
        $byName = [];
        foreach ($columns as $column) {
            $byName[$column->COLUMN_NAME] = $column;
        }
        foreach (['created_at', 'updated_at', 'recovery_email_verified_at', 'temporary_password_expires_at', 'locked_until', 'password_changed_at'] as $name) {
            $this->assertSame('datetime', $byName[$name]->DATA_TYPE);
            $this->assertSame(6, (int) $byName[$name]->DATETIME_PRECISION);
        }
        foreach (['account_code', 'recovery_email', 'password_hash', 'preferred_locale', 'status'] as $name) {
            $this->assertSame('utf8mb4_bin', $byName[$name]->COLLATION_NAME);
        }
        foreach (['current_department_id', 'recovery_email', 'password_hash', 'created_by_user_id', 'previous_user_id'] as $name) {
            $this->assertSame('YES', $byName[$name]->IS_NULLABLE);
        }
        $this->assertSame('NO', $byName['current_role_id']->IS_NULLABLE);
        $this->assertSame('NO', $byName['account_code']->IS_NULLABLE);

        $indexes = $database->select("SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX, NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'users' ORDER BY INDEX_NAME, SEQ_IN_INDEX");
        $indexColumns = [];
        $indexUnique = [];
        foreach ($indexes as $index) {
            $indexColumns[$index->INDEX_NAME][] = $index->COLUMN_NAME;
            $indexUnique[$index->INDEX_NAME] = (int) $index->NON_UNIQUE;
        }
        $this->assertSame(['current_department_id', 'current_role_id', 'status', 'id'], $indexColumns['users_department_role_status_id_index']);
        $this->assertSame(['account_code'], $indexColumns['users_account_code_unique']);
        $this->assertSame(['recovery_email'], $indexColumns['users_recovery_email_unique']);
        $this->assertSame(['current_role_id', 'status'], $indexColumns['users_role_status_index']);
        $this->assertSame(['created_by_user_id'], $indexColumns['users_created_by_user_id_index']);
        $this->assertSame(['previous_user_id'], $indexColumns['users_previous_user_id_index']);
        $this->assertSame(0, $indexUnique['users_account_code_unique']);
        $this->assertSame(0, $indexUnique['users_recovery_email_unique']);
        foreach (['users_department_role_status_id_index', 'users_role_status_index', 'users_created_by_user_id_index', 'users_previous_user_id_index'] as $name) {
            $this->assertSame(1, $indexUnique[$name], $name);
        }

        $checks = $database->select("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'users' AND CONSTRAINT_TYPE = 'CHECK'");
        $checkNames = array_map(fn (object $row): string => $row->CONSTRAINT_NAME, $checks);
        foreach (['chk_users_account_code', 'chk_users_display_name_ar', 'chk_users_display_name_en', 'chk_users_recovery_email', 'chk_users_email_verified_requires_email', 'chk_users_password_hash', 'chk_users_must_change_password', 'chk_users_preferred_locale', 'chk_users_status', 'chk_users_terminated_credentials_cleared'] as $name) {
            $this->assertContains($name, $checkNames);
        }

        $foreignKeys = $database->select("SELECT rc.CONSTRAINT_NAME, rc.REFERENCED_TABLE_NAME, rc.DELETE_RULE, rc.UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS rc WHERE rc.CONSTRAINT_SCHEMA = 'crm_ci_test' AND rc.TABLE_NAME = 'users'");
        $targets = [];
        foreach ($foreignKeys as $foreignKey) {
            $targets[$foreignKey->CONSTRAINT_NAME] = $foreignKey->REFERENCED_TABLE_NAME;
            $this->assertSame('RESTRICT', $foreignKey->DELETE_RULE);
            $this->assertSame('RESTRICT', $foreignKey->UPDATE_RULE);
        }
        ksort($targets);
        $this->assertSame([
            'users_created_by_user_id_foreign' => 'users',
            'users_current_department_id_foreign' => 'departments',
            'users_current_role_id_foreign' => 'roles',
            'users_previous_user_id_foreign' => 'users',
        ], $targets);
    }

    public function test_users_constraints_accept_valid_rows_and_reject_invalid_rows(): void
    {
        $database = $this->ciDatabase();
        $now = '2026-09-30 00:00:00.123456';
        $database->beginTransaction();
        try {
            $departmentId = $database->table('departments')->insertGetId([
                'code' => 'RESERVATIONS', 'name_ar' => 'الحجوزات', 'name_en' => 'Reservations',
                'status' => 'inactive', 'display_order' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $employeeRoleId = $database->table('roles')->insertGetId([
                'key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee',
                'is_system' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $ownerRoleId = $database->table('roles')->insertGetId([
                'key' => 'owner', 'name_ar' => 'مالك', 'name_en' => 'Owner',
                'is_system' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);

            $owner = $this->userRow('OWN-0001', $ownerRoleId, null, $now);
            $ownerId = $database->table('users')->insertGetId($owner);
            $employee = $this->userRow('CR-0001', $employeeRoleId, $departmentId, $now);
            $employee['recovery_email'] = 'employee@example.test';
            $employee['recovery_email_verified_at'] = $now;
            $employee['created_by_user_id'] = $ownerId;
            $employeeId = $database->table('users')->insertGetId($employee);
            $database->table('users')->where('id', $employeeId)->update(['status' => 'active']);
            $this->assertSame($now, $database->table('users')->where('id', $employeeId)->value('created_at'));

            $terminated = $this->userRow('CR-0002', $employeeRoleId, $departmentId, $now);
            $terminated['status'] = 'terminated';
            $terminated['password_hash'] = null;
            $terminated['must_change_password'] = false;
            $terminatedId = $database->table('users')->insertGetId($terminated);
            $successor = $this->userRow('CR-0003', $employeeRoleId, $departmentId, $now);
            $successor['previous_user_id'] = $terminatedId;
            $database->table('users')->insert($successor);
            $secondSuccessor = $this->userRow('CR-0005', $employeeRoleId, $departmentId, $now);
            $secondSuccessor['previous_user_id'] = $terminatedId;
            $database->table('users')->insert($secondSuccessor);

            $newUser = array_replace($employee, ['account_code' => 'CR-0004', 'recovery_email' => null, 'recovery_email_verified_at' => null]);
            $invalidRows = [
                'duplicate account code' => [['account_code' => 'CR-0001'], 1062],
                'lowercase account code' => [['account_code' => 'cr-0004'], 4025],
                'padded account code' => [['account_code' => 'CR-0004 '], 4025],
                'duplicate recovery email' => [['recovery_email' => 'employee@example.test'], 1062],
                'uppercase recovery email' => [['recovery_email' => 'Employee@example.test'], 4025],
                'padded recovery email' => [['recovery_email' => 'employee2@example.test '], 4025],
                'empty recovery email' => [['recovery_email' => ''], 4025],
                'verification without email' => [['recovery_email_verified_at' => $now], 4025],
                'blank password hash' => [['password_hash' => '   '], 4025],
                'invalid password-change flag' => [['must_change_password' => 2], 4025],
                'unknown locale' => [['preferred_locale' => 'EN'], 4025],
                'unknown status' => [['status' => 'deleted'], 4025],
                'padded status' => [['status' => 'active '], 4025],
                'blank Arabic name' => [['display_name_ar' => '   '], 4025],
                'blank English name' => [['display_name_en' => '   '], 4025],
                'terminated with email' => [['status' => 'terminated', 'password_hash' => null, 'recovery_email' => 'returning@example.test'], 4025],
                'terminated with password' => [['status' => 'terminated'], 4025],
            ];
            foreach ($invalidRows as $scenario => [$changes, $errno]) {
                $this->assertRejected(fn () => $database->table('users')->insert(array_replace($newUser, $changes)), $errno, $scenario);
            }
            foreach (['current_department_id', 'current_role_id', 'created_by_user_id', 'previous_user_id'] as $foreignKey) {
                $this->assertRejected(fn () => $database->table('users')->insert(array_replace($newUser, [$foreignKey => 999999])), 1452, $foreignKey);
            }
            $this->assertRejected(fn () => $database->table('departments')->where('id', $departmentId)->delete(), 1451);
            $this->assertRejected(fn () => $database->table('roles')->where('id', $employeeRoleId)->delete(), 1451);
            $this->assertRejected(fn () => $database->table('users')->where('id', $ownerId)->delete(), 1451);
        } finally {
            $database->rollBack();
        }
    }

    private function userRow(string $code, int $roleId, ?int $departmentId, string $now): array
    {
        return [
            'account_code' => $code,
            'display_name_ar' => 'اسم تجريبي',
            'display_name_en' => 'Test User',
            'recovery_email' => null,
            'recovery_email_verified_at' => null,
            'password_hash' => password_hash('test-only-password', PASSWORD_BCRYPT),
            'must_change_password' => true,
            'temporary_password_expires_at' => null,
            'current_department_id' => $departmentId,
            'current_role_id' => $roleId,
            'preferred_locale' => 'ar',
            'status' => 'pending_first_login',
            'failed_login_attempts' => 0,
            'locked_until' => null,
            'password_changed_at' => null,
            'created_by_user_id' => null,
            'previous_user_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function assertRejected(callable $write, int $expectedErrno, string $scenario = 'restricted delete'): void
    {
        try {
            $write();
            $this->fail("MariaDB accepted the forbidden scenario: {$scenario}.");
        } catch (QueryException $exception) {
            $this->assertSame('23000', $exception->errorInfo[0], $scenario);
            $this->assertSame($expectedErrno, $exception->errorInfo[1], $scenario);
        }
    }
}
