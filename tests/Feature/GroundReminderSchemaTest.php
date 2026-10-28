<?php

namespace Tests\Feature;

use App\Reservations\GroundCreation;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\GroundTestCase;

/**
 * Real MariaDB shape of migrations 000059/000060: frozen ground trip reminders, their typed shared event and the per-recipient
 * follow mark. Two real orders are committed through GroundCreation (each with its planned version-1 reminder); every raw case
 * then runs inside one transaction that tearDown rolls back.
 */
class GroundReminderSchemaTest extends GroundTestCase
{
    private const CREATED = '2026-10-28 08:00:00.000000';

    /** @var array<string, int> */
    private array $ids = [];

    private function fixtures(): void
    {
        $this->creator('department_head');
        foreach (['a' => '1', 'b' => '2'] as $name => $key) {
            $publicId = app(GroundCreation::class)->create($this->staffSession, $this->key($key), $this->input())['public_id'];
            $this->ids[$name] = (int) $this->order($publicId)->id;
            $this->ids[$name.'_reminder'] = (int) $this->database->table('ground_trip_reminders')->where('ground_transport_order_id', $this->ids[$name])->value('id');
            $this->ids[$name.'_notice'] = (int) $this->database->table('finance_notifications')->where('ground_transport_order_id', $this->ids[$name])->value('id');
        }
        $this->database->beginTransaction();
    }

    /** Version 2 of order A by default: 2026-11-01 14:30 Damascus is 11:30 UTC, due 24 hours earlier. */
    private function reminder(array $overrides = []): array
    {
        $order = $overrides['ground_transport_order_id'] ?? $this->ids['a'];
        $version = $overrides['order_version'] ?? 2;

        return array_replace([
            'ground_transport_order_id' => $order, 'order_version' => $version, 'trip_at_utc' => '2026-11-01 11:30:00.000000', 'offset_hours' => 24,
            'due_at_utc' => '2026-10-31 11:30:00.000000', 'event_key' => 'ground_trip_reminder:'.$order.':v'.$version, 'status' => 'pending',
            'cancel_reason' => null, 'created_at' => self::CREATED, 'notified_at' => null, 'cancelled_at' => null,
        ], $overrides);
    }

    private function event(array $overrides = []): array
    {
        return array_replace([
            'event_key' => 'ground_trip_reminder:'.$this->ids['a'].':v1', 'kind' => 'ground_trip_reminder', 'source_module' => 'reservations',
            'department_id' => $this->staff['department'], 'finance_notification_id' => null, 'ground_trip_reminder_id' => $this->ids['a_reminder'],
            'state' => 'open', 'occurred_at' => self::CREATED, 'resolved_at' => null, 'resolved_by_attempt_id' => null,
        ], $overrides);
    }

    private function inbox(int $event, array $overrides = []): array
    {
        return array_replace([
            'notification_event_id' => $event, 'recipient_user_id' => $this->staff['id'], 'title_key' => 'notifications.ground_trip.title',
            'safe_summary' => 'GRD trip', 'target_path' => '/staff/reservations/ground/GRD-1', 'priority' => 'normal', 'read_at' => null,
            'acknowledged_at' => null, 'created_at' => self::CREATED,
        ], $overrides);
    }

    private function rejected(callable $operation, int $code, string $case): void
    {
        try {
            $operation();
            $this->fail("$case must be refused.");
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1], $case.': '.$error->getMessage());
        }
    }

    public function test_reminder_table_contract_matches_columns_keys_and_checks(): void
    {
        $this->fixtures();
        $meta = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'ground_trip_reminders'");
        $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$meta->ENGINE, $meta->TABLE_COLLATION]);
        $columns = [];
        foreach ($this->database->select("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'ground_trip_reminders'") as $column) {
            $columns[$column->COLUMN_NAME] = [$column->COLUMN_TYPE, $column->IS_NULLABLE, $column->COLLATION_NAME];
            $this->assertTrue($column->COLUMN_DEFAULT === null || $column->COLUMN_DEFAULT === 'NULL', $column->COLUMN_NAME);
            $this->assertSame($column->COLUMN_NAME === 'id' ? 'auto_increment' : '', $column->EXTRA, $column->COLUMN_NAME);
        }
        ksort($columns);
        $id = ['bigint(20) unsigned', 'NO', null];
        $time = ['datetime(6)', 'NO', null];
        $this->assertSame([
            'cancel_reason' => ['varchar(20)', 'YES', 'ascii_bin'], 'cancelled_at' => ['datetime(6)', 'YES', null], 'created_at' => $time, 'due_at_utc' => ['datetime(6)', 'YES', null],
            'event_key' => ['varchar(191)', 'NO', 'ascii_bin'], 'ground_transport_order_id' => $id, 'id' => $id, 'last_checked_at' => ['datetime(6)', 'YES', null], 'notified_at' => ['datetime(6)', 'YES', null],
            'offset_hours' => ['tinyint(3) unsigned', 'NO', null], 'order_version' => $id, 'status' => ['varchar(16)', 'NO', 'ascii_bin'], 'trip_at_utc' => $time,
        ], $columns);
        $indexes = [];
        foreach ($this->database->select("SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'ground_trip_reminders' ORDER BY INDEX_NAME, SEQ_IN_INDEX") as $index) {
            $indexes[$index->INDEX_NAME.':'.$index->NON_UNIQUE][] = $index->COLUMN_NAME;
        }
        ksort($indexes, SORT_STRING);
        $this->assertSame([
            'PRIMARY:0' => ['id'], 'ground_trip_reminders_due_index:1' => ['status', 'due_at_utc', 'id'],
            'ground_trip_reminders_event_key_unique:0' => ['event_key'], 'ground_trip_reminders_order_version_unique:0' => ['ground_transport_order_id', 'order_version'],
        ], $indexes);
        $references = $this->database->select("SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = 'crm_ci_test' AND k.TABLE_NAME = 'ground_trip_reminders' AND k.REFERENCED_TABLE_NAME IS NOT NULL");
        $this->assertSame([['ground_trip_reminders_order_foreign', 'ground_transport_order_id', 'ground_transport_orders', 'RESTRICT', 'RESTRICT']], array_map(fn ($row) => array_values((array) $row), $references));
        $checks = $this->database->select("SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'ground_trip_reminders' AND CONSTRAINT_NAME LIKE 'chk\\_%' ORDER BY BINARY CONSTRAINT_NAME");
        $this->assertSame(['chk_ground_trip_reminders_checked_time', 'chk_ground_trip_reminders_due', 'chk_ground_trip_reminders_event_key', 'chk_ground_trip_reminders_offset', 'chk_ground_trip_reminders_status', 'chk_ground_trip_reminders_version'],
            array_map(fn ($check) => $check->CONSTRAINT_NAME, $checks));
    }

    public static function validReminders(): array
    {
        return [
            'pending 24 hours' => [[]],
            'pending 12 hours with microseconds' => [['offset_hours' => 12, 'trip_at_utc' => '2026-11-01 11:30:00.123456', 'due_at_utc' => '2026-10-31 23:30:00.123456']],
            'notified in the creation microsecond' => [['status' => 'notified', 'notified_at' => self::CREATED]],
            'cancelled when superseded' => [['status' => 'cancelled', 'cancel_reason' => 'superseded', 'cancelled_at' => '2026-10-29 08:00:00.000000']],
            'cancelled after the trip passed' => [['status' => 'cancelled', 'cancel_reason' => 'trip_passed', 'cancelled_at' => self::CREATED]],
            'historical deadline before supported storage range' => [['trip_at_utc' => '1000-01-01 01:00:00.000000', 'due_at_utc' => null, 'status' => 'cancelled', 'cancel_reason' => 'trip_passed', 'cancelled_at' => self::CREATED]],
        ];
    }

    #[DataProvider('validReminders')]
    public function test_valid_reminders_are_stored_exactly(array $overrides): void
    {
        $this->fixtures();
        $row = $this->reminder($overrides);
        $stored = (array) $this->database->table('ground_trip_reminders')->where('id', $this->database->table('ground_trip_reminders')->insertGetId($row))->first();
        foreach ($row as $column => $value) {
            $this->assertSame($value, is_int($value) ? (int) $stored[$column] : $stored[$column], $column);
        }
    }

    public static function invalidReminders(): array
    {
        $notified = ['status' => 'notified', 'notified_at' => self::CREATED];

        return [
            'offset 6' => [['offset_hours' => 6, 'due_at_utc' => '2026-11-01 05:30:00.000000'], 4025],
            'due not derived from the trip' => [['due_at_utc' => '2026-10-31 11:30:00.000001'], 4025],
            'pending without a deadline' => [['due_at_utc' => null], 4025],
            'representable cancelled deadline omitted' => [['due_at_utc' => null, 'status' => 'cancelled', 'cancel_reason' => 'trip_passed', 'cancelled_at' => self::CREATED], 4025],
            'inspection before creation' => [['last_checked_at' => '2000-01-01 00:00:00.000000'], 4025],
            'due of the other offset' => [['offset_hours' => 12], 4025],
            'event key of another version' => [['event_key' => 'ground_trip_reminder:0:v1'], 4025],
            'case-folded event key' => [['event_key' => 'GROUND_TRIP_REMINDER:1:v2'], 4025],
            'version 0' => [['order_version' => 0], 4025],
            'unknown status' => [['status' => 'sent'], 4025],
            'pending with notification time' => [['notified_at' => self::CREATED], 4025],
            'pending with reason' => [['cancel_reason' => 'superseded'], 4025],
            'notified without time' => [['notified_at' => null] + $notified, 4025],
            'notified before planning' => [['notified_at' => '2026-10-28 07:59:59.999999'] + $notified, 4025],
            'notified and cancelled' => [['cancelled_at' => self::CREATED] + $notified, 4025],
            'cancelled without reason' => [['status' => 'cancelled', 'cancelled_at' => self::CREATED], 4025],
            'cancelled for an unknown reason' => [['status' => 'cancelled', 'cancel_reason' => 'expired', 'cancelled_at' => self::CREATED], 4025],
            'cancelled without time' => [['status' => 'cancelled', 'cancel_reason' => 'superseded'], 4025],
            'missing order' => [['ground_transport_order_id' => 999999999, 'event_key' => 'ground_trip_reminder:999999999:v2'], 1452],
            'null trip' => [['trip_at_utc' => null], 1048],
        ];
    }

    #[DataProvider('invalidReminders')]
    public function test_invalid_reminders_are_rejected_with_exact_error(array $overrides, int $code): void
    {
        $this->fixtures();
        if (($overrides['event_key'] ?? null) === 'ground_trip_reminder:0:v1') {
            $overrides['event_key'] = 'ground_trip_reminder:'.$this->ids['b'].':v2';
        }
        $before = $this->database->table('ground_trip_reminders')->count();
        $this->rejected(fn () => $this->database->table('ground_trip_reminders')->insert($this->reminder($overrides)), $code, 'reminder');
        $this->assertSame($before, $this->database->table('ground_trip_reminders')->count());
    }

    public function test_one_reminder_per_order_version_and_its_order_cannot_be_removed(): void
    {
        $this->fixtures();
        $this->assertSame(['pending', 1], [$this->database->table('ground_trip_reminders')->where('id', $this->ids['a_reminder'])->value('status'),
            (int) $this->database->table('ground_trip_reminders')->where('id', $this->ids['a_reminder'])->value('order_version')]);
        $this->rejected(fn () => $this->database->table('ground_trip_reminders')->insert($this->reminder(['order_version' => 1])), 1062, 'same order version');
        $this->database->table('ground_trip_reminders')->insert($this->reminder());
        $this->rejected(fn () => $this->database->table('ground_transport_orders')->where('id', $this->ids['a'])->delete(), 1451, 'order with reminders');
        $this->rejected(fn () => $this->database->table('ground_trip_reminders')->where('id', $this->ids['b_reminder'])->update(['event_key' => 'ground_trip_reminder:'.$this->ids['a'].':v1']), 4025, 'event key of another order');
        $this->rejected(fn () => $this->database->table('ground_trip_reminders')->where('id', $this->ids['b_reminder'])->update(['order_version' => 3]), 4025, 'version moved without its key');
    }

    public static function invalidEvents(): array
    {
        return [
            'reminder without its reminder' => [['ground_trip_reminder_id' => null], 4025],
            'reminder also naming a finance notice' => [['finance_notification_id' => '@a_notice'], 4025],
            'reminder from the visa module' => [['source_module' => 'visa'], 4025],
            'reminder from an unknown module' => [['source_module' => 'transport'], 4025],
            'resolved reminder' => [['state' => 'resolved', 'resolved_at' => self::CREATED], 4025],
            'finance failure naming a reminder' => [['kind' => 'finance_delivery_failed', 'finance_notification_id' => '@a_notice'], 4025],
            'case-folded reminder kind' => [['kind' => 'Ground_trip_reminder'], 4025],
            'missing reminder' => [['ground_trip_reminder_id' => 999999999], 1452],
        ];
    }

    #[DataProvider('invalidEvents')]
    public function test_invalid_reminder_events_are_rejected_with_exact_error(array $overrides, int $code): void
    {
        $this->fixtures();
        $overrides = array_map(fn ($value) => is_string($value) && str_starts_with($value, '@') ? $this->ids[substr($value, 1)] : $value, $overrides);
        $this->rejected(fn () => $this->database->table('notification_events')->insert($this->event($overrides)), $code, 'event');
        $this->assertSame(0, $this->database->table('notification_events')->count());
    }

    public function test_one_event_per_reminder_with_personal_follow_marks_and_finance_events_unchanged(): void
    {
        $this->fixtures();
        $event = $this->database->table('notification_events')->insertGetId($this->event());
        $this->rejected(fn () => $this->database->table('notification_events')->insert($this->event(['event_key' => 'another-key'])), 1062, 'second event of one reminder');
        // The finance failure event keeps its exact prior contract alongside the reminder kind.
        $this->database->table('notification_events')->insert($this->event(['event_key' => 'finance_delivery_failed:'.$this->ids['b_notice'], 'kind' => 'finance_delivery_failed',
            'finance_notification_id' => $this->ids['b_notice'], 'ground_trip_reminder_id' => null]));
        $this->rejected(fn () => $this->database->table('ground_trip_reminders')->where('id', $this->ids['a_reminder'])->delete(), 1451, 'reminder with event');

        $row = $this->database->table('user_notifications')->insertGetId($this->inbox($event));
        $this->rejected(fn () => $this->database->table('user_notifications')->where('id', $row)->update(['acknowledged_at' => '2026-10-28 07:59:59.999999']), 4025, 'followed before creation');
        $this->assertSame(1, $this->database->table('user_notifications')->where('id', $row)->update(['acknowledged_at' => self::CREATED]));
        $stored = $this->database->table('user_notifications')->where('id', $row)->first();
        $this->assertSame([self::CREATED, null], [$stored->acknowledged_at, $stored->read_at], 'Following is not reading.');
        $this->assertSame('open', $this->database->table('notification_events')->where('id', $event)->value('state'), 'Following never resolves the shared event.');
    }

    public static function populatedMigrations(): array
    {
        return [
            'reminder notifications' => ['2026_10_28_000060_add_ground_trip_reminder_notifications.php', 'Refusing rollback of populated ground trip reminder notifications.', 'event'],
            'follow mark only' => ['2026_10_28_000060_add_ground_trip_reminder_notifications.php', 'Refusing rollback of populated ground trip reminder notifications.', 'follow'],
            'reminders' => ['2026_10_28_000059_create_ground_trip_reminders_table.php', 'Refusing rollback of populated ground trip reminders.', 'none'],
        ];
    }

    #[DataProvider('populatedMigrations')]
    public function test_populated_reverse_migration_refuses_before_any_change(string $file, string $message, string $populate): void
    {
        $this->fixtures();
        if ($populate !== 'none') {
            $finance = $this->database->table('notification_events')->insertGetId($this->event(['event_key' => 'finance_delivery_failed:'.$this->ids['b_notice'], 'kind' => 'finance_delivery_failed',
                'finance_notification_id' => $this->ids['b_notice'], 'ground_trip_reminder_id' => null]));
            $event = $populate === 'event' ? $this->database->table('notification_events')->insertGetId($this->event()) : $finance;
            $this->database->table('user_notifications')->insert($this->inbox($event, ['acknowledged_at' => $populate === 'follow' ? self::CREATED : null]));
        }
        $migration = require database_path("migrations/$file");
        try {
            $migration->down();
            $this->fail('A populated rollback must be refused.');
        } catch (RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
        }
        $this->assertSame(1, $this->database->transactionLevel(), 'Refused before any DDL could commit.');
        $this->assertSame(2, $this->database->table('ground_trip_reminders')->count());
        $this->assertSame(1, (int) $this->database->selectOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'user_notifications' AND COLUMN_NAME = 'acknowledged_at'")->n);
    }
}
