<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Schema for V2-b: shared command ledger, VIS sequence, preparation status, transition command FK and pending attachments. */
class VisaRequestCreateSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-18 00:00:00.123456';

    private const HASH = 'a3f1c2d4e5b60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Visa create schema requires isolated MariaDB CI.');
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
            'code' => 'VCSCHEMA', 'name_ar' => 'قسم اختبار', 'name_en' => 'Schema department', 'status' => 'active', 'display_order' => 1,
        ] + $times);
        foreach (['user' => 'CR-VCSCHEMA1', 'other' => 'CR-VCSCHEMA2'] as $fixture => $code) {
            $this->ids[$fixture] = $this->database->table('users')->insertGetId([
                'account_code' => $code, 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'must_change_password' => 0,
                'current_department_id' => $this->ids['department'], 'current_role_id' => $roleId, 'status' => 'active',
            ] + $times);
        }
        $this->ids['country'] = $this->database->table('visa_countries')->insertGetId(['name_ar' => 'دولة', 'name_en' => null, 'normalized_name' => 'دولة', 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['type'] = $this->database->table('visa_types')->insertGetId(['country_id' => $this->ids['country'], 'name_ar' => 'نوع', 'name_en' => null, 'normalized_name' => 'نوع', 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['request'] = $this->database->table('visa_requests')->insertGetId([
            'public_id' => 'VIS-900001', 'creator_user_id' => $this->ids['user'], 'department_id' => $this->ids['department'], 'request_mode' => 'visa',
            'country_id' => $this->ids['country'], 'visa_type_id' => $this->ids['type'], 'country_name_ar_snapshot' => 'دولة', 'visa_type_name_ar_snapshot' => 'نوع',
            'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'customer_type' => 'regular_customer', 'customer_name' => 'عميل',
            'submission_date' => '2026-10-18', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1,
        ] + $times);
    }

    private function command(array $overrides = []): array
    {
        static $sequence = 0;
        $sequence++;

        return array_replace([
            'actor_user_id' => $this->ids['user'], 'command_type' => 'visa_request.create', 'scope_key' => 'new',
            'idempotency_key' => sprintf('Key-%016d', $sequence), 'payload_hash' => self::HASH, 'state' => 'completed',
            'result_kind' => 'visa_request', 'result_id' => $this->ids['request'], 'created_at' => self::CREATED, 'completed_at' => self::CREATED,
        ], $overrides);
    }

    private function attachment(array $overrides = []): array
    {
        static $sequence = 0;
        $sequence++;

        return array_replace([
            'visa_request_id' => $this->ids['request'], 'attachment_context' => 'approved', 'storage_key' => hash('sha256', "attachment-$sequence"),
            'original_name' => 'جواز.pdf', 'safe_name' => 'جواز.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1024, 'sha256' => self::HASH,
            'scan_status' => 'pending_scan', 'uploaded_by_user_id' => $this->ids['user'], 'scanned_at' => null, 'available_at' => null,
            'removed_at' => null, 'removed_by_user_id' => null,
        ], $overrides);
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

    private function resolve(array $values): array
    {
        return array_map(fn ($value) => is_string($value) && str_starts_with($value, '@') ? $this->ids[substr($value, 1)] : $value, $values);
    }

    public function test_storage_contract_matches_new_tables(): void
    {
        $id = ['bigint(20) unsigned', 'NO', null];
        $ref = ['bigint(20) unsigned', 'YES', null];
        $ascii = fn (int $length, string $nullable = 'NO') => ["varchar($length)", $nullable, 'ascii_bin'];
        $hex = ['char(64)', 'NO', 'ascii_bin'];
        $time = ['datetime(6)', 'NO', null];
        $optionalTime = ['datetime(6)', 'YES', null];
        $text = ['varchar(255)', 'NO', 'utf8mb4_unicode_ci'];
        $expected = [
            'command_attempts' => [
                'id' => $id, 'actor_user_id' => $id, 'command_type' => $ascii(80), 'scope_key' => $ascii(120), 'idempotency_key' => $ascii(64),
                'payload_hash' => $hex, 'state' => $ascii(16), 'result_kind' => $ascii(80, 'YES'), 'result_id' => $ref,
                'created_at' => $time, 'completed_at' => $optionalTime,
            ],
            'visa_request_sequences' => ['id' => ['tinyint(3) unsigned', 'NO', null], 'next_value' => $id, 'updated_at' => $time],
            'visa_attachments' => [
                'id' => $id, 'visa_request_id' => $id, 'attachment_context' => $ascii(24), 'storage_key' => $hex, 'original_name' => $text,
                'safe_name' => $text, 'mime_type' => $ascii(40), 'size_bytes' => ['int(10) unsigned', 'NO', null], 'sha256' => $hex,
                'scan_status' => $ascii(16), 'uploaded_by_user_id' => $id, 'scanned_at' => $optionalTime, 'available_at' => $optionalTime,
                'removed_at' => $optionalTime, 'removed_by_user_id' => $ref,
            ],
        ];
        foreach ($expected as $table => $columns) {
            $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION], $table);
            $actual = [];
            foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]) as $column) {
                $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $column->COLLATION_NAME];
                $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL', "$table.$column->COLUMN_NAME");
            }
            ksort($actual);
            ksort($columns);
            $this->assertSame($columns, $actual, $table);
        }
    }

    public function test_indexes_foreign_keys_and_named_checks_match_contract(): void
    {
        $expectedIndexes = [
            'command_attempts' => [
                'PRIMARY:0' => ['id'],
                'command_attempts_actor_command_scope_key_unique:0' => ['actor_user_id', 'command_type', 'scope_key', 'idempotency_key'],
                'command_attempts_actor_created_id_index:1' => ['actor_user_id', 'created_at', 'id'],
            ],
            'visa_request_sequences' => ['PRIMARY:0' => ['id']],
            'visa_attachments' => [
                'PRIMARY:0' => ['id'], 'visa_attachments_storage_key_unique:0' => ['storage_key'],
                'visa_attachments_request_id_index:1' => ['visa_request_id', 'id'],
                'visa_attachments_uploaded_by_index:1' => ['uploaded_by_user_id'], 'visa_attachments_removed_by_index:1' => ['removed_by_user_id'],
            ],
        ];
        foreach ($expectedIndexes as $table => $expected) {
            $indexes = [];
            foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY BINARY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $index) {
                $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
            }
            ksort($indexes, SORT_STRING);
            ksort($expected, SORT_STRING);
            $this->assertSame($expected, $indexes, $table);
        }

        $references = $this->database->select("SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME IN ('command_attempts', 'visa_request_sequences', 'visa_attachments') AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY BINARY k.TABLE_NAME, BINARY k.COLUMN_NAME");
        $restrict = fn (string $table, string $column, string $target) => [$table, $column, $target, 'id', 'RESTRICT', 'RESTRICT'];
        $this->assertSame([
            $restrict('command_attempts', 'actor_user_id', 'users'),
            $restrict('visa_attachments', 'removed_by_user_id', 'users'),
            $restrict('visa_attachments', 'uploaded_by_user_id', 'users'),
            $restrict('visa_attachments', 'visa_request_id', 'visa_requests'),
        ], array_map(fn ($reference) => array_values((array) $reference), $references));

        $checks = $this->database->select("SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('command_attempts', 'visa_request_sequences', 'visa_attachments') AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY TABLE_NAME, BINARY CONSTRAINT_NAME");
        $named = [];
        foreach ($checks as $check) {
            $named[$check->TABLE_NAME][] = $check->CONSTRAINT_NAME;
        }
        $prefixed = fn (string $prefix, array $names) => array_map(fn ($name) => "chk_{$prefix}_$name", $names);
        $this->assertSame([
            'command_attempts' => $prefixed('command_attempts', ['command_type', 'idempotency_key', 'payload_hash', 'scope_key', 'state']),
            'visa_attachments' => $prefixed('visa_attachments', ['context', 'mime_type', 'original_name', 'removal', 'safe_name', 'scan_status', 'sha256', 'size', 'storage_key']),
            'visa_request_sequences' => $prefixed('visa_request_sequences', ['next_value', 'singleton']),
        ], $named);
    }

    public function test_sequence_is_one_initialized_singleton(): void
    {
        $rows = $this->database->table('visa_request_sequences')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('1', (string) $rows[0]->id);
        $this->assertGreaterThanOrEqual(1, (int) $rows[0]->next_value);
        $this->assertRejected(fn () => $this->database->table('visa_request_sequences')->insert(['id' => 2, 'next_value' => 1, 'updated_at' => self::CREATED]), 4025);
        $this->assertRejected(fn () => $this->database->table('visa_request_sequences')->insert(['id' => 1, 'next_value' => 1, 'updated_at' => self::CREATED]), 1062);
        $this->assertRejected(fn () => $this->database->table('visa_request_sequences')->where('id', 1)->update(['next_value' => 0]), 4025);
    }

    public function test_sequence_initialization_rollback_refuses_after_any_reservation(): void
    {
        $this->database->table('visa_request_sequences')->where('id', 1)->update(['next_value' => 2]);
        $migration = require database_path('migrations/2026_10_18_000025_initialize_visa_request_sequences.php');
        try {
            $migration->down();
            $this->fail('Sequence rollback after reservation must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame('Cannot roll back visa request sequence initialization after any number was reserved.', $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertSame('2', (string) $this->database->table('visa_request_sequences')->where('id', 1)->value('next_value'));
    }

    public function test_commands_are_unique_per_actor_type_scope_and_key(): void
    {
        $first = $this->command(['idempotency_key' => 'same-key-0000000001']);
        $this->database->table('command_attempts')->insert($first);
        $this->assertRejected(fn () => $this->database->table('command_attempts')->insert(array_replace($first, ['payload_hash' => str_repeat('b', 64)])), 1062);
        foreach ([['actor_user_id' => $this->ids['other']], ['command_type' => 'visa_request.resubmit'], ['scope_key' => 'visa_request:12']] as $distinct) {
            $this->database->table('command_attempts')->insert(array_replace($first, $distinct));
        }
        $this->database->table('command_attempts')->insert($this->command(['state' => 'processing', 'result_kind' => null, 'result_id' => null, 'completed_at' => null]));
        $this->database->table('command_attempts')->insert($this->command(['command_type' => 'chat.send', 'result_kind' => 'chat_message']));
        $this->assertSame(6, $this->database->table('command_attempts')->count());
        $this->assertRejected(fn () => $this->database->table('command_attempts')->insert($this->command(['actor_user_id' => (int) $this->database->table('users')->max('id') + 1000])), 1452);
        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->ids['user'])->delete(), 1451);
    }

    public static function invalidCommands(): array
    {
        return [
            'uppercase command' => [['command_type' => 'Visa_request.create'], 4025],
            'command with space' => [['command_type' => 'visa request'], 4025],
            'command with newline' => [['command_type' => "visa_request.create\n"], 4025],
            'blank scope' => [['scope_key' => ''], 4025],
            'scope with slash' => [['scope_key' => 'visa/12'], 4025],
            'short key' => [['idempotency_key' => 'short-key-123'], 4025],
            'key with underscore' => [['idempotency_key' => str_repeat('a', 8).'_'.str_repeat('b', 8)], 4025],
            'key over sixty four' => [['idempotency_key' => str_repeat('a', 65)], 1406],
            'uppercase hash' => [['payload_hash' => strtoupper(self::HASH)], 4025],
            'short hash' => [['payload_hash' => substr(self::HASH, 1)], 4025],
            'unknown state' => [['state' => 'failed'], 4025],
            'padded state' => [['state' => 'completed '], 4025],
            'completed without result' => [['result_kind' => null, 'result_id' => null], 4025],
            'completed without time' => [['completed_at' => null], 4025],
            'completed zero result' => [['result_id' => 0], 4025],
            'blank result kind' => [['result_kind' => ''], 4025],
            'result kind case' => [['result_kind' => 'Visa_request'], 4025],
            'processing with result' => [['state' => 'processing', 'completed_at' => null], 4025],
            'processing with time' => [['state' => 'processing', 'result_kind' => null, 'result_id' => null], 4025],
            'missing actor' => [['actor_user_id' => null], 1048],
        ];
    }

    #[DataProvider('invalidCommands')]
    public function test_invalid_commands_are_rejected(array $overrides, int $expectedCode): void
    {
        $row = $this->command($overrides);
        $this->assertRejected(fn () => $this->database->table('command_attempts')->insert($row), $expectedCode);
        $this->assertSame(0, $this->database->table('command_attempts')->count());
    }

    public function test_attachment_lifecycle_rows_and_references(): void
    {
        $pending = $this->database->table('visa_attachments')->insertGetId($this->attachment());
        $this->database->table('visa_attachments')->insert($this->attachment(['scan_status' => 'available', 'scanned_at' => self::CREATED, 'available_at' => self::CREATED, 'mime_type' => 'image/webp', 'size_bytes' => 10485760]));
        $this->database->table('visa_attachments')->insert($this->attachment(['scan_status' => 'quarantined', 'scanned_at' => self::CREATED, 'mime_type' => 'image/jpeg', 'size_bytes' => 1]));
        $this->database->table('visa_attachments')->insert($this->attachment(['scan_status' => 'removed', 'removed_at' => self::CREATED, 'removed_by_user_id' => $this->ids['other'], 'mime_type' => 'image/png']));
        $this->assertSame(4, $this->database->table('visa_attachments')->count());
        $key = $this->database->table('visa_attachments')->where('id', $pending)->value('storage_key');
        $this->assertRejected(fn () => $this->database->table('visa_attachments')->insert($this->attachment(['storage_key' => $key])), 1062);
        $this->assertRejected(fn () => $this->database->table('visa_attachments')->insert($this->attachment(['visa_request_id' => $this->ids['request'] + 1000])), 1452);
        $this->assertRejected(fn () => $this->database->table('visa_requests')->where('id', $this->ids['request'])->delete(), 1451);
    }

    public static function invalidAttachments(): array
    {
        return [
            'review context before review tables' => [['attachment_context' => 'entry_correction'], 4025],
            'padded context' => [['attachment_context' => 'approved '], 4025],
            'client path key' => [['storage_key' => str_pad('../etc/passwd', 64, 'a')], 4025],
            'uppercase key' => [['storage_key' => strtoupper(hash('sha256', 'x'))], 4025],
            'blank original name' => [['original_name' => '  '], 4025],
            'newline original name' => [['original_name' => "a\n.pdf"], 4025],
            'blank safe name' => [['safe_name' => ''], 4025],
            'gif mime' => [['mime_type' => 'image/gif'], 4025],
            'mime case' => [['mime_type' => 'Application/pdf'], 4025],
            'empty file' => [['size_bytes' => 0], 4025],
            'over ten mebibytes' => [['size_bytes' => 10485761], 4025],
            'uppercase sha' => [['sha256' => strtoupper(self::HASH)], 4025],
            'unknown scan status' => [['scan_status' => 'clean'], 4025],
            'scan status case' => [['scan_status' => 'Pending_scan'], 4025],
            'pending with scan time' => [['scanned_at' => self::CREATED], 4025],
            'pending with available time' => [['available_at' => self::CREATED], 4025],
            'available without scan time' => [['scan_status' => 'available', 'available_at' => self::CREATED], 4025],
            'available without available time' => [['scan_status' => 'available', 'scanned_at' => self::CREATED], 4025],
            'removed without removal' => [['scan_status' => 'removed'], 4025],
            'removal time without actor' => [['removed_at' => self::CREATED], 4025],
            'removal actor without time' => [['removed_by_user_id' => '@user'], 4025],
            'removal pair on pending file' => [['removed_at' => self::CREATED, 'removed_by_user_id' => '@user'], 4025],
            'removal pair on available file' => [['scan_status' => 'available', 'scanned_at' => self::CREATED, 'available_at' => self::CREATED, 'removed_at' => self::CREATED, 'removed_by_user_id' => '@user'], 4025],
            'removal pair on quarantined file' => [['scan_status' => 'quarantined', 'scanned_at' => self::CREATED, 'removed_at' => self::CREATED, 'removed_by_user_id' => '@user'], 4025],
            'missing uploader' => [['uploaded_by_user_id' => null], 1048],
        ];
    }

    #[DataProvider('invalidAttachments')]
    public function test_invalid_attachments_are_rejected(array $overrides, int $expectedCode): void
    {
        $row = $this->attachment($this->resolve($overrides));
        $this->assertRejected(fn () => $this->database->table('visa_attachments')->insert($row), $expectedCode);
        $this->assertSame(0, $this->database->table('visa_attachments')->count());
    }

    public static function populatedMigrations(): array
    {
        return [
            'commands' => ['2026_10_18_000023_create_command_attempts_table.php', 'down', 'command_attempts', 'Refusing rollback of populated command attempts.'],
            'sequence table' => ['2026_10_18_000024_create_visa_request_sequences_table.php', 'down', 'visa_request_sequences', 'Refusing rollback of an initialized visa request sequence.'],
            'preparation down' => ['2026_10_18_000026_add_preparation_status_to_visa_requests.php', 'down', 'visa_requests', 'Refusing rollback of preparation status on populated visa requests.'],
            'preparation up' => ['2026_10_18_000026_add_preparation_status_to_visa_requests.php', 'up', 'visa_requests', 'Refusing to add preparation status to populated visa requests.'],
            'transition command down' => ['2026_10_18_000027_add_command_id_to_visa_state_transitions.php', 'down', 'visa_state_transitions', 'Refusing rollback of command references on populated visa state transitions.'],
            'transition command up' => ['2026_10_18_000027_add_command_id_to_visa_state_transitions.php', 'up', 'visa_state_transitions', 'Refusing to add a command reference to populated visa state transitions.'],
            'attachments' => ['2026_10_18_000028_create_visa_attachments_table.php', 'down', 'visa_attachments', 'Refusing rollback of populated visa attachments.'],
        ];
    }

    /** Guards run before any DDL, so the surrounding transaction and every row survive. */
    #[DataProvider('populatedMigrations')]
    public function test_populated_migrations_refuse_without_ddl(string $file, string $direction, string $table, string $message): void
    {
        $command = $this->database->table('command_attempts')->insertGetId($this->command());
        $rows = [
            'command_attempts' => fn () => $command,
            'visa_request_sequences' => fn () => 1,
            'visa_requests' => fn () => $this->ids['request'],
            'visa_state_transitions' => fn () => $this->database->table('visa_state_transitions')->insertGetId([
                'visa_request_id' => $this->ids['request'], 'from_status' => null, 'to_status' => 'submitted', 'event_type' => 'created',
                'actor_user_id' => $this->ids['user'], 'actor_role_snapshot' => 'employee', 'occurred_at' => self::CREATED, 'command_id' => $command,
            ]),
            'visa_attachments' => fn () => $this->database->table('visa_attachments')->insertGetId($this->attachment()),
        ];
        $id = $rows[$table]();
        $migration = require database_path("migrations/$file");
        try {
            $migration->{$direction}();
            $this->fail("Populated $table must refuse $direction.");
        } catch (RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel());
        $this->assertNotNull($this->database->table($table)->find($id));
    }
}
