<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class UserStatusChangesSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private int $userId;

    private int $actorId;

    private const EFFECTIVE = '2026-10-02 00:00:00.123456';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Status history schema requires isolated MariaDB CI.');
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
        $roleId = $this->database->table('roles')->insertGetId([
            'key' => 'owner', 'name_ar' => 'مالك', 'name_en' => 'Owner', 'is_system' => 1,
            'created_at' => self::EFFECTIVE, 'updated_at' => self::EFFECTIVE,
        ]);
        $this->userId = $this->createUser($roleId, 'OWN-STATUS');
        $this->actorId = $this->createUser($roleId, 'OWN-STATUS-ACTOR');
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function createUser(int $roleId, string $code): int
    {
        return $this->database->table('users')->insertGetId([
            'account_code' => $code, 'display_name_ar' => 'مالك', 'display_name_en' => 'Owner',
            'current_role_id' => $roleId, 'must_change_password' => 0, 'status' => 'pending_first_login',
            'created_at' => self::EFFECTIVE, 'updated_at' => self::EFFECTIVE,
        ]);
    }

    private function statusRow(): array
    {
        return [
            'user_id' => $this->userId, 'from_status' => 'pending_first_login', 'to_status' => 'active',
            'changed_by_user_id' => $this->actorId, 'effective_at' => self::EFFECTIVE, 'created_at' => self::EFFECTIVE,
        ];
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid status history was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0));
        }
    }

    public function test_storage_contract_preserves_required_history_and_restricted_users(): void
    {
        $table = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_status_changes'");
        $this->assertSame('InnoDB', $table->ENGINE);
        $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);
        $columns = $this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, DATETIME_PRECISION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_status_changes'");
        $types = [
            'id' => 'bigint(20) unsigned', 'user_id' => 'bigint(20) unsigned',
            'from_status' => 'varchar(32)', 'to_status' => 'varchar(32)', 'reason' => 'varchar(1000)',
            'changed_by_user_id' => 'bigint(20) unsigned', 'effective_at' => 'datetime(6)',
            'created_at' => 'datetime(6)',
        ];
        $this->assertCount(8, $columns);
        foreach ($columns as $column) {
            $this->assertSame($types[$column->COLUMN_NAME], $column->COLUMN_TYPE, $column->COLUMN_NAME);
            $this->assertSame($column->COLUMN_NAME === 'reason' ? 'YES' : 'NO', $column->IS_NULLABLE);
            if (in_array($column->COLUMN_NAME, ['from_status', 'to_status'], true)) {
                $this->assertSame('utf8mb4_bin', $column->COLLATION_NAME);
            }
            if (in_array($column->COLUMN_NAME, ['effective_at', 'created_at'], true)) {
                $this->assertSame(6, (int) $column->DATETIME_PRECISION);
            }
        }
        $foreignKeys = $this->database->select("SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_status_changes' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME");
        $this->assertSame([
            'changed_by_user_id' => 'users.id', 'user_id' => 'users.id',
        ], array_column(array_map(fn ($key) => ['column' => $key->COLUMN_NAME, 'target' => $key->REFERENCED_TABLE_NAME.'.'.$key->REFERENCED_COLUMN_NAME], $foreignKeys), 'target', 'column'));
        $references = $this->database->select("SELECT REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_status_changes'");
        $this->assertCount(2, $references);
        foreach ($references as $reference) {
            $this->assertSame('users', $reference->REFERENCED_TABLE_NAME);
            $this->assertSame('RESTRICT', $reference->DELETE_RULE);
            $this->assertSame('RESTRICT', $reference->UPDATE_RULE);
        }
        $indexes = [];
        foreach ($this->database->select("SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_status_changes' ORDER BY INDEX_NAME, SEQ_IN_INDEX") as $index) {
            $indexes[$index->INDEX_NAME][] = $index->COLUMN_NAME;
        }
        $this->assertSame(['user_id', 'effective_at', 'id'], $indexes['user_status_changes_user_index']);
        $this->assertSame(['changed_by_user_id'], $indexes['user_status_changes_actor_index']);
    }

    public static function invalidChanges(): array
    {
        return [
            'unknown from' => [['from_status' => 'unknown']],
            'unknown to' => [['to_status' => 'unknown']],
            'from wrong case' => [['from_status' => 'Pending_first_login']],
            'to wrong case' => [['to_status' => 'Active']],
            'from trailing padding' => [['from_status' => 'pending_first_login ']],
            'to trailing padding' => [['to_status' => 'active ']],
            'no change' => [['to_status' => 'pending_first_login']],
            'future effective time' => [['effective_at' => '2026-10-02 00:00:00.123457']],
            'blank reason' => [['reason' => '   ']],
        ];
    }

    #[DataProvider('invalidChanges')]
    public function test_invalid_status_history_is_rejected(array $overrides): void
    {
        $this->assertRejected(fn () => $this->database->table('user_status_changes')->insert(array_replace($this->statusRow(), $overrides)), 4025);
    }

    public function test_history_preserves_all_status_values_without_granting_access_or_backfilling_users(): void
    {
        $this->assertSame(0, $this->database->table('user_status_changes')->count());
        foreach (['pending_first_login' => 'active', 'active' => 'suspended', 'suspended' => 'terminated', 'terminated' => 'pending_first_login'] as $from => $to) {
            $id = $this->database->table('user_status_changes')->insertGetId(array_replace($this->statusRow(), [
                'from_status' => $from, 'to_status' => $to, 'reason' => 'اختبار مخطط فقط',
                'created_at' => '2026-10-02 00:00:01.123456',
            ]));
            $history = $this->database->table('user_status_changes')->find($id);
            $this->assertSame($from, $history->from_status);
            $this->assertSame($to, $history->to_status);
            $this->assertSame(self::EFFECTIVE, $history->effective_at);
        }
        // These are schema-only rows: D-128 permanently terminates users; the future service must enforce that policy.
        // Transition authorization is a service rule; this schema must not invent a transition matrix.
        $this->assertSame('pending_first_login', $this->database->table('users')->where('id', $this->userId)->value('status'));
    }

    public function test_orphan_references_and_deleting_history_users_are_rejected(): void
    {
        foreach (['user_id', 'changed_by_user_id'] as $column) {
            $this->assertRejected(fn () => $this->database->table('user_status_changes')->insert(array_replace($this->statusRow(), [$column => 1000000])), 1452);
        }
        $this->database->table('user_status_changes')->insert($this->statusRow());
        foreach ([$this->userId, $this->actorId] as $id) {
            $this->assertRejected(fn () => $this->database->table('users')->where('id', $id)->delete(), 1451);
        }
    }

    public function test_populated_status_rollback_keeps_rows_and_transaction(): void
    {
        $id = $this->database->table('user_status_changes')->insertGetId($this->statusRow());
        $migration = require database_path('migrations/2026_10_02_000013_create_user_status_changes_table.php');
        try {
            $migration->down();
            $this->fail('Populated status history must survive rollback.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated user status changes.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertNotNull($this->database->table('user_status_changes')->find($id));
    }
}
