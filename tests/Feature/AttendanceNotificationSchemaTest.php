<?php

namespace Tests\Feature;

use App\Attendance\AttendanceCorrections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AttendanceTestCase;
use Tests\Support\RestoresArgoReports;

/** Migration 67 only: real notices are mutated directly to prove the invariants below the producer. */
class AttendanceNotificationSchemaTest extends AttendanceTestCase
{
    use RestoresArgoReports;

    private const HISTORY = 'Refusing rollback of attendance notifications with attendance history.';

    private bool $restoreReminders = false;

    private bool $restoreExports = false;

    private bool $restoreAnnouncements = false;

    /** Migration 67's exact contract is checked without 69's later reminder reference; 69 is restored after cleanup. */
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
        if (Schema::connection('mariadb')->hasTable('attendance_missing_checkin_alerts')) {
            (require database_path('migrations/2026_11_02_000069_add_attendance_reminders.php'))->down();
            $this->restoreReminders = true;
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $events = $this->database->table('notification_events')->where('source_module', 'attendance')->pluck('id');
            $this->database->table('user_notifications')->whereIn('notification_event_id', $events)->delete();
            $this->database->table('notification_events')->whereIn('id', $events)->delete();
            if (! Schema::connection('mariadb')->hasColumn('notification_events', 'attendance_user_id')) {
                $this->migration()->up();
            }
            if ($this->restoreReminders) {
                (require database_path('migrations/2026_11_02_000069_add_attendance_reminders.php'))->up();
            }
            if ($this->restoreExports) {
                (require database_path('migrations/2026_11_04_000071_create_attendance_export_requests.php'))->up();
            }
            if ($this->restoreAnnouncements) {
                (require database_path('migrations/2026_11_26_000081_create_announcements_tables.php'))->up();
                $this->restoreArgoReports();
            }
        }
        parent::tearDown();
    }

    public static function invalidAdjustedNotices(): array
    {
        return [
            'unknown kind' => [['kind' => 'attendance_other'], 4025],
            'other source' => [['source_module' => 'calendar'], 4025],
            'padded source' => [['source_module' => 'attendance '], 4025],
            'auto close kind' => [['kind' => 'attendance_auto_closed'], 4025],
            'missing adjustment' => [['attendance_adjustment_id' => null], 4025],
            'missing subject' => [['attendance_user_id' => null], 4025],
            'missing department' => [['department_id' => null], 4025],
            'also a movement' => [['attendance_event_id' => 'auto'], 4025],
            'half movement proof' => [['attendance_event_type' => 'clock_out'], 4025],
            'garbage movement proof' => [['attendance_event_type' => 'garbage', 'attendance_event_source' => 'garbage'], 4025],
            'exact movement proof without a movement' => [['attendance_event_type' => 'clock_out', 'attendance_event_source' => 'server_auto'], 4025],
            'resolved' => [['state' => 'resolved', 'resolved_at' => '2099-01-01 00:00:00'], 4025],
            'other subject' => [['attendance_user_id' => 'hr'], 1452],
            'other department' => [['department_id' => 'hr_department'], 1452],
        ];
    }

    #[DataProvider('invalidAdjustedNotices')]
    public function test_database_refuses_an_invalid_adjustment_notice(array $changes, int $code): void
    {
        $notices = $this->notices();
        $this->refusedChange($code, $notices['adjusted'], $this->resolve($changes, $notices));
    }

    public static function invalidAutoClosedNotices(): array
    {
        return [
            'employee movement type' => [['attendance_event_type' => 'clock_in'], 4025],
            'employee source' => [['attendance_event_source' => 'employee'], 4025],
            'half proof without type' => [['attendance_event_type' => null], 4025],
            'no proof' => [['attendance_event_type' => null, 'attendance_event_source' => null], 4025],
            'missing movement' => [['attendance_event_id' => null], 4025],
            'also an adjustment' => [['attendance_adjustment_id' => 'approval'], 4025],
            'adjusted kind' => [['kind' => 'attendance_adjusted'], 4025],
            'resolved' => [['state' => 'resolved', 'resolved_at' => '2099-01-01 00:00:00'], 4025],
            'employee clock in claimed as automatic' => [['attendance_event_id' => 'clock_in'], 1452],
            'other subject' => [['attendance_user_id' => 'hr'], 1452],
            'other department' => [['department_id' => 'hr_department'], 1452],
        ];
    }

    #[DataProvider('invalidAutoClosedNotices')]
    public function test_database_refuses_an_invalid_auto_close_notice(array $changes, int $code): void
    {
        $notices = $this->notices();
        $this->refusedChange($code, $notices['closed'], $this->resolve($changes, $notices));
    }

    public function test_one_event_per_source_one_row_per_recipient_and_restrict_references(): void
    {
        $notices = $this->notices();
        foreach (['adjusted', 'closed'] as $notice) {
            $event = (array) $this->database->table('notification_events')->where('id', $notices[$notice])->sole();
            unset($event['id']);
            $this->rejected(1062, fn () => $this->database->table('notification_events')->insert(['event_key' => 'attendance:copy:'.$notice] + $event));
            $row = (array) $this->database->table('user_notifications')->where('notification_event_id', $notices[$notice])->sole();
            unset($row['id']);
            $this->rejected(1062, fn () => $this->database->table('user_notifications')->insert($row));
        }
        $this->rejected(1451, fn () => $this->database->table('attendance_adjustments')->where('id', $notices['adjustment'])->delete());
        $this->rejected(1451, fn () => $this->database->table('attendance_events')->where('id', $notices['auto'])->delete());
        $references = $this->database->select("SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND CONSTRAINT_NAME LIKE 'notification_events_attendance_%' ORDER BY CONSTRAINT_NAME");
        $this->assertSame([['notification_events_attendance_adjustment_foreign', 'attendance_adjustments', 'RESTRICT', 'RESTRICT'], ['notification_events_attendance_event_foreign', 'attendance_events', 'RESTRICT', 'RESTRICT']],
            array_map(fn (object $reference): array => [$reference->CONSTRAINT_NAME, $reference->REFERENCED_TABLE_NAME, $reference->DELETE_RULE, $reference->UPDATE_RULE], $references));
    }

    public static function earlierKinds(): array
    {
        return [
            'finance failure' => [['kind' => 'finance_delivery_failed', 'source_module' => 'visa', 'finance_notification_id' => 999999001]],
            'ground reminder' => [['kind' => 'ground_trip_reminder', 'source_module' => 'reservations', 'ground_trip_reminder_id' => 999999003]],
            'calendar notice' => [['kind' => 'calendar_event', 'source_module' => 'calendar', 'calendar_event_revision_id' => 999999004, 'department_id' => null]],
        ];
    }

    /**
     * CHECK level only, with every foreign key enforced: MariaDB evaluates CHECKs before InnoDB's key lookup, so the plain row
     * reaching the missing-reference error (1452) shows the checks accept it, and each attendance variant failing 4025 shows the
     * checks refuse it. Nothing is stored; real valid earlier notices stay proven by their own module tests.
     */
    #[DataProvider('earlierKinds')]
    public function test_earlier_kinds_keep_their_checks_and_never_carry_attendance_references(array $row): void
    {
        $this->recorder();
        $row += ['event_key' => 'schema:'.$row['kind'], 'department_id' => $this->staff['department'], 'state' => 'open', 'occurred_at' => '2026-11-01 00:00:00'];
        $insert = fn (array $changes): callable => fn () => $this->database->table('notification_events')->insert($changes + $row);
        $this->rejected(1452, $insert([]));
        $this->rejected(4025, $insert(['source_module' => 'attendance']));
        $this->rejected(4025, $insert(['attendance_user_id' => $this->staff['id']]));
        $this->rejected(4025, $insert(['attendance_event_type' => 'garbage', 'attendance_event_source' => 'garbage']));
        $this->rejected(4025, $insert(['attendance_event_type' => 'clock_out', 'attendance_event_source' => 'server_auto']));
        $this->assertFalse($this->database->table('notification_events')->where('event_key', $row['event_key'])->exists());
    }

    public function test_any_attendance_history_refuses_rollback_before_any_ddl(): void
    {
        $this->recorder();
        $this->moveTo('2026-11-01 10:00:00');
        $this->clockIn();
        $before = $this->schema();
        $this->refusedRollback();
        $this->notices();
        $this->refusedRollback();
        $this->assertSame($before, $this->schema());
        // The real correction, its auto close and the approval each produced one notice.
        $this->assertSame(3, $this->database->table('notification_events')->where('source_module', 'attendance')->count());
    }

    public function test_rollback_restores_the_exact_66_contract_and_recreation_restores_67(): void
    {
        $current = $this->schema();
        $this->migration()->down();
        $restored = $this->schema();
        $this->assertFalse(Schema::connection('mariadb')->hasColumn('notification_events', 'attendance_user_id'));
        $leftovers = array_filter(array_merge(...$restored), fn (array $row): bool => str_contains(json_encode($row), 'attendance_user')
            || str_contains(json_encode($row), 'notice_unique') || str_contains(json_encode($row), 'notification_events_attendance'));
        $this->assertSame([], $leftovers);
        $kindSource = $this->database->selectOne("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'notification_events' AND CONSTRAINT_NAME = 'chk_notification_events_kind_source'")->CHECK_CLAUSE;
        $this->assertStringContainsString("'calendar'", $kindSource);
        $this->assertStringNotContainsString("'attendance'", $kindSource);
        $this->assertSame($this->without67($current), $this->without67($restored));

        $this->migration()->up();
        $this->assertSame($current, $this->schema());
        $this->migration()->down();
        $this->assertSame($restored, $this->schema());
        $this->migration()->up();
        $this->assertSame($current, $this->schema());
    }

    /** One real correction with its auto close and an approval; the commands themselves produce the three notices. */
    private function notices(): array
    {
        if (! isset($this->actors['staff'])) {
            $this->recorder();
        }
        $this->member('hr', 'hr', $hrDepartment = $this->department('HR'));
        $this->moveTo('2026-11-01 10:00:00');
        $started = $this->database->table('attendance_sessions')->where('user_id', $this->staff['id'])->where('status', 'open')->first(['id', 'version'])
            ?? (object) $this->clockIn()['session'];
        $corrections = app(AttendanceCorrections::class);
        $changed = $corrections->correctTime($this->actors['hr']['session'], $this->key(), ['session_id' => $started->id, 'version' => $started->version,
            'reason' => 'تصحيح موثّق بناء على سجل العمل', 'start_at_utc' => $this->utc('2026-10-31 09:00')]);
        $auto = (int) $this->database->table('attendance_sessions')->where('id', $started->id)->value('end_event_id');
        $approval = $corrections->approveAutoClose($this->actors['hr']['session'], $this->key(), ['session_id' => $started->id,
            'version' => $changed['session']['version'], 'actual_end_at_utc' => $this->utc('2026-10-31 17:00'), 'reason' => 'تأكيد وقت الخروج الفعلي بعد المراجعة']);
        $notice = fn (string $column, int $source): int => (int) $this->database->table('notification_events')->where($column, $source)->value('id');

        return ['adjusted' => $notice('attendance_adjustment_id', $changed['adjustment']['id']), 'closed' => $notice('attendance_event_id', $auto),
            'adjustment' => $changed['adjustment']['id'], 'approval' => $approval['adjustment']['id'], 'auto' => $auto,
            'clock_in' => (int) $this->database->table('attendance_events')->where('source', 'employee')->where('event_type', 'clock_in')->value('id'),
            'hr' => $this->actors['hr']['id'], 'hr_department' => $hrDepartment];
    }

    private function resolve(array $changes, array $notices): array
    {
        return array_map(fn ($value) => is_string($value) && isset($notices[$value]) ? $notices[$value] : $value, $changes);
    }

    private function refusedChange(int $code, int $id, array $changes): void
    {
        $this->rejected($code, fn () => $this->database->table('notification_events')->where('id', $id)->update($changes));
    }

    private function rejected(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The attendance notice invariant must also hold below the producer.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }

    private function refusedRollback(): void
    {
        try {
            $this->migration()->down();
            $this->fail('Rollback must preserve attendance history and its notices.');
        } catch (RuntimeException $error) {
            $this->assertSame(self::HISTORY, $error->getMessage());
        }
    }

    /** The 67 schema with every object 67 adds removed and its widened kind/source check set aside (checked separately). */
    private function without67(array $schema): array
    {
        $added = ['attendance_user_id', 'attendance_adjustment_id', 'attendance_event_', 'notice_unique', 'notification_events_attendance', 'chk_notification_events_attendance'];
        $kept = array_map(fn (array $rows): array => array_values(array_filter($rows,
            fn (array $row): bool => ! array_filter($added, fn (string $name): bool => str_contains(json_encode($row), $name)))), $schema);
        $kept[3] = array_map(fn (array $row): array => $row['CONSTRAINT_NAME'] === 'chk_notification_events_kind_source' ? ['CHECK_CLAUSE' => 'kind_source'] + $row : $row, $kept[3]);

        return $kept;
    }

    /** Columns, indexes, keys and checks of the tables 67 touches, compared exactly. */
    private function schema(): array
    {
        $tables = "TABLE_NAME IN ('notification_events', 'user_notifications', 'attendance_events', 'attendance_adjustments')";
        $rows = fn (string $sql): array => array_map(fn (object $row): array => (array) $row, $this->database->select($sql));

        return [
            $rows("SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, ORDINAL_POSITION"),
            $rows("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX"),
            $rows("SELECT TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION"),
            $rows("SELECT TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, CONSTRAINT_NAME"),
        ];
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_01_000067_add_attendance_notifications.php');
    }
}
