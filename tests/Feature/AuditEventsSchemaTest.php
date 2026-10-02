<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AuditEventsSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private int $userId;

    private int $roleId;

    private int $otherRoleId;

    private int $actorDepartmentId;

    private int $scopeDepartmentId;

    private const OCCURRED = '2026-10-02 00:00:00.123456';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Audit schema requires isolated MariaDB CI.');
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
        $this->roleId = $this->createRole('owner');
        $this->otherRoleId = $this->createRole('department_head');
        $this->userId = $this->database->table('users')->insertGetId([
            'account_code' => 'OWN-AUDIT', 'display_name_ar' => 'مالك', 'display_name_en' => 'Owner',
            'must_change_password' => 0, 'current_role_id' => $this->roleId,
            'status' => 'pending_first_login', 'created_at' => self::OCCURRED, 'updated_at' => self::OCCURRED,
        ]);
        $this->actorDepartmentId = $this->createDepartment('AUDIT-ACTOR');
        $this->scopeDepartmentId = $this->createDepartment('AUDIT-SCOPE');
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function createRole(string $key): int
    {
        return $this->database->table('roles')->insertGetId([
            'key' => $key, 'name_ar' => 'دور', 'name_en' => 'Role', 'is_system' => 1,
            'created_at' => self::OCCURRED, 'updated_at' => self::OCCURRED,
        ]);
    }

    private function createDepartment(string $code): int
    {
        return $this->database->table('departments')->insertGetId([
            'code' => $code, 'name_ar' => 'قسم', 'name_en' => 'Department', 'status' => 'active',
            'display_order' => 1, 'created_at' => self::OCCURRED, 'updated_at' => self::OCCURRED,
        ]);
    }

    private function eventRow(): array
    {
        return ['event_type' => 'account_activated', 'result' => 'success', 'occurred_at' => self::OCCURRED];
    }

    private function assertRejected(callable $operation, int $expectedCode): void
    {
        try {
            $operation();
            $this->fail('Invalid audit persistence was accepted.');
        } catch (QueryException $error) {
            $this->assertSame($expectedCode, (int) ($error->errorInfo[1] ?? 0));
        }
    }

    public function test_storage_contract_keeps_scope_snapshots_and_origin_optional(): void
    {
        $table = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'audit_events'");
        $this->assertSame('InnoDB', $table->ENGINE);
        $this->assertSame('utf8mb4_unicode_ci', $table->TABLE_COLLATION);
        $columns = $this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, DATETIME_PRECISION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'audit_events'");
        $types = [
            'id' => 'bigint(20) unsigned', 'event_type' => 'varchar(80)',
            'actor_user_id' => 'bigint(20) unsigned', 'actor_role_id' => 'bigint(20) unsigned',
            'actor_department_id' => 'bigint(20) unsigned', 'subject_type' => 'varchar(80)',
            'subject_id' => 'bigint(20) unsigned', 'department_id' => 'bigint(20) unsigned',
            'request_id' => 'varchar(64)', 'reason' => 'varchar(1000)',
            'before_json' => 'longtext', 'after_json' => 'longtext', 'result' => 'varchar(16)',
            'error_reference' => 'varchar(64)', 'ip_address' => 'varchar(45)',
            'user_agent_summary' => 'varchar(255)', 'occurred_at' => 'datetime(6)',
        ];
        $this->assertCount(17, $columns);
        foreach ($columns as $column) {
            $this->assertSame($types[$column->COLUMN_NAME], $column->COLUMN_TYPE, $column->COLUMN_NAME);
            $this->assertSame(in_array($column->COLUMN_NAME, ['id', 'event_type', 'result', 'occurred_at'], true) ? 'NO' : 'YES', $column->IS_NULLABLE);
            if (in_array($column->COLUMN_NAME, ['event_type', 'subject_type', 'result', 'request_id', 'error_reference', 'ip_address'], true)) {
                $this->assertSame('ascii_bin', $column->COLLATION_NAME);
            }
            if ($column->COLUMN_NAME === 'occurred_at') {
                $this->assertSame(6, (int) $column->DATETIME_PRECISION);
            }
        }
        $foreignKeys = $this->database->select("SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'audit_events' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY COLUMN_NAME");
        $this->assertSame([
            'actor_department_id' => 'departments.id', 'actor_role_id' => 'roles.id',
            'actor_user_id' => 'users.id', 'department_id' => 'departments.id',
        ], array_column(array_map(fn ($key) => ['column' => $key->COLUMN_NAME, 'target' => $key->REFERENCED_TABLE_NAME.'.'.$key->REFERENCED_COLUMN_NAME], $foreignKeys), 'target', 'column'));
        $references = $this->database->select("SELECT REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'audit_events' ORDER BY REFERENCED_TABLE_NAME");
        $this->assertSame(['departments', 'departments', 'roles', 'users'], array_column($references, 'REFERENCED_TABLE_NAME'));
        foreach ($references as $reference) {
            $this->assertSame('RESTRICT', $reference->DELETE_RULE);
            $this->assertSame('RESTRICT', $reference->UPDATE_RULE);
        }
        $indexes = [];
        foreach ($this->database->select("SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'audit_events' ORDER BY INDEX_NAME, SEQ_IN_INDEX") as $index) {
            $indexes[$index->INDEX_NAME][] = $index->COLUMN_NAME;
        }
        $this->assertSame(['department_id', 'occurred_at', 'id'], $indexes['audit_events_department_index']);
        $this->assertSame(['subject_type', 'subject_id', 'occurred_at', 'id'], $indexes['audit_events_subject_index']);
        $this->assertSame(['actor_user_id', 'occurred_at', 'id'], $indexes['audit_events_actor_index']);
        $this->assertSame(['occurred_at', 'id'], $indexes['audit_events_occurred_index']);
        $this->assertSame(['actor_role_id'], $indexes['audit_events_actor_role_index']);
        $this->assertSame(['actor_department_id'], $indexes['audit_events_actor_department_index']);
    }

    // Cases: nullable pairs absent/present/mismatched; JSON null/object/empty object/non-object/malformed.
    public static function invalidEvents(): array
    {
        return [
            'uppercase event' => [['event_type' => 'Account_activated']],
            'trailing event dot' => [['event_type' => 'account.']],
            'trailing event newline' => [['event_type' => "account_activated\n"]],
            'blank event' => [['event_type' => '']],
            'wrong result' => [['result' => 'pending']],
            'subject without id' => [['subject_type' => 'user']],
            'id without subject' => [['subject_id' => 1]],
            'zero subject' => [['subject_type' => 'user', 'subject_id' => 0]],
            'invalid subject' => [['subject_type' => 'User', 'subject_id' => 1]],
            'trailing subject newline' => [['subject_type' => "user\n", 'subject_id' => 1]],
            'user without role' => [['actor_user_id' => 'fixture']],
            'role without user' => [['actor_role_id' => 'fixture']],
            'department without actor' => [['actor_department_id' => 'fixture']],
            'blank request' => [['request_id' => '   ']],
            'blank reason' => [['reason' => '   ']],
            'blank error' => [['error_reference' => '   ']],
            'blank ip' => [['ip_address' => '   ']],
            'blank agent' => [['user_agent_summary' => '   ']],
            'malformed before' => [['before_json' => '{']],
            'array before' => [['before_json' => '[]']],
            'scalar before' => [['before_json' => '1']],
            'json null before' => [['before_json' => 'null']],
            'malformed after' => [['after_json' => '{']],
            'array after' => [['after_json' => '[]']],
            'scalar after' => [['after_json' => '"text"']],
            'json null after' => [['after_json' => 'null']],
        ];
    }

    #[DataProvider('invalidEvents')]
    public function test_invalid_event_is_rejected(array $overrides): void
    {
        foreach (['actor_user_id' => $this->userId, 'actor_role_id' => $this->roleId, 'actor_department_id' => $this->actorDepartmentId] as $column => $fixtureId) {
            if (($overrides[$column] ?? null) === 'fixture') {
                $overrides[$column] = $fixtureId;
            }
        }
        $this->assertRejected(fn () => $this->database->table('audit_events')->insert(array_replace($this->eventRow(), $overrides)), 4025);
    }

    public function test_sparse_and_origin_events_preserve_microseconds_and_json_objects(): void
    {
        $sparseId = $this->database->table('audit_events')->insertGetId($this->eventRow());
        $originId = $this->database->table('audit_events')->insertGetId(array_replace($this->eventRow(), [
            'event_type' => 'login.lock_started', 'subject_type' => 'user', 'subject_id' => $this->userId,
            'result' => 'failure', 'before_json' => '{}', 'after_json' => '{"locked":true}',
            'request_id' => 'request-test', 'ip_address' => '2001:db8::1', 'error_reference' => 'SAFE-TEST',
        ]));
        $sparse = $this->database->table('audit_events')->find($sparseId);
        $this->assertNull($sparse->actor_user_id);
        $this->assertNull($sparse->subject_id);
        $this->assertSame(self::OCCURRED, $sparse->occurred_at);
        $origin = $this->database->table('audit_events')->find($originId);
        $this->assertNull($origin->actor_user_id);
        $this->assertSame('{}', $origin->before_json);
        $this->assertSame(['locked' => true], json_decode($origin->after_json, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame('request-test', $origin->request_id);
        $ownerId = $this->database->table('audit_events')->insertGetId(array_replace($this->eventRow(), [
            'actor_user_id' => $this->userId, 'actor_role_id' => $this->roleId,
        ]));
        $this->assertNull($this->database->table('audit_events')->find($ownerId)->actor_department_id);
    }

    public function test_actor_snapshots_and_record_scope_survive_role_changes_and_reject_orphans(): void
    {
        $row = array_replace($this->eventRow(), [
            'actor_user_id' => $this->userId, 'actor_role_id' => $this->roleId,
            'actor_department_id' => $this->actorDepartmentId, 'department_id' => $this->scopeDepartmentId,
        ]);
        $id = $this->database->table('audit_events')->insertGetId($row);
        $this->database->table('users')->where('id', $this->userId)->update(['current_role_id' => $this->otherRoleId, 'current_department_id' => $this->scopeDepartmentId]);
        $event = $this->database->table('audit_events')->find($id);
        $this->assertSame($this->roleId, (int) $event->actor_role_id);
        $this->assertSame($this->actorDepartmentId, (int) $event->actor_department_id);
        $this->assertSame($this->scopeDepartmentId, (int) $event->department_id);
        foreach (['actor_user_id', 'actor_role_id', 'actor_department_id', 'department_id'] as $column) {
            $this->assertRejected(fn () => $this->database->table('audit_events')->insert(array_replace($row, [$column => 1000000])), 1452);
        }
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->userId)->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('roles')->where('id', $this->roleId)->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('departments')->where('id', $this->actorDepartmentId)->delete(), 1451);
        $this->database->table('users')->where('id', $this->userId)->update(['current_department_id' => $this->actorDepartmentId]);
        $this->assertRejected(fn () => $this->database->table('departments')->where('id', $this->scopeDepartmentId)->delete(), 1451);
    }

    public function test_populated_audit_rollback_keeps_rows_and_transaction(): void
    {
        $id = $this->database->table('audit_events')->insertGetId($this->eventRow());
        $migration = require database_path('migrations/2026_10_02_000012_create_audit_events_table.php');
        try {
            $migration->down();
            $this->fail('Populated audit history must survive rollback.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated audit events.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertNotNull($this->database->table('audit_events')->find($id));
    }
}
