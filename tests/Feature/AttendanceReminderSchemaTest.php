<?php

namespace Tests\Feature;

use App\Attendance\AttendanceReminders;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\AttendanceTestCase;
use Tests\Support\RestoresArgoReports;

/** Migration 69 only: real reminders are mutated directly to prove the invariants below the service. */
class AttendanceReminderSchemaTest extends AttendanceTestCase
{
    use RestoresArgoReports;

    private const HISTORY = 'Refusing rollback of attendance reminders with reminder history.';

    private bool $restoreExports = false;

    private bool $restoreAnnouncements = false;

    protected function setUp(): void
    {
        parent::setUp();
        // 81 widens 71's kind/source and department checks; roll it back before 71, restore it after.
        if (Schema::connection('mariadb')->hasTable('announcements')) {
            $this->rollBackArgoReports();
            (require database_path('migrations/2026_11_26_000081_create_announcements_tables.php'))->down();
            $this->restoreAnnouncements = true;
        }
        // 71 widens 69's kind/source check and references command attempts; roll it back first, restore it last.
        if (Schema::connection('mariadb')->hasTable('attendance_export_requests')) {
            (require database_path('migrations/2026_11_04_000071_create_attendance_export_requests.php'))->down();
            $this->restoreExports = true;
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database) && ! Schema::connection('mariadb')->hasTable('attendance_missing_checkin_alerts')) {
            $this->migration()->up();
        }
        if (isset($this->database) && $this->restoreExports) {
            (require database_path('migrations/2026_11_04_000071_create_attendance_export_requests.php'))->up();
        }
        if (isset($this->database) && $this->restoreAnnouncements) {
            (require database_path('migrations/2026_11_26_000081_create_announcements_tables.php'))->up();
            $this->restoreArgoReports();
        }
        parent::tearDown();
    }

    public function test_one_reminder_per_day_with_a_reference_fixed_to_its_person_and_department(): void
    {
        $alert = $this->reminder();
        $row = (array) $this->database->table('attendance_missing_checkin_alerts')->where('id', $alert)->sole();
        unset($row['id']);
        $this->rejected(1062, fn () => $this->database->table('attendance_missing_checkin_alerts')->insert($row));
        $this->rejected(4025, fn () => $this->database->table('attendance_missing_checkin_alerts')->where('id', $alert)->update(['created_at' => '2000-01-01 00:00:00']));
        $this->rejected(1451, fn () => $this->database->table('attendance_missing_checkin_alerts')->where('id', $alert)->delete());

        $event = (array) $this->database->table('notification_events')->where('attendance_missing_checkin_id', $alert)->sole();
        $id = $event['id'];
        unset($event['id']);
        $copy = fn (array $changes): callable => fn () => $this->database->table('notification_events')->insert(['event_key' => 'schema:copy'] + $changes + $event);
        $this->rejected(1062, $copy([]));
        $this->rejected(4025, $copy(['attendance_missing_checkin_id' => null]));
        $this->rejected(4025, $copy(['kind' => 'attendance_adjusted']));
        $this->rejected(4025, $copy(['source_module' => 'calendar']));
        $this->rejected(4025, $copy(['attendance_user_id' => null]));
        $this->rejected(4025, fn () => $this->database->table('notification_events')->where('id', $id)->update(['state' => 'resolved', 'resolved_at' => $event['occurred_at']]));
        $this->rejected(1452, fn () => $this->database->table('notification_events')->where('id', $id)->update(['attendance_user_id' => $this->actors['hr']['id']]));
    }

    public function test_settings_require_a_time_exactly_when_enabled_and_a_reason(): void
    {
        $this->reminder();
        $setting = (array) $this->database->table('attendance_reminder_settings')->sole();
        foreach ([['enabled' => 1, 'local_reminder_time' => null], ['enabled' => 0, 'local_reminder_time' => '12:00:00'], ['enabled' => 2],
            ['local_reminder_time' => '12:00:30'], ['reason' => '  ']] as $changes) {
            $this->rejected(4025, fn () => $this->database->table('attendance_reminder_settings')->where('id', $setting['id'])->update($changes));
        }
        $this->rejected(1451, fn () => $this->database->table('attendance_reminder_settings')->where('id', $setting['id'])->delete());
    }

    public function test_history_refuses_rollback_and_an_empty_schema_round_trips_exactly(): void
    {
        $empty = $this->schema();
        $this->migration()->down();
        $this->assertFalse(Schema::connection('mariadb')->hasColumn('notification_events', 'attendance_missing_checkin_id'));
        $this->assertFalse(Schema::connection('mariadb')->hasTable('attendance_reminder_settings'));
        $kindSource = $this->database->selectOne("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'notification_events' AND CONSTRAINT_NAME = 'chk_notification_events_kind_source'")->CHECK_CLAUSE;
        $this->assertStringContainsString("'attendance_auto_closed'", $kindSource);
        $this->assertStringNotContainsString('missing_checkin', $kindSource);
        $this->migration()->up();
        $this->assertSame($empty, $this->schema());

        $this->reminder();
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve reminder history.');
        } catch (RuntimeException $error) {
            $this->assertSame(self::HISTORY, $error->getMessage());
        }
        $this->assertSame($empty, $this->schema());
    }

    /** One real HR version and one real reminder sent by the worker; returns the alert ID. */
    private function reminder(): int
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-03 08:00:00');
        app(AttendanceReminders::class)->set($this->actors['hr']['session'], $this->key(), ['user_id' => $this->staff['id'], 'effective_from' => '2026-11-03',
            'enabled' => true, 'time' => '09:00', 'reason' => 'موعد تذكير موثق']);
        $this->moveTo('2026-11-03 09:30:00');
        $this->assertSame(1, app(AttendanceReminders::class)->deliverDue(25)['sent']);

        return (int) $this->database->table('attendance_missing_checkin_alerts')->where('user_id', $this->staff['id'])->value('id');
    }

    private function rejected(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The reminder invariant must also hold below the service.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }

    /** Columns, indexes, keys and checks of every table 69 creates or touches. */
    private function schema(): array
    {
        $tables = "TABLE_NAME IN ('notification_events', 'attendance_reminder_settings', 'attendance_missing_checkin_alerts')";
        $rows = fn (string $sql): array => array_map(fn (object $row): array => (array) $row, $this->database->select($sql));

        return [
            $rows("SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, ORDINAL_POSITION"),
            $rows("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX"),
            $rows("SELECT TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION"),
            $rows("SELECT TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, CONSTRAINT_NAME"),
        ];
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_02_000069_add_attendance_reminders.php');
    }
}
