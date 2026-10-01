<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class UserSessionsSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private int $userId;

    private int $actorId;

    private const CREATED = '2026-10-02 00:00:00.123456';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('User sessions schema requires isolated MariaDB CI.');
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
            'key' => 'owner', 'name_ar' => 'المالك', 'name_en' => 'Owner', 'is_system' => 1,
            'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ]);
        $this->userId = $this->createUser($roleId, 'OWN-SESSION');
        $this->actorId = $this->createUser($roleId, 'OWN-ACTOR');
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function createUser(int $roleId, string $accountCode): int
    {
        return $this->database->table('users')->insertGetId([
            'account_code' => $accountCode, 'display_name_ar' => 'مالك', 'display_name_en' => 'Owner',
            'must_change_password' => 0,
            'current_role_id' => $roleId, 'status' => 'pending_first_login',
            'created_at' => self::CREATED, 'updated_at' => self::CREATED,
        ]);
    }

    private function sessionRow(): array
    {
        return [
            'user_id' => $this->userId, 'session_hash' => hash('sha256', random_bytes(32)),
            'device_key_hash' => hash('sha256', random_bytes(32)), 'device_name' => 'Chrome on Windows',
            'user_agent_summary' => 'Chrome / Windows', 'ip_address' => '2001:db8::1',
            'created_at' => self::CREATED, 'last_activity_at' => self::CREATED,
            'idle_expires_at' => '2026-10-02 01:00:00.123456', 'absolute_expires_at' => '2026-10-02 12:00:00.123456',
        ];
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid user session persistence was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0));
        }
    }

    public function test_storage_contract_preserves_hashes_history_and_restricted_references(): void
    {
        $table = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_sessions'");
        $this->assertSame('InnoDB', $table->ENGINE);
        $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);
        $references = $this->database->select("SELECT REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_sessions'");
        $this->assertCount(2, $references);
        foreach ($references as $reference) {
            $this->assertSame('users', $reference->REFERENCED_TABLE_NAME);
            $this->assertSame('RESTRICT', $reference->DELETE_RULE);
            $this->assertSame('RESTRICT', $reference->UPDATE_RULE);
        }
        foreach (['session_hash', 'device_key_hash'] as $hashColumn) {
            $column = $this->database->selectOne("SELECT DATA_TYPE, COLLATION_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_sessions' AND COLUMN_NAME = ?", [$hashColumn]);
            $this->assertSame('char', $column->DATA_TYPE);
            $this->assertSame('ascii_bin', $column->COLLATION_NAME);
            $this->assertSame(64, (int) $column->CHARACTER_MAXIMUM_LENGTH);
        }
        $times = $this->database->select("SELECT DATETIME_PRECISION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_sessions' AND DATA_TYPE = 'datetime'");
        $this->assertCount(5, $times);
        foreach ($times as $column) {
            $this->assertSame(6, (int) $column->DATETIME_PRECISION);
        }
        $index = $this->database->select("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_sessions' AND INDEX_NAME = 'user_sessions_active_index' ORDER BY SEQ_IN_INDEX");
        $this->assertSame(['user_id', 'revoked_at', 'absolute_expires_at', 'id'], array_column($index, 'COLUMN_NAME'));
        $columns = $this->database->select("SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_sessions'");
        $this->assertCount(14, $columns);
        foreach ($columns as $column) {
            $expectedNullable = in_array($column->COLUMN_NAME, ['revoked_at', 'revoked_by_user_id', 'revocation_reason'], true) ? 'YES' : 'NO';
            $this->assertSame($expectedNullable, $column->IS_NULLABLE, $column->COLUMN_NAME);
        }
    }

    #[DataProvider('invalidSessionRows')]
    public function test_invalid_session_state_is_rejected_without_persisting_it(array $changes): void
    {
        if (isset($changes['revoked_by_user_id'])) {
            $changes['revoked_by_user_id'] = $this->actorId;
        }
        $this->assertRejected(fn () => $this->database->table('user_sessions')->insert(array_replace($this->sessionRow(), $changes)), 4025);
        $this->assertSame(0, $this->database->table('user_sessions')->count());
    }

    public static function invalidSessionRows(): array
    {
        $cases = [];
        foreach (['session_hash', 'device_key_hash'] as $column) {
            foreach (['short' => str_repeat('a', 63), 'uppercase' => str_repeat('A', 64), 'nonhex' => str_repeat('g', 64)] as $label => $hash) {
                $cases[$column.' '.$label] = [[$column => $hash]];
            }
        }
        foreach (['device_name', 'user_agent_summary', 'ip_address'] as $column) {
            $cases['blank '.$column] = [[$column => '   ']];
        }

        return $cases + [
            'activity predates creation' => [['last_activity_at' => '2026-10-01 23:59:59.123456', 'idle_expires_at' => '2026-10-02 00:59:59.123456']],
            'absolute beyond ceiling' => [['absolute_expires_at' => '2026-10-02 12:00:00.123457']],
            'idle equals activity' => [['idle_expires_at' => self::CREATED]],
            'idle beyond ceiling' => [['idle_expires_at' => '2026-10-02 01:00:00.123457']],
            'idle beyond absolute' => [['absolute_expires_at' => '2026-10-02 00:30:00.123456']],
            'revoked without reason' => [['revoked_at' => self::CREATED]],
            'reason without revoked time' => [['revocation_reason' => 'password_changed']],
            'unknown reason' => [['revoked_at' => self::CREATED, 'revocation_reason' => 'unknown']],
            'actor without revocation' => [['revoked_by_user_id' => 1]],
            'revoked before creation' => [['revoked_at' => '2026-10-01 23:59:59.123456', 'revocation_reason' => 'password_changed']],
            'logout without actor' => [['revoked_at' => self::CREATED, 'revocation_reason' => 'logout']],
            'self revoke without actor' => [['revoked_at' => self::CREATED, 'revocation_reason' => 'user_revoked']],
            'admin revoke without actor' => [['revoked_at' => self::CREATED, 'revocation_reason' => 'admin_revoked']],
        ];
    }

    public function test_valid_lifecycle_boundaries_preserve_device_and_revocation_history(): void
    {
        $row = $this->sessionRow();
        $id = $this->database->table('user_sessions')->insertGetId($row);
        $this->database->table('user_sessions')->where('id', $id)->update([
            'last_activity_at' => '2026-10-02 11:30:00.123456', 'idle_expires_at' => $row['absolute_expires_at'],
            'revoked_at' => '2026-10-02 11:31:00.123456', 'revoked_by_user_id' => $this->userId, 'revocation_reason' => 'logout',
        ]);
        $this->assertSame('logout', $this->database->table('user_sessions')->where('id', $id)->value('revocation_reason'));
        $this->database->table('user_sessions')->insert(array_replace($row, ['session_hash' => hash('sha256', random_bytes(32))]));
        $this->assertSame(2, $this->database->table('user_sessions')->where('device_key_hash', $row['device_key_hash'])->count());
        $this->assertRejected(fn () => $this->database->table('user_sessions')->insert(array_replace($row, ['user_id' => $this->actorId])), 1062);
    }

    public function test_references_and_self_actor_rules_reject_invalid_changes(): void
    {
        $row = $this->sessionRow();
        $id = $this->database->table('user_sessions')->insertGetId($row);
        $this->assertRejected(fn () => $this->database->table('user_sessions')->where('id', $id)->update(['user_id' => $this->actorId + 1000000]), 1452);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->userId)->delete(), 1451);
        foreach (['logout', 'user_revoked'] as $reason) {
            $this->assertRejected(fn () => $this->database->table('user_sessions')->where('id', $id)->update([
                'revoked_at' => self::CREATED, 'revocation_reason' => $reason, 'revoked_by_user_id' => $this->actorId,
            ]), 4025);
        }
        $this->assertRejected(fn () => $this->database->table('user_sessions')->where('id', $id)->update([
            'revoked_at' => self::CREATED, 'revocation_reason' => 'admin_revoked', 'revoked_by_user_id' => $this->userId,
        ]), 4025);
        $this->assertRejected(fn () => $this->database->table('user_sessions')->where('id', $id)->update([
            'revoked_at' => self::CREATED, 'revocation_reason' => 'admin_revoked', 'revoked_by_user_id' => $this->actorId + 1000000,
        ]), 1452);
        $this->database->table('user_sessions')->where('id', $id)->update([
            'revoked_at' => self::CREATED, 'revocation_reason' => 'admin_revoked', 'revoked_by_user_id' => $this->actorId,
        ]);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->actorId)->delete(), 1451);
        $this->assertSame(1, $this->database->table('user_sessions')->count());
    }

    public function test_rollback_refuses_populated_sessions_without_losing_history(): void
    {
        $this->database->table('user_sessions')->insert($this->sessionRow());
        $migration = require database_path('migrations/2026_10_02_000011_create_user_sessions_table.php');
        try {
            $migration->down();
            $this->fail('Populated session history must survive rollback.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated user sessions.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertSame(1, $this->database->table('user_sessions')->count());
    }
}
