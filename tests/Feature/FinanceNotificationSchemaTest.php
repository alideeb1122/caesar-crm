<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Schema for V-FIN1b: finance notification, recipient and attachment snapshots (D-145, D-152, D-156, D-157, D-194). */
class FinanceNotificationSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-22 07:00:00.000000';

    private const T0 = '2026-10-22 08:00:00.000000';

    private const T1 = '2026-10-22 09:00:00.000000';

    private const TABLES = ['notification' => 'finance_notifications', 'recipient' => 'finance_recipients', 'attachment' => 'finance_notification_attachments'];

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Finance notification schema requires isolated MariaDB CI.');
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
        $this->createFixtures('FNOTIFY', 940001);
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && $this->database->transactionLevel() > 0) {
            $this->database->rollBack();
        }
        parent::tearDown();
    }

    private function createFixtures(string $code, int $publicNumber): void
    {
        $times = ['created_at' => self::CREATED, 'updated_at' => self::CREATED];
        $roleId = $this->database->table('roles')->where('key', 'employee')->value('id')
            ?? $this->database->table('roles')->insertGetId(['key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1] + $times);
        $this->ids['department'] = $this->database->table('departments')->insertGetId([
            'code' => $code, 'name_ar' => 'قسم اختبار', 'name_en' => 'Finance notification department', 'status' => 'active', 'display_order' => 1,
        ] + $times);
        foreach (['user' => "CR-{$code}1", 'head' => "CR-{$code}2"] as $fixture => $accountCode) {
            $this->ids[$fixture] = $this->database->table('users')->insertGetId([
                'account_code' => $accountCode, 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'must_change_password' => 0,
                'current_department_id' => $this->ids['department'], 'current_role_id' => $roleId, 'status' => 'active',
            ] + $times);
        }
        $this->ids['country'] = $this->database->table('visa_countries')->insertGetId(['name_ar' => "دولة $code", 'name_en' => null, 'normalized_name' => "دولة $code", 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['type'] = $this->database->table('visa_types')->insertGetId(['country_id' => $this->ids['country'], 'name_ar' => 'نوع', 'name_en' => null, 'normalized_name' => 'نوع', 'status' => 'active', 'display_order' => 1] + $times);
        // request has approved versions 1 and 2; other_request only version 1, so version 2 must not bind across requests.
        foreach (['request' => 2, 'other_request' => 1] as $fixture => $versions) {
            $this->ids[$fixture] = $this->database->table('visa_requests')->insertGetId([
                'public_id' => 'VIS-'.$publicNumber++, 'creator_user_id' => $this->ids['user'], 'department_id' => $this->ids['department'], 'request_mode' => 'visa',
                'country_id' => $this->ids['country'], 'visa_type_id' => $this->ids['type'], 'country_name_ar_snapshot' => 'دولة', 'visa_type_name_ar_snapshot' => 'نوع',
                'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل',
                'submission_date' => '2026-10-22', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
                'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => $versions,
            ] + $times);
            foreach (range(1, $versions) as $version) {
                $this->database->table('visa_request_versions')->insert([
                    'visa_request_id' => $this->ids[$fixture], 'version_number' => $version, 'approved_snapshot' => '{"request_mode":"visa"}',
                    'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
                    'approved_by_user_id' => $this->ids['user'], 'approved_at' => self::CREATED, 'locked_at' => null,
                ]);
            }
            // Files stay pending_scan: these tables never establish readiness (D-249), the producer must check it.
            $this->ids[str_replace('request', 'attachment', $fixture)] = $this->database->table('visa_attachments')->insertGetId([
                'visa_request_id' => $this->ids[$fixture], 'attachment_context' => 'approved', 'storage_key' => hash('sha256', "$code-$fixture"),
                'original_name' => 'Passport scan.pdf', 'safe_name' => 'Passport_scan.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1,
                'sha256' => str_repeat('b', 64), 'scan_status' => 'pending_scan', 'uploaded_by_user_id' => $this->ids['user'],
            ]);
        }
        $this->ids['notification'] = $this->insertId('notification', ['record_version' => 1, 'event_type' => 'request', 'event_key' => 'fin-test-1']);
        $this->ids['other_notification'] = $this->insertId('notification', [
            'visa_request_id' => '@other_request', 'record_version' => 1, 'event_type' => 'request', 'event_key' => 'fin-test-other',
        ]);
    }

    private function row(string $kind, array $overrides = []): array
    {
        $defaults = match ($kind) {
            'notification' => [
                'visa_request_id' => '@request', 'record_version' => 2, 'department_id' => '@department', 'creator_user_id' => '@user',
                'event_type' => 'approved_change', 'event_key' => 'fin-test-2', 'payload_snapshot' => '{"public_id":"VIS-940001"}', 'status' => 'queued',
                'created_at' => self::T0, 'next_attempt_at' => self::T0, 'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
            ],
            'recipient' => ['finance_notification_id' => '@notification', 'email_snapshot' => 'finance@example.test', 'delivery_status' => 'queued', 'delivered_at' => null],
            'attachment' => [
                'finance_notification_id' => '@notification', 'visa_attachment_id' => '@attachment', 'filename_snapshot' => 'Passport_scan.pdf',
                'sha256_snapshot' => str_repeat('b', 64),
            ],
        };

        return $this->resolve(array_replace($defaults, $overrides));
    }

    private function insertId(string $kind, array $overrides = []): int
    {
        return $this->database->table(self::TABLES[$kind])->insertGetId($this->row($kind, $overrides));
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

    public function test_storage_contract_matches_finance_snapshot_tables(): void
    {
        $id = ['bigint(20) unsigned', 'NO', null];
        $ref = ['bigint(20) unsigned', 'YES', null];
        $optionalTime = ['datetime(6)', 'YES', null];
        $expected = [
            'finance_notifications' => [
                // 000053/000058: exactly one typed owner, visa request, air ticket or ground order (chk_finance_notifications_owner).
                'id' => $id, 'visa_request_id' => $ref, 'air_ticket_id' => $ref, 'ground_transport_order_id' => $ref, 'preparation_checked_at' => $optionalTime, 'record_version' => ['int(10) unsigned', 'NO', null], 'department_id' => $id, 'creator_user_id' => $id,
                'event_type' => ['varchar(32)', 'NO', 'ascii_bin'], 'event_key' => ['varchar(191)', 'NO', 'ascii_bin'], 'payload_snapshot' => ['longtext', 'NO', '*'],
                'status' => ['varchar(24)', 'NO', 'ascii_bin'], 'created_at' => ['datetime(6)', 'NO', null], 'next_attempt_at' => $optionalTime,
                'delivered_at' => $optionalTime, 'previous_notification_id' => $ref, 'superseded_by_id' => $ref,
            ],
            'finance_recipients' => [
                'id' => $id, 'finance_notification_id' => $id, 'email_snapshot' => ['varchar(254)', 'NO', 'ascii_bin'],
                'delivery_status' => ['varchar(24)', 'NO', 'ascii_bin'], 'delivered_at' => $optionalTime,
            ],
            'finance_notification_attachments' => [
                'id' => $id, 'finance_notification_id' => $id, 'visa_attachment_id' => $ref, 'reservation_attachment_id' => $ref, 'filename_snapshot' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci'],
                'sha256_snapshot' => ['char(64)', 'NO', 'ascii_bin'],
            ],
        ];
        foreach ($expected as $table => $columns) {
            $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION], $table);
            $actual = [];
            foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]) as $column) {
                $collation = ($columns[$column->COLUMN_NAME][2] ?? null) === '*' ? '*' : $column->COLLATION_NAME;
                $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $collation];
                // Snapshots and delivery states are written explicitly by the future producer; nothing may silently default.
                $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL', "$table.$column->COLUMN_NAME");
            }
            ksort($actual);
            ksort($columns);
            $this->assertSame($columns, $actual, $table);
        }
    }

    public function test_indexes_foreign_keys_and_named_checks_match_contract(): void
    {
        // Explicit keys are asserted by name; InnoDB-generated foreign-key backing indexes are asserted by columns only.
        $expected = [
            'finance_notifications' => [[
                'PRIMARY:0' => ['id'], 'finance_notifications_event_key_unique:0' => ['event_key'],
                'finance_notifications_business_event_unique:0' => ['visa_request_id', 'record_version', 'event_type'],
                'finance_notifications_request_id_unique:0' => ['visa_request_id', 'id'],
                'finance_notifications_status_schedule_index:1' => ['status', 'next_attempt_at', 'id'],
                'finance_notifications_department_status_index:1' => ['department_id', 'status', 'created_at', 'id'],
                'finance_notifications_creator_index:1' => ['creator_user_id'],
                'finance_notifications_ticket_event_unique:0' => ['air_ticket_id', 'record_version', 'event_type'],
                'finance_notifications_ticket_id_unique:0' => ['air_ticket_id', 'id'],
                'finance_notifications_ticket_previous_index:1' => ['air_ticket_id', 'previous_notification_id'],
                'finance_notifications_ticket_superseded_index:1' => ['air_ticket_id', 'superseded_by_id'],
                'finance_notifications_ticket_preparation_index:1' => ['status', 'next_attempt_at', 'preparation_checked_at', 'id'],
                'finance_notifications_ground_event_unique:0' => ['ground_transport_order_id', 'record_version', 'event_type'],
                'finance_notifications_ground_id_unique:0' => ['ground_transport_order_id', 'id'],
                'finance_notifications_ground_previous_index:1' => ['ground_transport_order_id', 'previous_notification_id'],
                'finance_notifications_ground_superseded_index:1' => ['ground_transport_order_id', 'superseded_by_id'],
            ], [['visa_request_id', 'previous_notification_id'], ['visa_request_id', 'superseded_by_id']]],
            'finance_recipients' => [[
                'PRIMARY:0' => ['id'], 'finance_recipients_notification_email_unique:0' => ['finance_notification_id', 'email_snapshot'],
                'finance_recipients_notification_status_index:1' => ['finance_notification_id', 'delivery_status'],
            ], []],
            'finance_notification_attachments' => [[
                'PRIMARY:0' => ['id'], 'finance_notification_attachments_pair_unique:0' => ['finance_notification_id', 'visa_attachment_id'],
                'finance_notification_attachments_visa_index:1' => ['visa_attachment_id'],
                'finance_notification_attachments_reservation_pair_unique:0' => ['finance_notification_id', 'reservation_attachment_id'],
                'finance_notification_attachments_reservation_index:1' => ['reservation_attachment_id'],
            ], []],
        ];
        foreach ($expected as $table => [$named, $generated]) {
            $indexes = [];
            foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $index) {
                $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
            }
            $actualNamed = array_intersect_key($indexes, $named);
            ksort($actualNamed, SORT_STRING);
            ksort($named, SORT_STRING);
            $this->assertSame($named, $actualNamed, $table);
            $others = array_values(array_diff_key($indexes, $named));
            sort($others);
            $this->assertSame($generated, $others, $table);
        }

        $tables = "'finance_notifications', 'finance_recipients', 'finance_notification_attachments'";
        $references = $this->database->select("SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS columns, k.REFERENCED_TABLE_NAME, GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS referenced, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME IN ($tables) AND k.REFERENCED_TABLE_NAME IS NOT NULL GROUP BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE, r.UPDATE_RULE ORDER BY BINARY k.TABLE_NAME, BINARY k.CONSTRAINT_NAME");
        $restrict = fn (string $table, string $name, string $columns, string $target, string $targetColumns = 'id') => [$table, $name, $columns, $target, $targetColumns, 'RESTRICT', 'RESTRICT'];
        $this->assertSame([
            $restrict('finance_notification_attachments', 'finance_notification_attachments_notification_foreign', 'finance_notification_id', 'finance_notifications'),
            $restrict('finance_notification_attachments', 'finance_notification_attachments_reservation_foreign', 'reservation_attachment_id', 'reservation_attachments'),
            $restrict('finance_notification_attachments', 'finance_notification_attachments_visa_foreign', 'visa_attachment_id', 'visa_attachments'),
            $restrict('finance_notifications', 'finance_notifications_creator_foreign', 'creator_user_id', 'users'),
            $restrict('finance_notifications', 'finance_notifications_department_foreign', 'department_id', 'departments'),
            $restrict('finance_notifications', 'finance_notifications_ground_foreign', 'ground_transport_order_id', 'ground_transport_orders'),
            $restrict('finance_notifications', 'finance_notifications_ground_previous_foreign', 'ground_transport_order_id,previous_notification_id', 'finance_notifications', 'ground_transport_order_id,id'),
            $restrict('finance_notifications', 'finance_notifications_ground_superseded_by_foreign', 'ground_transport_order_id,superseded_by_id', 'finance_notifications', 'ground_transport_order_id,id'),
            $restrict('finance_notifications', 'finance_notifications_previous_foreign', 'visa_request_id,previous_notification_id', 'finance_notifications', 'visa_request_id,id'),
            $restrict('finance_notifications', 'finance_notifications_request_foreign', 'visa_request_id', 'visa_requests'),
            $restrict('finance_notifications', 'finance_notifications_superseded_by_foreign', 'visa_request_id,superseded_by_id', 'finance_notifications', 'visa_request_id,id'),
            $restrict('finance_notifications', 'finance_notifications_ticket_foreign', 'air_ticket_id', 'air_tickets'),
            $restrict('finance_notifications', 'finance_notifications_ticket_previous_foreign', 'air_ticket_id,previous_notification_id', 'finance_notifications', 'air_ticket_id,id'),
            $restrict('finance_notifications', 'finance_notifications_ticket_superseded_by_foreign', 'air_ticket_id,superseded_by_id', 'finance_notifications', 'air_ticket_id,id'),
            $restrict('finance_notifications', 'finance_notifications_version_foreign', 'visa_request_id,record_version', 'visa_request_versions', 'visa_request_id,version_number'),
            $restrict('finance_recipients', 'finance_recipients_notification_foreign', 'finance_notification_id', 'finance_notifications'),
        ], array_map(fn ($reference) => array_values((array) $reference), $references));

        $named = [];
        foreach ($this->database->select("SELECT TABLE_NAME, CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ($tables) AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY TABLE_NAME, BINARY CONSTRAINT_NAME") as $check) {
            $named[$check->TABLE_NAME][] = $check->CONSTRAINT_NAME;
        }
        $prefixed = fn (string $prefix, array $names) => array_map(fn ($name) => "chk_{$prefix}_$name", $names);
        $this->assertSame([
            'finance_notification_attachments' => $prefixed('finance_notification_attachments', ['filename', 'owner', 'sha256']),
            'finance_notifications' => $prefixed('finance_notifications', ['delivery', 'event_key', 'event_type', 'ground_links', 'owner', 'payload', 'preparation', 'references', 'schedule', 'status', 'supersession', 'ticket_links', 'times']),
            'finance_recipients' => $prefixed('finance_recipients', ['delivery', 'email', 'status']),
        ], $named);
    }

    public static function validRows(): array
    {
        $idle = ['next_attempt_at' => null];

        return [
            'notification queued' => ['notification', []],
            'notification processing' => ['notification', ['status' => 'processing'] + $idle],
            'notification waiting for retry' => ['notification', ['status' => 'retry_wait', 'next_attempt_at' => self::T1]],
            'notification partial' => ['notification', ['status' => 'partial', 'next_attempt_at' => self::T1]],
            'notification delivered' => ['notification', ['status' => 'delivered', 'delivered_at' => self::T1] + $idle],
            'notification delivered at creation microsecond' => ['notification', ['status' => 'delivered', 'delivered_at' => self::T0] + $idle],
            'notification needs attention' => ['notification', ['status' => 'failed_attention'] + $idle],
            'notification with uncertain outcome' => ['notification', ['status' => 'unknown'] + $idle],
            'administrative correction referencing previous' => ['notification', ['event_type' => 'administrative_correction', 'previous_notification_id' => '@notification']],
            'void event' => ['notification', ['event_type' => 'void']],
            'request event on later version' => ['notification', ['event_type' => 'request']],
            'other request own version' => ['notification', ['visa_request_id' => '@other_request', 'record_version' => 1, 'event_type' => 'void']],
            'structured unicode payload' => ['notification', ['payload_snapshot' => '{"customer_name": "عميل", "changes": [{"field": "phone", "before": "1", "after": "2"}]}']],
            'longest event key' => ['notification', ['event_key' => str_repeat('k', 191)]],
            'punctuated event key' => ['notification', ['event_key' => 'visa:VIS-940001:v2:approved_change']],
            'recipient queued' => ['recipient', []],
            'recipient processing' => ['recipient', ['delivery_status' => 'processing']],
            'recipient waiting for retry' => ['recipient', ['delivery_status' => 'retry_wait']],
            'recipient delivered' => ['recipient', ['delivery_status' => 'delivered', 'delivered_at' => self::T1]],
            'recipient needs attention' => ['recipient', ['delivery_status' => 'failed_attention']],
            'recipient with uncertain outcome' => ['recipient', ['delivery_status' => 'unknown']],
            'recipient plus address' => ['recipient', ['email_snapshot' => 'finance+visa@sub.example.test']],
            'recipient longest address' => ['recipient', ['email_snapshot' => str_repeat('a', 64).'@'.str_repeat('b', 184).'.test']],
            'attachment snapshot' => ['attachment', []],
            'attachment unicode name with inner space' => ['attachment', ['filename_snapshot' => 'جواز سفر.pdf', 'sha256_snapshot' => hash('sha256', 'file')]],
        ];
    }

    #[DataProvider('validRows')]
    public function test_valid_rows_are_stored_exactly(string $kind, array $overrides): void
    {
        $row = $this->row($kind, $overrides);
        $id = $this->database->table(self::TABLES[$kind])->insertGetId($row);
        $stored = (array) $this->database->table(self::TABLES[$kind])->where('id', $id)->first();
        foreach ($row as $column => $value) {
            $this->assertSame($value, is_int($value) ? (int) $stored[$column] : $stored[$column], $column);
        }
    }

    public static function invalidRows(): array
    {
        $idle = ['next_attempt_at' => null];
        $superseded = ['status' => 'superseded_by_correction', 'superseded_by_id' => '@notification'] + $idle;

        return [
            'notification unknown event type' => ['notification', ['event_type' => 'approval'], 4025],
            'notification event type is case sensitive' => ['notification', ['event_type' => 'Approved_change'], 4025],
            'notification padded event type' => ['notification', ['event_type' => 'void '], 4025],
            'notification empty event key' => ['notification', ['event_key' => ''], 4025],
            'notification event key with space' => ['notification', ['event_key' => 'fin test'], 4025],
            'notification event key leading space' => ['notification', ['event_key' => ' fin-test-2'], 4025],
            'notification event key trailing space' => ['notification', ['event_key' => 'fin-test-2 '], 4025],
            'notification event key trailing newline' => ['notification', ['event_key' => "fin-test-2\n"], 4025],
            'notification event key tab' => ['notification', ['event_key' => "fin\ttest"], 4025],
            'notification payload array' => ['notification', ['payload_snapshot' => '["public_id"]'], 4025],
            'notification payload empty object' => ['notification', ['payload_snapshot' => '{}'], 4025],
            'notification payload scalar' => ['notification', ['payload_snapshot' => '"VIS-940001"'], 4025],
            'notification payload invalid json' => ['notification', ['payload_snapshot' => '{"public_id":'], 4025],
            'notification unknown status' => ['notification', ['status' => 'sent'], 4025],
            'notification status is case sensitive' => ['notification', ['status' => 'Queued'], 4025],
            'notification padded status' => ['notification', ['status' => 'queued '], 4025],
            'notification delivered without time' => ['notification', ['status' => 'delivered'] + $idle, 4025],
            'notification queued with delivery time' => ['notification', ['delivered_at' => self::T1], 4025],
            'notification partial with delivery time' => ['notification', ['status' => 'partial', 'delivered_at' => self::T1], 4025],
            'notification unknown forced delivered time' => ['notification', ['status' => 'unknown', 'delivered_at' => self::T1] + $idle, 4025],
            'notification failed with delivery time' => ['notification', ['status' => 'failed_attention', 'delivered_at' => self::T1] + $idle, 4025],
            'notification superseded without successor' => ['notification', ['status' => 'superseded_by_correction'] + $idle, 4025],
            'notification successor without superseded status' => ['notification', ['superseded_by_id' => '@notification'], 4025],
            'notification retry without schedule' => ['notification', ['status' => 'retry_wait'] + $idle, 4025],
            'notification delivered still scheduled' => ['notification', ['status' => 'delivered', 'delivered_at' => self::T1], 4025],
            'notification superseded still scheduled' => ['notification', ['next_attempt_at' => self::T1] + $superseded, 4025],
            'notification scheduled before creation' => ['notification', ['next_attempt_at' => '2026-10-22 07:59:59.999999'], 4025],
            'notification delivered before creation' => ['notification', ['status' => 'delivered', 'delivered_at' => '2026-10-22 07:59:59.999999'] + $idle, 4025],
            'notification previous equals successor' => ['notification', ['previous_notification_id' => '@notification'] + $superseded, 4025],
            'notification duplicate event key' => ['notification', ['event_key' => 'fin-test-1'], 1062],
            'notification duplicate business version event' => ['notification', ['record_version' => 1, 'event_type' => 'request'], 1062],
            'notification version of other request' => ['notification', ['visa_request_id' => '@other_request'], 1452],
            'notification missing version' => ['notification', ['record_version' => 3], 1452],
            'notification version zero' => ['notification', ['record_version' => 0], 1452],
            'notification missing request' => ['notification', ['visa_request_id' => '#visa_requests'], 1452],
            'notification missing department' => ['notification', ['department_id' => '#departments'], 1452],
            'notification missing creator' => ['notification', ['creator_user_id' => '#users'], 1452],
            'notification missing previous' => ['notification', ['previous_notification_id' => '#finance_notifications'], 1452],
            'notification previous of other request' => ['notification', ['previous_notification_id' => '@other_notification'], 1452],
            'notification successor of other request' => ['notification', ['superseded_by_id' => '@other_notification'] + $superseded, 1452],
            'notification negative version' => ['notification', ['record_version' => -1], 1264],
            'notification impossible date' => ['notification', ['created_at' => '2026-02-30 08:00:00'], 1292],
            'notification overlong event key' => ['notification', ['event_key' => str_repeat('k', 192)], 1406],
            'notification null event key' => ['notification', ['event_key' => null], 1048],
            'notification null payload' => ['notification', ['payload_snapshot' => null], 1048],
            'notification null status' => ['notification', ['status' => null], 1048],
            'notification null creation time' => ['notification', ['created_at' => null], 1048],

            'recipient uppercase address' => ['recipient', ['email_snapshot' => 'Finance@example.test'], 4025],
            'recipient address with space' => ['recipient', ['email_snapshot' => 'fin ance@example.test'], 4025],
            'recipient header injection' => ['recipient', ['email_snapshot' => "finance@example.test\nbcc"], 4025],
            'recipient trailing newline' => ['recipient', ['email_snapshot' => "finance@example.test\n"], 4025],
            'recipient leading carriage return' => ['recipient', ['email_snapshot' => "\rfinance@example.test"], 4025],
            'recipient padded address' => ['recipient', ['email_snapshot' => 'finance@example.test '], 4025],
            'recipient without at sign' => ['recipient', ['email_snapshot' => 'finance.example.test'], 4025],
            'recipient two at signs' => ['recipient', ['email_snapshot' => 'a@b@c'], 4025],
            'recipient empty address' => ['recipient', ['email_snapshot' => ''], 4025],
            'recipient aggregate partial state' => ['recipient', ['delivery_status' => 'partial'], 4025],
            'recipient aggregate superseded state' => ['recipient', ['delivery_status' => 'superseded_by_correction'], 4025],
            'recipient status is case sensitive' => ['recipient', ['delivery_status' => 'Delivered', 'delivered_at' => self::T1], 4025],
            'recipient padded status' => ['recipient', ['delivery_status' => 'queued '], 4025],
            'recipient delivered without time' => ['recipient', ['delivery_status' => 'delivered'], 4025],
            'recipient queued with delivery time' => ['recipient', ['delivered_at' => self::T1], 4025],
            'recipient uncertain with delivery time' => ['recipient', ['delivery_status' => 'unknown', 'delivered_at' => self::T1], 4025],
            'recipient failed with delivery time' => ['recipient', ['delivery_status' => 'failed_attention', 'delivered_at' => self::T1], 4025],
            'recipient missing notification' => ['recipient', ['finance_notification_id' => '#finance_notifications'], 1452],
            'recipient overlong address' => ['recipient', ['email_snapshot' => str_repeat('a', 64).'@'.str_repeat('b', 185).'.test'], 1406],
            'recipient null address' => ['recipient', ['email_snapshot' => null], 1048],

            'attachment empty filename' => ['attachment', ['filename_snapshot' => ''], 4025],
            'attachment blank filename' => ['attachment', ['filename_snapshot' => '   '], 4025],
            'attachment leading space filename' => ['attachment', ['filename_snapshot' => ' passport.pdf'], 4025],
            'attachment trailing space filename' => ['attachment', ['filename_snapshot' => 'passport.pdf '], 4025],
            'attachment newline filename' => ['attachment', ['filename_snapshot' => "pass\nport.pdf"], 4025],
            'attachment tab filename' => ['attachment', ['filename_snapshot' => "pass\tport.pdf"], 4025],
            'attachment trailing carriage return filename' => ['attachment', ['filename_snapshot' => "passport.pdf\r"], 4025],
            'attachment uppercase hash' => ['attachment', ['sha256_snapshot' => str_repeat('B', 64)], 4025],
            'attachment short hash' => ['attachment', ['sha256_snapshot' => str_repeat('b', 63)], 4025],
            'attachment non-hex hash' => ['attachment', ['sha256_snapshot' => str_repeat('g', 64)], 4025],
            'attachment padded hash' => ['attachment', ['sha256_snapshot' => ' '.str_repeat('b', 63)], 4025],
            'attachment duplicate pair' => ['attachment', [], 1062],
            'attachment missing notification' => ['attachment', ['finance_notification_id' => '#finance_notifications'], 1452],
            'attachment missing file' => ['attachment', ['visa_attachment_id' => '#visa_attachments'], 1452],
            'attachment overlong hash' => ['attachment', ['sha256_snapshot' => str_repeat('b', 65)], 1406],
            'attachment null filename' => ['attachment', ['filename_snapshot' => null], 1048],
            'attachment null hash' => ['attachment', ['sha256_snapshot' => null], 1048],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_invalid_rows_are_rejected_with_exact_error(string $kind, array $overrides, int $code): void
    {
        if ($code === 1062 && $kind === 'attachment') {
            $this->insertId('attachment');
        }
        $table = self::TABLES[$kind];
        $before = $this->database->table($table)->count();
        $this->assertRejected(fn () => $this->database->table($table)->insert($this->row($kind, $overrides)), $code);
        $this->assertSame($before, $this->database->table($table)->count());
    }

    public function test_partial_notification_keeps_each_unique_recipient_outcome(): void
    {
        $this->database->table('finance_notifications')->where('id', $this->ids['notification'])->update(['status' => 'partial', 'next_attempt_at' => self::T1]);
        $this->insertId('recipient', ['delivery_status' => 'delivered', 'delivered_at' => self::T0]);
        $this->insertId('recipient', ['email_snapshot' => 'audit@example.test', 'delivery_status' => 'retry_wait']);
        $this->insertId('recipient', ['email_snapshot' => 'archive@example.test', 'delivery_status' => 'unknown']);
        $this->assertRejected(fn () => $this->insertId('recipient', ['delivery_status' => 'failed_attention']), 1062);
        // The same address is an independent snapshot on another notification.
        $this->insertId('recipient', ['finance_notification_id' => '@other_notification']);

        $this->assertSame([
            ['archive@example.test', 'unknown', null], ['audit@example.test', 'retry_wait', null], ['finance@example.test', 'delivered', self::T0],
        ], $this->database->table('finance_recipients')->where('finance_notification_id', $this->ids['notification'])->orderBy('email_snapshot')->get()
            ->map(fn ($recipient) => [$recipient->email_snapshot, $recipient->delivery_status, $recipient->delivered_at])->all());
        // A recipient can only reach delivered together with its own delivery time.
        $this->assertRejected(fn () => $this->database->table('finance_recipients')->where('email_snapshot', 'audit@example.test')->update(['delivery_status' => 'delivered']), 4025);
    }

    public function test_correction_chain_stays_within_one_request(): void
    {
        $notifications = fn () => $this->database->table('finance_notifications');
        $old = $this->ids['notification'];
        $correction = $this->insertId('notification', ['event_type' => 'administrative_correction', 'previous_notification_id' => '@notification']);
        $this->assertSame(1, $notifications()->where('id', $old)->update(['status' => 'superseded_by_correction', 'next_attempt_at' => null, 'superseded_by_id' => $correction]));

        $this->assertRejected(fn () => $notifications()->where('id', $old)->update(['superseded_by_id' => $this->ids['other_notification']]), 1452);
        $this->assertRejected(fn () => $notifications()->where('id', $correction)->update(['previous_notification_id' => $this->ids['other_notification']]), 1452);
        // Self-links/cycles are producer invariants: MariaDB cannot CHECK this table's AUTO_INCREMENT id.
        $this->assertRejected(fn () => $notifications()->where('id', $old)->delete(), 1451);
        $this->assertRejected(fn () => $notifications()->where('id', $correction)->delete(), 1451);

        $this->assertSame(
            [[$old, 'superseded_by_correction', null, $correction], [$correction, 'queued', $old, null]],
            $notifications()->whereIn('id', [$old, $correction])->orderBy('id')->get()->map(fn ($notification) => [
                (int) $notification->id, $notification->status,
                $notification->previous_notification_id === null ? null : (int) $notification->previous_notification_id,
                $notification->superseded_by_id === null ? null : (int) $notification->superseded_by_id,
            ])->all(),
        );
    }

    public function test_snapshot_parents_are_restricted(): void
    {
        // creator_user_id is a snapshot reference only; head is otherwise unreferenced so the restriction is this table's.
        $notification = $this->insertId('notification', ['creator_user_id' => '@head']);
        $this->insertId('recipient', ['finance_notification_id' => $notification]);
        $this->insertId('attachment', ['finance_notification_id' => $notification]);

        $this->assertRejected(fn () => $this->database->table('users')->where('id', $this->ids['head'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('visa_attachments')->where('id', $this->ids['attachment'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('visa_attachments')->where('id', $this->ids['attachment'])->update(['id' => $this->ids['attachment'] + 1000]), 1451);
        $this->assertRejected(fn () => $this->database->table('visa_request_versions')->where(['visa_request_id' => $this->ids['request'], 'version_number' => 2])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('visa_requests')->where('id', $this->ids['request'])->delete(), 1451);
        $this->assertRejected(fn () => $this->database->table('finance_notifications')->where('id', $notification)->delete(), 1451);

        $this->assertSame(1, $this->database->table('finance_notification_attachments')->where('finance_notification_id', $notification)->delete());
        $this->assertRejected(fn () => $this->database->table('finance_notifications')->where('id', $notification)->delete(), 1451);
        $this->assertSame(1, $this->database->table('finance_recipients')->where('finance_notification_id', $notification)->delete());
        $this->assertSame(1, $this->database->table('finance_notifications')->where('id', $notification)->delete());
    }

    public function test_plain_keys_do_not_prove_file_ownership_readiness_or_creator_match(): void
    {
        // Documented limit: the producing transaction must refuse these; the schema alone accepts them.
        $this->insertId('attachment', ['visa_attachment_id' => '@other_attachment']);
        $this->insertId('notification', ['creator_user_id' => '@head']);
        $this->assertSame('pending_scan', $this->database->table('visa_attachments')->where('id', $this->ids['other_attachment'])->value('scan_status'));
        $this->assertSame(1, $this->database->table('finance_notification_attachments')->where('visa_attachment_id', $this->ids['other_attachment'])->count());
    }

    public function test_populated_reverse_migrations_refuse_and_keep_rows(): void
    {
        $this->insertId('recipient');
        $this->insertId('attachment');
        $migrations = [
            '2026_10_22_000038_create_finance_notification_attachments_table.php' => ['finance_notification_attachments', 'Refusing rollback of populated finance notification attachments.'],
            '2026_10_22_000037_create_finance_recipients_table.php' => ['finance_recipients', 'Refusing rollback of populated finance recipients.'],
            '2026_10_22_000036_create_finance_notifications_table.php' => ['finance_notifications', 'Refusing rollback of populated finance notifications.'],
        ];
        foreach ($migrations as $file => [$table, $message]) {
            $count = $this->database->table($table)->count();
            $this->assertGreaterThan(0, $count, $table);
            $migration = require database_path("migrations/$file");
            try {
                $migration->down();
                $this->fail("Populated $table rollback must be refused.");
            } catch (RuntimeException $error) {
                $this->assertSame($message, $error->getMessage());
            }
            $this->assertSame($count, $this->database->table($table)->count(), $table);
        }
        $this->assertSame(1, $this->database->transactionLevel());
    }

    /** 000053: two disposable air tickets of the fixture department, each with one pending file. */
    private function ticketFixtures(): void
    {
        $times = ['created_at' => self::CREATED, 'updated_at' => self::CREATED];
        $supplier = $this->database->table('reservation_suppliers')->insertGetId(['name_ar' => 'مورد', 'name_en' => null, 'normalized_name' => 'مورد-fnotify', 'status' => 'active'] + $times);
        foreach (['ticket' => 'TKT-FN-1', 'other_ticket' => 'TKT-FN-2'] as $fixture => $publicId) {
            $this->ids[$fixture] = $this->database->table('air_tickets')->insertGetId([
                'public_id' => $publicId, 'creator_user_id' => $this->ids['user'], 'department_id' => $this->ids['department'], 'operation_type' => 'issued',
                'payment_status' => 'cash_payment', 'cash_location' => 'erbil', 'customer_type' => 'cash_customer', 'agent_rep_name' => null, 'customer_name' => 'عميل',
                'passenger_name' => 'مسافر', 'supplier_id' => $supplier, 'supplier_name_snapshot' => 'مورد', 'pnr' => 'AB12', 'flight_at_utc' => self::T1,
                'currency' => 'USD', 'adult_count' => 1, 'child_count' => 0, 'infant_count' => 0, 'fare_mode' => 'total_only', 'total_sale_amount' => '1.000',
                'total_cost_amount' => '0.000', 'refund_to_customer' => '0.000', 'refund_from_supplier' => '0.000', 'notes' => null, 'version' => 1,
            ] + $times);
            $this->ids[$fixture.'_file'] = $this->database->table('reservation_attachments')->insertGetId([
                'air_ticket_id' => $this->ids[$fixture], 'storage_key' => hash('sha256', "fnotify-$fixture"), 'original_name' => 'ticket.pdf', 'safe_name' => 'ticket.pdf',
                'mime_type' => 'application/pdf', 'size_bytes' => 1, 'sha256' => str_repeat('c', 64), 'scan_status' => 'pending_scan',
                'uploaded_by_user_id' => $this->ids['user'], 'created_at' => self::CREATED,
            ]);
        }
    }

    public function test_air_ticket_references_are_typed_exclusive_restrictive_and_stay_inside_one_ticket(): void
    {
        $this->ticketFixtures();
        $ticket = ['visa_request_id' => null, 'air_ticket_id' => '@ticket', 'record_version' => 1, 'event_type' => 'request', 'next_attempt_at' => null];
        // A waiting ticket notice: queued with no due time, as the producer stores it while files are pending.
        $this->ids['ticket_notification'] = $this->insertId('notification', $ticket + ['event_key' => 'fin-ticket-1']);
        $this->insertId('attachment', ['finance_notification_id' => '@ticket_notification', 'visa_attachment_id' => null, 'reservation_attachment_id' => '@ticket_file', 'sha256_snapshot' => str_repeat('c', 64)]);
        $this->ids['other_ticket_notification'] = $this->insertId('notification', array_replace($ticket, ['air_ticket_id' => '@other_ticket', 'event_key' => 'fin-ticket-2']));
        // Same ticket, later version: the previous link is accepted only inside the same ticket.
        $this->insertId('notification', array_replace($ticket, ['record_version' => 2, 'event_type' => 'approved_change', 'event_key' => 'fin-ticket-3', 'previous_notification_id' => '@ticket_notification']));

        $notifications = $this->database->table('finance_notifications');
        $attachments = $this->database->table('finance_notification_attachments');
        foreach ([
            'both owners' => [fn () => $notifications->insert($this->row('notification', ['air_ticket_id' => '@ticket', 'event_key' => 'fin-bad-1'])), 4025],
            'no owner' => [fn () => $notifications->insert($this->row('notification', ['visa_request_id' => null, 'event_key' => 'fin-bad-2'])), 4025],
            'missing ticket' => [fn () => $notifications->insert($this->row('notification', array_replace($ticket, ['air_ticket_id' => '#air_tickets', 'event_key' => 'fin-bad-3']))), 1452],
            'duplicate ticket event' => [fn () => $notifications->insert($this->row('notification', $ticket + ['event_key' => 'fin-bad-4'])), 1062],
            'cross-ticket previous' => [fn () => $notifications->insert($this->row('notification', array_replace($ticket, ['air_ticket_id' => '@other_ticket', 'record_version' => 2, 'event_type' => 'approved_change', 'event_key' => 'fin-bad-5', 'previous_notification_id' => '@ticket_notification']))), 1452],
            'visa previous on ticket' => [fn () => $notifications->insert($this->row('notification', array_replace($ticket, ['record_version' => 3, 'event_type' => 'approved_change', 'event_key' => 'fin-bad-6', 'previous_notification_id' => '@notification']))), 1452],
            'first ticket version linked' => [fn () => $notifications->insert($this->row('notification', array_replace($ticket, ['air_ticket_id' => '@other_ticket', 'event_type' => 'void', 'event_key' => 'fin-bad-7', 'previous_notification_id' => '@other_ticket_notification']))), 4025],
            'preparation marker on visa' => [fn () => (clone $notifications)->where('id', $this->ids['notification'])->update(['preparation_checked_at' => self::T1]), 4025],
            'preparation before creation' => [fn () => (clone $notifications)->where('id', $this->ids['ticket_notification'])->update(['preparation_checked_at' => self::CREATED]), 4025],
            'both attachment owners' => [fn () => $attachments->insert($this->row('attachment', ['finance_notification_id' => '@other_notification', 'reservation_attachment_id' => '@ticket_file'])), 4025],
            'no attachment owner' => [fn () => $attachments->insert($this->row('attachment', ['finance_notification_id' => '@other_notification', 'visa_attachment_id' => null])), 4025],
            'missing reservation file' => [fn () => $attachments->insert($this->row('attachment', ['finance_notification_id' => '@other_ticket_notification', 'visa_attachment_id' => null, 'reservation_attachment_id' => '#reservation_attachments'])), 1452],
            'duplicate reservation file' => [fn () => $attachments->insert($this->row('attachment', ['finance_notification_id' => '@ticket_notification', 'visa_attachment_id' => null, 'reservation_attachment_id' => '@ticket_file'])), 1062],
            'referenced ticket delete' => [fn () => $this->database->table('air_tickets')->where('id', $this->ids['ticket'])->delete(), 1451],
            'referenced file delete' => [fn () => $this->database->table('reservation_attachments')->where('id', $this->ids['ticket_file'])->delete(), 1451],
        ] as $case => [$operation, $code]) {
            $this->database->statement('SAVEPOINT ticket_case');
            try {
                $this->assertRejected($operation, $code);
            } finally {
                $this->database->statement('ROLLBACK TO SAVEPOINT ticket_case');
            }
        }
        $this->assertSame(1, $notifications->newQuery()->from('finance_notifications')->where('id', $this->ids['ticket_notification'])->whereNull('next_attempt_at')->where('status', 'queued')->count());
        $this->assertSame(1, $this->database->table('finance_notifications')->where('id', $this->ids['ticket_notification'])->update(['preparation_checked_at' => self::T1]));
    }

    public function test_populated_air_ticket_finance_rows_refuse_rollback_of_000053(): void
    {
        $this->ticketFixtures();
        $this->insertId('notification', ['visa_request_id' => null, 'air_ticket_id' => '@ticket', 'record_version' => 1, 'event_type' => 'request', 'event_key' => 'fin-ticket-down', 'next_attempt_at' => null]);
        config()->set('database.default', 'mariadb');
        try {
            (require database_path('migrations/2026_10_26_000053_add_air_ticket_finance_references.php'))->down();
            $this->fail('000053 must refuse rollback while air ticket finance rows exist.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated air ticket finance notifications.', $error->getMessage());
        }
        $this->assertTrue($this->database->getSchemaBuilder()->hasColumn('finance_notifications', 'air_ticket_id'));
    }
}
