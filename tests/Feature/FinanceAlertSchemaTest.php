<?php

namespace Tests\Feature;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Storage foundation for shared internal finance-failure alerts; recipient selection, authorization and resolution proof belong to the future alert service (D-185, D-187, D-188, D-189). */
class FinanceAlertSchemaTest extends TestCase
{
    private ConnectionInterface $database;

    private const CREATED = '2026-10-23 07:00:00.000000';

    private const T0 = '2026-10-23 08:00:00.000000';

    private const T1 = '2026-10-23 08:02:00.000000';

    private const T2 = '2026-10-23 08:12:00.000000';

    private const EVENTS = 'notification_events';

    private const INBOX = 'user_notifications';

    /** @var array<string, int> */
    private array $ids = [];

    private string $eventKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('CRM_MARIADB_TEST') !== '1') {
            $this->markTestSkipped('Finance alert schema requires isolated MariaDB CI.');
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
        $this->createFixtures('FALERT', 950043);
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
        $roleId = $this->database->table('roles')->where('key', 'employee')->value('id');
        if ($roleId === null) {
            $roleId = $this->ids['created_role'] = $this->database->table('roles')->insertGetId(['key' => 'employee', 'name_ar' => 'موظف', 'name_en' => 'Employee', 'is_system' => 1] + $times);
        }
        foreach (['department' => $code, 'other_department' => "{$code}X"] as $fixture => $departmentCode) {
            $this->ids[$fixture] = $this->database->table('departments')->insertGetId([
                'code' => $departmentCode, 'name_ar' => 'قسم اختبار', 'name_en' => 'Finance alert department', 'status' => 'active', 'display_order' => 1,
            ] + $times);
        }
        foreach (['user' => "CR-{$code}1", 'head' => "CR-{$code}2", 'reader' => "CR-{$code}3"] as $fixture => $accountCode) {
            $this->ids[$fixture] = $this->database->table('users')->insertGetId([
                'account_code' => $accountCode, 'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'must_change_password' => 0,
                'current_department_id' => $this->ids['department'], 'current_role_id' => $roleId, 'status' => 'active',
            ] + $times);
        }
        $this->ids['country'] = $this->database->table('visa_countries')->insertGetId(['name_ar' => "دولة $code", 'name_en' => null, 'normalized_name' => "دولة $code", 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['type'] = $this->database->table('visa_types')->insertGetId(['country_id' => $this->ids['country'], 'name_ar' => 'نوع', 'name_en' => null, 'normalized_name' => 'نوع', 'status' => 'active', 'display_order' => 1] + $times);
        $this->ids['request'] = $this->database->table('visa_requests')->insertGetId([
            'public_id' => 'VIS-'.$publicNumber, 'creator_user_id' => $this->ids['user'], 'department_id' => $this->ids['department'], 'request_mode' => 'visa',
            'country_id' => $this->ids['country'], 'visa_type_id' => $this->ids['type'], 'country_name_ar_snapshot' => 'دولة', 'visa_type_name_ar_snapshot' => 'نوع',
            'requires_transport_route_snapshot' => 0, 'payment_status' => 'cash_customer', 'cash_location' => null, 'customer_type' => 'regular_customer', 'customer_name' => 'عميل',
            'submission_date' => '2026-10-23', 'status' => 'submitted', 'preparation_status' => 'preparing', 'currency_code' => 'USD',
            'sale_amount' => '1.000', 'cost_amount' => '0.000', 'initial_notes' => 'ملاحظة', 'current_version' => 1,
        ] + $times);
        $this->database->table('visa_request_versions')->insert([
            'visa_request_id' => $this->ids['request'], 'version_number' => 1, 'approved_snapshot' => '{"request_mode":"visa"}',
            'traveler_passports_snapshot' => '["N1234567"]', 'attachment_ids_snapshot' => '[]', 'source_kind' => 'create', 'source_id' => null,
            'approved_by_user_id' => $this->ids['user'], 'approved_at' => self::CREATED, 'locked_at' => null,
        ]);
        foreach (['notification' => 'request', 'other_notification' => 'administrative_correction'] as $fixture => $eventType) {
            $this->ids[$fixture] = $this->database->table('finance_notifications')->insertGetId([
                'visa_request_id' => $this->ids['request'], 'record_version' => 1, 'department_id' => $this->ids['department'], 'creator_user_id' => $this->ids['user'],
                'event_type' => $eventType, 'event_key' => "fin-alert-$code-$eventType", 'payload_snapshot' => '{"public_id":"VIS-'.$publicNumber.'"}', 'status' => 'failed_attention',
                'created_at' => self::CREATED, 'next_attempt_at' => null, 'delivered_at' => null, 'previous_notification_id' => null, 'superseded_by_id' => null,
            ]);
        }
        foreach (['recipient' => 'finance@example.test', 'other_recipient' => 'audit@example.test'] as $fixture => $email) {
            $this->ids[$fixture] = $this->database->table('finance_recipients')->insertGetId([
                'finance_notification_id' => $this->ids['notification'], 'email_snapshot' => $email, 'delivery_status' => 'queued', 'delivered_at' => null,
            ]);
        }
        $this->ids['failed'] = $this->database->table('finance_delivery_attempts')->insertGetId([
            'finance_recipient_id' => $this->ids['recipient'], 'attempt_number' => 1, 'trigger_kind' => 'manual', 'actor_user_id' => $this->ids['head'],
            'scheduled_at' => self::T0, 'started_at' => self::T0, 'finished_at' => self::T1, 'result' => 'failed', 'safe_error_code' => 'smtp_rejected',
        ]);
        $this->ids['delivered'] = $this->database->table('finance_delivery_attempts')->insertGetId([
            'finance_recipient_id' => $this->ids['recipient'], 'attempt_number' => 2, 'trigger_kind' => 'automatic', 'actor_user_id' => null,
            'scheduled_at' => self::T1, 'started_at' => self::T1, 'finished_at' => self::T2, 'result' => 'delivered', 'safe_error_code' => null,
        ]);
        // An open event of the other notification, deliberately in another department, that inbox rows reference by default.
        $this->eventKey = "visa.finance_delivery_failed.$code";
        $this->ids['event'] = $this->database->table(self::EVENTS)->insertGetId($this->event([
            'event_key' => "{$this->eventKey}.other", 'department_id' => '@other_department', 'finance_notification_id' => '@other_notification',
        ]));
    }

    private function deleteCommittedFixtures(): void
    {
        $only = fn (string ...$keys) => array_values(array_filter(array_map(fn ($key) => $this->ids[$key] ?? null, $keys)));
        $events = $this->database->table(self::EVENTS)->whereIn('finance_notification_id', $only('notification', 'other_notification'))->pluck('id')->all();
        $this->database->table(self::INBOX)->whereIn('notification_event_id', $events)->delete();
        $this->database->table(self::EVENTS)->whereIn('id', $events)->delete();
        $this->database->table('finance_delivery_attempts')->whereIn('finance_recipient_id', $only('recipient', 'other_recipient'))->delete();
        $this->database->table('finance_recipients')->whereIn('id', $only('recipient', 'other_recipient'))->delete();
        $this->database->table('finance_notifications')->whereIn('id', $only('notification', 'other_notification'))->delete();
        $this->database->table('visa_request_versions')->whereIn('visa_request_id', $only('request'))->delete();
        $this->database->table('visa_requests')->whereIn('id', $only('request'))->delete();
        $this->database->table('visa_types')->whereIn('id', $only('type'))->delete();
        $this->database->table('visa_countries')->whereIn('id', $only('country'))->delete();
        $this->database->table('users')->whereIn('id', $only('user', 'head', 'reader'))->delete();
        $this->database->table('departments')->whereIn('id', $only('department', 'other_department'))->delete();
        $this->database->table('roles')->whereIn('id', $only('created_role'))->delete();
    }

    /** Defaults to the open visa finance-failure event of the fixture notification. */
    private function event(array $overrides = []): array
    {
        return $this->resolve(array_replace([
            'event_key' => $this->eventKey, 'kind' => 'finance_delivery_failed', 'source_module' => 'visa', 'department_id' => '@department',
            'finance_notification_id' => '@notification', 'state' => 'open', 'occurred_at' => self::T0, 'resolved_at' => null, 'resolved_by_attempt_id' => null,
        ], $overrides));
    }

    /** Defaults to the unread critical inbox row of the reader for the fixture event. */
    private function inbox(array $overrides = []): array
    {
        return $this->resolve(array_replace([
            'notification_event_id' => '@event', 'recipient_user_id' => '@reader', 'title_key' => 'finance.delivery_failed',
            'safe_summary' => 'تعذر إرسال إشعار المالية للطلب VIS-950043', 'target_path' => '/visa/requests/VIS-950043/finance',
            'priority' => 'critical', 'read_at' => null, 'created_at' => self::T1,
        ], $overrides));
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

    private function assertStoredExactly(string $table, array $row): void
    {
        $stored = (array) $this->database->table($table)->where('id', $this->database->table($table)->insertGetId($row))->first();
        foreach ($row as $column => $value) {
            $this->assertSame($value, is_int($value) ? (int) $stored[$column] : $stored[$column], $column);
        }
    }

    public function test_storage_contract_matches_both_tables(): void
    {
        $id = ['bigint(20) unsigned', 'NO', null];
        $ascii = fn (int $length) => ["varchar($length)", 'NO', 'ascii_bin'];
        $expected = [
            self::EVENTS => [
                'id' => $id, 'event_key' => $ascii(191), 'kind' => $ascii(40), 'source_module' => $ascii(40), 'department_id' => $id,
                'finance_notification_id' => ['bigint(20) unsigned', 'YES', null], 'ground_trip_reminder_id' => ['bigint(20) unsigned', 'YES', null], 'state' => $ascii(16), 'occurred_at' => ['datetime(6)', 'NO', null],
                'resolved_at' => ['datetime(6)', 'YES', null], 'resolved_by_attempt_id' => ['bigint(20) unsigned', 'YES', null],
            ],
            self::INBOX => [
                'id' => $id, 'notification_event_id' => $id, 'recipient_user_id' => $id, 'title_key' => $ascii(100),
                'safe_summary' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci'], 'target_path' => $ascii(255), 'priority' => $ascii(16),
                'read_at' => ['datetime(6)', 'YES', null], 'acknowledged_at' => ['datetime(6)', 'YES', null], 'created_at' => ['datetime(6)', 'NO', null],
            ],
        ];
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'calendar_event_revision_id')) {
            $expected[self::EVENTS]['department_id'] = ['bigint(20) unsigned', 'YES', null];
            $expected[self::EVENTS]['calendar_event_revision_id'] = ['bigint(20) unsigned', 'YES', null];
        }
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'attendance_user_id')) {
            foreach (['attendance_user_id', 'attendance_adjustment_id', 'attendance_event_id'] as $column) {
                $expected[self::EVENTS][$column] = ['bigint(20) unsigned', 'YES', null];
            }
            $expected[self::EVENTS]['attendance_event_type'] = ['varchar(16)', 'YES', 'ascii_bin'];
            $expected[self::EVENTS]['attendance_event_source'] = ['varchar(16)', 'YES', 'ascii_bin'];
        }
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'attendance_missing_checkin_id')) {
            $expected[self::EVENTS]['attendance_missing_checkin_id'] = ['bigint(20) unsigned', 'YES', null];
        }
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'attendance_export_request_id')) {
            $expected[self::EVENTS]['attendance_export_request_id'] = ['bigint(20) unsigned', 'YES', null];
        }
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'announcement_id')) {
            $expected[self::EVENTS]['announcement_id'] = ['bigint(20) unsigned', 'YES', null];
        }
        if ($this->database->getSchemaBuilder()->hasTable('argo_reports')) {
            $expected[self::EVENTS]['argo_report_id'] = ['bigint(20) unsigned', 'YES', null];
        }
        foreach ($expected as $table => $columns) {
            $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION]);
            $actual = [];
            foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]) as $column) {
                $actual[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $column->COLLATION_NAME];
                // Every value is written explicitly by the future alert service; nothing may silently default or be generated.
                $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL', $column->COLUMN_NAME);
                $this->assertSame($column->COLUMN_NAME === 'id' ? 'auto_increment' : '', $column->EXTRA, $column->COLUMN_NAME);
            }
            ksort($actual);
            ksort($columns);
            $this->assertSame($columns, $actual, $table);
        }
    }

    public function test_indexes_foreign_keys_and_named_checks_match_contract(): void
    {
        $restrict = fn (string $name, string $column, string $parent) => [$name, $column, $parent, 'id', 'RESTRICT', 'RESTRICT'];
        $expected = [
            self::EVENTS => [
                [
                    'PRIMARY:0' => ['id'],
                    'notification_events_department_index:1' => ['department_id'],
                    'notification_events_event_key_unique:0' => ['event_key'],
                    'notification_events_finance_notification_unique:0' => ['finance_notification_id'],
                    'notification_events_ground_trip_reminder_unique:0' => ['ground_trip_reminder_id'],
                    'notification_events_resolved_by_attempt_unique:0' => ['resolved_by_attempt_id'],
                    'notification_events_state_department_index:1' => ['state', 'department_id', 'occurred_at', 'id'],
                ],
                [
                    $restrict('notification_events_department_foreign', 'department_id', 'departments'),
                    $restrict('notification_events_finance_notification_foreign', 'finance_notification_id', 'finance_notifications'),
                    $restrict('notification_events_ground_trip_reminder_foreign', 'ground_trip_reminder_id', 'ground_trip_reminders'),
                    $restrict('notification_events_resolved_by_attempt_foreign', 'resolved_by_attempt_id', 'finance_delivery_attempts'),
                ],
                ['chk_notification_events_event_key', 'chk_notification_events_finance_reference', 'chk_notification_events_kind_source', 'chk_notification_events_reminder_reference', 'chk_notification_events_reminder_state', 'chk_notification_events_resolution_attempt', 'chk_notification_events_state'],
            ],
            // Both inbox foreign keys are backed by the explicit keys, so InnoDB generates no extra index.
            self::INBOX => [
                [
                    'PRIMARY:0' => ['id'],
                    'user_notifications_event_recipient_unique:0' => ['notification_event_id', 'recipient_user_id'],
                    'user_notifications_recipient_follow_index:1' => ['recipient_user_id', 'acknowledged_at', 'created_at', 'id'],
                    'user_notifications_recipient_read_index:1' => ['recipient_user_id', 'read_at', 'created_at', 'id'],
                ],
                [
                    $restrict('user_notifications_event_foreign', 'notification_event_id', 'notification_events'),
                    $restrict('user_notifications_recipient_foreign', 'recipient_user_id', 'users'),
                ],
                ['chk_user_notifications_acknowledged_time', 'chk_user_notifications_priority', 'chk_user_notifications_read_time', 'chk_user_notifications_safe_summary', 'chk_user_notifications_target_path', 'chk_user_notifications_title_key'],
            ],
        ];
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'calendar_event_revision_id')) {
            $expected[self::EVENTS][0]['notification_events_calendar_revision_kind_unique:0'] = ['calendar_event_revision_id', 'kind'];
            ksort($expected[self::EVENTS][0], SORT_STRING);
            array_unshift($expected[self::EVENTS][1], $restrict('notification_events_calendar_revision_foreign', 'calendar_event_revision_id', 'calendar_event_revisions'));
            array_push($expected[self::EVENTS][2], 'chk_notification_events_calendar_reference', 'chk_notification_events_calendar_state', 'chk_notification_events_department');
            sort($expected[self::EVENTS][2], SORT_STRING);
        }
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'attendance_user_id')) {
            $expected[self::EVENTS][0] += [
                'notification_events_attendance_adjustment_index:1' => ['attendance_adjustment_id', 'attendance_user_id', 'department_id'],
                'notification_events_attendance_adjustment_unique:0' => ['attendance_adjustment_id'],
                'notification_events_attendance_event_index:1' => ['attendance_event_id', 'attendance_user_id', 'department_id', 'attendance_event_type', 'attendance_event_source'],
                'notification_events_attendance_event_unique:0' => ['attendance_event_id'],
            ];
            ksort($expected[self::EVENTS][0], SORT_STRING);
            array_unshift($expected[self::EVENTS][1],
                ['notification_events_attendance_adjustment_foreign', 'attendance_adjustment_id,attendance_user_id,department_id', 'attendance_adjustments', 'id,user_id,department_id', 'RESTRICT', 'RESTRICT'],
                ['notification_events_attendance_event_foreign', 'attendance_event_id,attendance_user_id,department_id,attendance_event_type,attendance_event_source', 'attendance_events',
                    'id,user_id,department_id,event_type,source', 'RESTRICT', 'RESTRICT']);
            array_push($expected[self::EVENTS][2], 'chk_notification_events_attendance_reference', 'chk_notification_events_attendance_state');
            sort($expected[self::EVENTS][2], SORT_STRING);
        }
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'attendance_missing_checkin_id')) {
            $expected[self::EVENTS][0] += [
                'notification_events_missing_checkin_index:1' => ['attendance_missing_checkin_id', 'attendance_user_id', 'department_id'],
                'notification_events_missing_checkin_unique:0' => ['attendance_missing_checkin_id'],
            ];
            ksort($expected[self::EVENTS][0], SORT_STRING);
            $expected[self::EVENTS][1][] = ['notification_events_missing_checkin_foreign', 'attendance_missing_checkin_id,attendance_user_id,department_id',
                'attendance_missing_checkin_alerts', 'id,user_id,department_id', 'RESTRICT', 'RESTRICT'];
            usort($expected[self::EVENTS][1], fn (array $left, array $right): int => strcmp($left[0], $right[0]));
            $expected[self::EVENTS][2][] = 'chk_notification_events_missing_checkin';
            sort($expected[self::EVENTS][2], SORT_STRING);
        }
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'attendance_export_request_id')) {
            $expected[self::EVENTS][0] += [
                'notification_events_export_index:1' => ['attendance_export_request_id', 'department_id'],
                'notification_events_export_kind_unique:0' => ['attendance_export_request_id', 'kind'],
            ];
            ksort($expected[self::EVENTS][0], SORT_STRING);
            $expected[self::EVENTS][1][] = ['notification_events_export_request_foreign', 'attendance_export_request_id,department_id',
                'attendance_export_requests', 'id,requester_department_id', 'RESTRICT', 'RESTRICT'];
            usort($expected[self::EVENTS][1], fn (array $left, array $right): int => strcmp($left[0], $right[0]));
            $expected[self::EVENTS][2][] = 'chk_notification_events_export_reference';
            sort($expected[self::EVENTS][2], SORT_STRING);
        }
        if ($this->database->getSchemaBuilder()->hasColumn(self::EVENTS, 'announcement_id')) {
            // The unique key leads with announcement_id, so it also backs the foreign key; InnoDB adds no other index.
            $expected[self::EVENTS][0]['notification_events_announcement_kind_unique:0'] = ['announcement_id', 'kind'];
            ksort($expected[self::EVENTS][0], SORT_STRING);
            $expected[self::EVENTS][1][] = $restrict('notification_events_announcement_foreign', 'announcement_id', 'announcements');
            usort($expected[self::EVENTS][1], fn (array $left, array $right): int => strcmp($left[0], $right[0]));
            $expected[self::EVENTS][2][] = 'chk_notification_events_announcement_reference';
            sort($expected[self::EVENTS][2], SORT_STRING);
        }
        if ($this->database->getSchemaBuilder()->hasTable('argo_reports')) {
            $expected[self::EVENTS][0]['notification_events_argo_report_index:1'] = ['argo_report_id'];
            ksort($expected[self::EVENTS][0], SORT_STRING);
            $expected[self::EVENTS][1][] = $restrict('notification_events_argo_report_foreign', 'argo_report_id', 'argo_reports');
            usort($expected[self::EVENTS][1], fn (array $left, array $right): int => strcmp($left[0], $right[0]));
            $expected[self::EVENTS][2][] = 'chk_notification_events_argo_report_reference';
            sort($expected[self::EVENTS][2], SORT_STRING);
        }
        foreach ($expected as $table => [$expectedIndexes, $expectedReferences, $expectedChecks]) {
            $indexes = [];
            foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX", [$table]) as $index) {
                $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
            }
            ksort($indexes, SORT_STRING);
            $this->assertSame($expectedIndexes, $indexes, $table);

            $references = $this->database->select("SELECT k.CONSTRAINT_NAME, GROUP_CONCAT(k.COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS columns, k.REFERENCED_TABLE_NAME, GROUP_CONCAT(k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION) AS referenced, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL GROUP BY k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE, r.UPDATE_RULE ORDER BY BINARY k.CONSTRAINT_NAME", [$table]);
            $this->assertSame($expectedReferences, array_map(fn ($reference) => array_values((array) $reference), $references), $table);

            $checks = $this->database->select("SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY CONSTRAINT_NAME", [$table]);
            $this->assertSame($expectedChecks, array_map(fn ($check) => $check->CONSTRAINT_NAME, $checks), $table);
        }
    }

    public static function validEvents(): array
    {
        return [
            'open failure keeps microseconds' => [['occurred_at' => '2026-10-23 08:00:00.123456']],
            // 000053: an air ticket notice's failure comes from reservations; the alert service binds the source to the notification owner.
            'reservations source' => [['source_module' => 'reservations']],
            'resolved in the occurrence microsecond' => [['state' => 'resolved', 'resolved_at' => self::T0, 'resolved_by_attempt_id' => '@delivered']],
            'resolved later with punctuated key' => [['event_key' => 'visa.finance_delivery_failed:VIS-950043/request#1', 'state' => 'resolved', 'resolved_at' => self::T2, 'resolved_by_attempt_id' => '@delivered']],
        ];
    }

    #[DataProvider('validEvents')]
    public function test_valid_events_are_stored_exactly(array $overrides): void
    {
        $this->assertStoredExactly(self::EVENTS, $this->event($overrides));
    }

    public static function invalidEvents(): array
    {
        $resolved = ['state' => 'resolved', 'resolved_at' => self::T2, 'resolved_by_attempt_id' => '@delivered'];

        return [
            'blank key' => [['event_key' => ' '], 4025],
            'overlong key' => [['event_key' => str_repeat('k', 192)], 1406],
            'unsupported kind' => [['kind' => 'reservation_failed'], 4025],
            'unsupported source' => [['source_module' => 'transport'], 4025],
            // 000053 adds only the exact reservations source; no case-folded or other module is accepted.
            'case-folded reservations source' => [['source_module' => 'Reservations'], 4025],
            'finance failure without its notification' => [['finance_notification_id' => null], 4025],
            'open with resolution time' => [['resolved_at' => self::T2], 4025],
            'open with resolution attempt' => [['resolved_by_attempt_id' => '@delivered'], 4025],
            'unknown state' => [['state' => 'closed'], 4025],
            'resolved without time' => [['resolved_at' => null] + $resolved, 4025],
            'resolved finance failure without attempt' => [['resolved_by_attempt_id' => null] + $resolved, 4025],
            'resolved before occurrence' => [['resolved_at' => '2026-10-23 07:59:59.999999'] + $resolved, 4025],
            'missing department' => [['department_id' => '#departments'], 1452],
            'null occurrence' => [['occurred_at' => null], 1048],
        ];
    }

    #[DataProvider('invalidEvents')]
    public function test_invalid_events_are_rejected_with_exact_error(array $overrides, int $code): void
    {
        $before = $this->database->table(self::EVENTS)->count();
        $this->assertRejected(fn () => $this->database->table(self::EVENTS)->insert($this->event($overrides)), $code);
        $this->assertSame($before, $this->database->table(self::EVENTS)->count());
    }

    public static function validInboxRows(): array
    {
        return [
            'unread critical alert' => [[]],
            'read in the creation microsecond' => [['read_at' => self::T1]],
            'normal priority with query path' => [['priority' => 'normal', 'target_path' => '/finance/deliveries?request=VIS-950043&page=2', 'read_at' => self::T2]],
        ];
    }

    #[DataProvider('validInboxRows')]
    public function test_valid_inbox_rows_are_stored_exactly(array $overrides): void
    {
        $this->assertStoredExactly(self::INBOX, $this->inbox($overrides));
    }

    public static function invalidInboxRows(): array
    {
        return [
            'blank title key' => [['title_key' => ' '], 4025],
            'free text title' => [['title_key' => 'Finance Failed'], 4025],
            'title with final newline' => [['title_key' => "finance.delivery_failed\n"], 4025],
            'blank summary' => [['safe_summary' => '   '], 4025],
            'multi-line summary' => [['safe_summary' => "سطر\nسطر"], 4025],
            'overlong summary' => [['safe_summary' => str_repeat('ب', 256)], 1406],
            'absolute url target' => [['target_path' => 'https://evil.test/visa'], 4025],
            'protocol-relative target' => [['target_path' => '//evil.test/visa'], 4025],
            'backslash host target' => [['target_path' => '/\\evil.test/visa'], 4025],
            'relative target' => [['target_path' => 'visa/requests/1'], 4025],
            'target with final newline' => [['target_path' => "/visa/requests/1\n"], 4025],
            'unknown priority' => [['priority' => 'urgent'], 4025],
            'read before creation' => [['read_at' => '2026-10-23 08:01:59.999999'], 4025],
            'missing recipient' => [['recipient_user_id' => '#users'], 1452],
        ];
    }

    #[DataProvider('invalidInboxRows')]
    public function test_invalid_inbox_rows_are_rejected_with_exact_error(array $overrides, int $code): void
    {
        $before = $this->database->table(self::INBOX)->count();
        $this->assertRejected(fn () => $this->database->table(self::INBOX)->insert($this->inbox($overrides)), $code);
        $this->assertSame($before, $this->database->table(self::INBOX)->count());
    }

    private function resolveFixtureEvent(int $attempt, string $at = self::T2): int
    {
        return $this->database->table(self::EVENTS)->where('id', $this->ids['event'])->update(['state' => 'resolved', 'resolved_at' => $at, 'resolved_by_attempt_id' => $attempt]);
    }

    public function test_event_key_finance_notification_and_resolution_attempt_each_identify_one_event(): void
    {
        $events = fn () => $this->database->table(self::EVENTS);
        $this->assertRejected(fn () => $events()->insert($this->event(['event_key' => "{$this->eventKey}.other"])), 1062);
        $event = $events()->insertGetId($this->event());
        $this->assertRejected(fn () => $events()->insert($this->event(['event_key' => "{$this->eventKey}.again"])), 1062);

        // An attempt resolves at most one event, and a resolved event cannot reopen while it keeps its resolution.
        $this->assertSame(1, $this->resolveFixtureEvent($this->ids['delivered']));
        $this->assertRejected(fn () => $events()->where('id', $event)->update(['state' => 'resolved', 'resolved_at' => self::T2, 'resolved_by_attempt_id' => $this->ids['delivered']]), 1062);
        $this->assertRejected(fn () => $events()->where('id', $this->ids['event'])->update(['state' => 'open']), 4025);
        $this->assertSame(['resolved', 'open'], $events()->whereIn('id', [$this->ids['event'], $event])->orderBy('id')->pluck('state')->all());
    }

    public function test_one_inbox_row_per_event_and_recipient_with_reads_independent_of_resolution(): void
    {
        $inbox = fn () => $this->database->table(self::INBOX);
        $reader = $inbox()->insertGetId($this->inbox());
        $this->assertRejected(fn () => $inbox()->insert($this->inbox(['created_at' => self::T2])), 1062);
        $head = $inbox()->insertGetId($this->inbox(['recipient_user_id' => '@head']));
        $creator = $inbox()->insertGetId($this->inbox(['recipient_user_id' => '@user']));
        $reads = fn () => $inbox()->whereIn('id', [$reader, $head, $creator])->orderBy('id')->pluck('read_at')->all();

        // One recipient reading leaves the shared event open and every other row unread.
        $this->assertSame(1, $inbox()->where('id', $head)->update(['read_at' => self::T2]));
        $this->assertSame('open', $this->database->table(self::EVENTS)->where('id', $this->ids['event'])->value('state'));
        $this->assertSame([null, self::T2, null], $reads());

        // Resolution keeps every recipient row and its own read state; an unread row can still be read afterwards.
        $this->assertSame(1, $this->resolveFixtureEvent($this->ids['delivered']));
        $this->assertSame([null, self::T2, null], $reads());
        $this->assertSame(1, $inbox()->where('id', $creator)->update(['read_at' => self::T2]));
        $this->assertSame([null, self::T2, self::T2], $reads());
    }

    public function test_every_parent_reference_is_restricted(): void
    {
        $this->database->table(self::INBOX)->insert($this->inbox());
        $this->assertSame(1, $this->resolveFixtureEvent($this->ids['delivered']));
        // Each parent below is referenced only by the alert rows of this test.
        foreach ([
            [self::EVENTS, 'event'], ['users', 'reader'], ['departments', 'other_department'],
            ['finance_notifications', 'other_notification'], ['finance_delivery_attempts', 'delivered'],
        ] as [$table, $fixture]) {
            $this->assertRejected(fn () => $this->database->table($table)->where('id', $this->ids[$fixture])->delete(), 1451);
            $this->assertRejected(fn () => $this->database->table($table)->where('id', $this->ids[$fixture])->update(['id' => $this->ids[$fixture] + 1000]), 1451);
        }
        $this->assertSame(1, $this->database->table(self::INBOX)->where('notification_event_id', $this->ids['event'])->count());
    }

    public function test_schema_does_not_prove_recipients_department_or_resolution(): void
    {
        // Documented limit: the future alert service must refuse every state below; the schema alone accepts them. The fixture
        // event names a department other than its notification's, and the reader is neither a department head nor the creator.
        $this->database->table(self::INBOX)->insert($this->inbox());
        // Resolved by a failed attempt of another notification's recipient, then rewritten, while the other recipient is still queued.
        $this->assertSame(1, $this->resolveFixtureEvent($this->ids['failed']));
        $this->assertSame(1, $this->resolveFixtureEvent($this->ids['delivered'], self::T1));

        $event = $this->database->table(self::EVENTS)->where('id', $this->ids['event'])->first();
        $this->assertSame(['resolved', self::T1, $this->ids['delivered'], $this->ids['other_department']], [$event->state, $event->resolved_at, (int) $event->resolved_by_attempt_id, (int) $event->department_id]);
        $this->assertSame('queued', $this->database->table('finance_recipients')->where('id', $this->ids['other_recipient'])->value('delivery_status'));
    }

    public static function populatedMigrations(): array
    {
        return [
            'events' => ['2026_10_23_000042_create_notification_events_table.php', self::EVENTS, 'id', 'Refusing rollback of populated notification events.'],
            'inbox' => ['2026_10_23_000043_create_user_notifications_table.php', self::INBOX, 'notification_event_id', 'Refusing rollback of populated user notifications.'],
        ];
    }

    #[DataProvider('populatedMigrations')]
    public function test_populated_reverse_migration_refuses_and_keeps_rows(string $file, string $table, string $eventColumn, string $message): void
    {
        $this->database->table(self::INBOX)->insert($this->inbox());
        $migration = require database_path("migrations/$file");
        try {
            $migration->down();
            $this->fail("Populated $table rollback must be refused.");
        } catch (RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
        }
        $this->assertSame(1, $this->database->table($table)->where($eventColumn, $this->ids['event'])->count());
        $this->assertSame(1, $this->database->transactionLevel());
    }

    public function test_uncommitted_event_and_inbox_identities_block_peers_until_commit_then_duplicate(): void
    {
        // A peer session cannot see transactional fixtures, so this scenario commits its own uniquely coded rows and removes them by id.
        $this->database->rollBack();
        $this->ids = [];
        config()->set('database.connections.mariadb_peer', config('database.connections.mariadb'));
        $peer = DB::connection('mariadb_peer');
        try {
            $this->createFixtures('FALERTLOCK', 950044);
            $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');

            $this->database->beginTransaction();
            $this->database->table(self::EVENTS)->insert($this->event());
            $peer->beginTransaction();
            $this->assertRejected(fn () => $peer->table(self::EVENTS)->insert($this->event()), 1205);
            $peer->rollBack();
            $this->database->commit();
            $this->assertRejected(fn () => $peer->table(self::EVENTS)->insert($this->event(['event_key' => "{$this->eventKey}.peer"])), 1062);

            $this->database->beginTransaction();
            $this->database->table(self::INBOX)->insert($this->inbox());
            $peer->beginTransaction();
            $this->assertRejected(fn () => $peer->table(self::INBOX)->insert($this->inbox(['created_at' => self::T2])), 1205);
            // Another recipient of the same event is independent.
            $this->assertTrue($peer->table(self::INBOX)->insert($this->inbox(['recipient_user_id' => '@head'])));
            $peer->rollBack();
            $this->database->commit();
            $this->assertRejected(fn () => $peer->table(self::INBOX)->insert($this->inbox(['created_at' => self::T2])), 1062);

            $this->assertSame(2, $this->database->table(self::EVENTS)->whereIn('finance_notification_id', [$this->ids['notification'], $this->ids['other_notification']])->count());
            $this->assertSame([$this->ids['reader']], $this->database->table(self::INBOX)->where('notification_event_id', $this->ids['event'])->pluck('recipient_user_id')->map(fn ($id) => (int) $id)->all());
        } finally {
            if ($peer->transactionLevel() > 0) {
                $peer->rollBack();
            }
            DB::purge('mariadb_peer');
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->deleteCommittedFixtures();
        }
        $this->assertSame(0, $this->database->table(self::EVENTS)->whereIn('finance_notification_id', [$this->ids['notification'], $this->ids['other_notification']])->count());
        $this->assertSame(0, $this->database->table(self::INBOX)->where('notification_event_id', $this->ids['event'])->count());
        $this->assertSame(0, $this->database->table('departments')->whereIn('id', [$this->ids['department'], $this->ids['other_department']])->count());
    }
}
