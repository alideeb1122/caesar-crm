<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\RestoresArgoReports;
use Tests\Support\StaffSetupTestCase;

/** ATT1a schema only: rows are written directly to prove the database invariants below any future command service. */
class AttendanceSchemaTest extends StaffSetupTestCase
{
    use RestoresArgoReports;

    private const DAY = '2026-11-01';

    private const IN = '2026-11-01 07:00:00.000000';

    private const OUT = '2026-11-01 15:00:00.000000';

    private bool $restoreExceptions = false;

    private bool $restoreReminders = false;

    private bool $restoreEligibility = false;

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
        // Keep the existing exact 65/66 metadata assertions independent of the later exception tables.
        // 69 depends on 67 and 65; roll it back first so the older exact metadata stays comparable.
        if (Schema::connection('mariadb')->hasTable('attendance_missing_checkin_alerts')) {
            (require database_path('migrations/2026_11_02_000069_add_attendance_reminders.php'))->down();
            $this->restoreReminders = true;
        }
        if (Schema::connection('mariadb')->hasTable('attendance_calendar_exceptions')) {
            (require database_path('migrations/2026_11_02_000068_create_attendance_exceptions.php'))->down();
            $this->restoreExceptions = true;
        }
        $this->activeStaff('employee');
        // 70 references only identity tables. The lifecycle commands above lock its marker, so roll it back after them; while
        // not activated it captured nothing, and the exact counts below stay those of 65/66.
        if (Schema::connection('mariadb')->hasTable('attendance_eligibility_activation')) {
            (require database_path('migrations/2026_11_03_000070_add_attendance_eligibility_history.php'))->down();
            $this->restoreEligibility = true;
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            // Attendance rows first (HR adjustments newest first, then anchors), then only attendance commands, before the parent
            // removes users and departments.
            $this->database->table('attendance_sessions')->delete();
            $this->database->table('attendance_adjustments')->orderByDesc('sequence')->delete();
            $this->database->table('attendance_session_anchors')->delete();
            $this->database->table('attendance_events')->delete();
            $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->delete();
            if ($this->restoreExceptions) {
                (require database_path('migrations/2026_11_02_000068_create_attendance_exceptions.php'))->up();
            }
            if ($this->restoreReminders) {
                (require database_path('migrations/2026_11_02_000069_add_attendance_reminders.php'))->up();
            }
            if ($this->restoreEligibility) {
                (require database_path('migrations/2026_11_03_000070_add_attendance_eligibility_history.php'))->up();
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

    public function test_schema_has_exact_columns_restrict_composite_endpoints_and_a_stored_open_user_key(): void
    {
        $columns = fn (string $table): array => array_column($this->database->select("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION", [$table]), 'COLUMN_NAME');
        // No hours, duration or totals column: durations are always derived from the effective movement times.
        $this->assertSame(['id', 'user_id', 'department_id', 'work_date', 'session_type', 'event_type', 'occurred_at_utc', 'source', 'command_attempt_id', 'created_at'],
            $columns('attendance_events'));
        // Migration 66 adds sourced HR pointers, the original exit snapshot and generated effective times, still no hours.
        $this->assertSame(['id', 'user_id', 'department_id', 'work_date', 'session_type', 'status', 'start_event_id', 'start_event_type', 'end_event_id',
            'end_event_type', 'original_end_at_utc', 'opened_at_utc', 'auto_closed_at_utc', 'version', 'open_user_id', 'anchor_id', 'anchor_origin',
            'origin_adjustment_id', 'origin_kind', 'start_adjustment_id', 'adj_start_at_utc', 'adj_work_date', 'end_adjustment_id', 'adj_end_at_utc',
            'approval_adjustment_id', 'approval_kind', 'void_adjustment_id', 'void_kind', 'auto_close_basis_adjustment_id', 'auto_close_basis_at_utc',
            'effective_work_date', 'effective_start_at_utc', 'effective_end_at_utc', 'created_at', 'updated_at'], $columns('attendance_sessions'));

        $generated = $this->database->selectOne("SELECT IS_GENERATED, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'attendance_sessions' AND COLUMN_NAME = 'open_user_id'");
        $this->assertSame('ALWAYS', $generated->IS_GENERATED);
        $this->assertMatchesRegularExpression('/\A(STORED|PERSISTENT) GENERATED\z/', $generated->EXTRA);
        $this->assertStringContainsString("'open'", $generated->GENERATION_EXPRESSION);
        $index = $this->database->select("SELECT NON_UNIQUE, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'attendance_sessions' AND INDEX_NAME = 'attendance_sessions_open_user_unique'");
        $this->assertSame([[0, 'open_user_id']], array_map(fn (object $row): array => [(int) $row->NON_UNIQUE, $row->COLUMN_NAME], $index));

        $references = $this->database->select("SELECT REFERENCED_TABLE_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('attendance_events', 'attendance_sessions', 'attendance_session_anchors', 'attendance_adjustments')");
        // 65: 7; 66: anchors 3, adjustments 6, session pointers and the original exit snapshot 15.
        $this->assertCount(31, $references);
        foreach ($references as $reference) {
            $this->assertContains($reference->REFERENCED_TABLE_NAME, ['users', 'departments', 'roles', 'command_attempts', 'attendance_events',
                'attendance_session_anchors', 'attendance_adjustments']);
            $this->assertSame(['RESTRICT', 'RESTRICT'], [$reference->DELETE_RULE, $reference->UPDATE_RULE]);
        }
        $pairs = fn (string $constraint): array => array_map(fn (object $row): string => $row->COLUMN_NAME.'>'.$row->REFERENCED_COLUMN_NAME, $this->database->select(
            "SELECT COLUMN_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'attendance_sessions' AND CONSTRAINT_NAME = ? ORDER BY ORDINAL_POSITION", [$constraint]));
        $this->assertSame(['start_event_id>id', 'user_id>user_id', 'department_id>department_id', 'work_date>work_date', 'session_type>session_type',
            'start_event_type>event_type', 'opened_at_utc>occurred_at_utc'], $pairs('attendance_sessions_start_fk'));
        $this->assertSame(['end_event_id>id', 'user_id>user_id', 'department_id>department_id', 'work_date>work_date', 'session_type>session_type',
            'end_event_type>event_type'], $pairs('attendance_sessions_end_fk'));
        foreach (['attendance_events', 'attendance_sessions'] as $table) {
            $metadata = $this->database->selectOne("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ?", [$table]);
            $this->assertSame(['InnoDB', 'utf8mb4_unicode_ci'], [$metadata->ENGINE, $metadata->TABLE_COLLATION]);
        }
    }

    public function test_movements_pair_into_regular_and_overtime_sessions_with_one_open_session_per_user(): void
    {
        $regular = $this->complete($this->openSession($this->event()), $this->event(['event_type' => 'clock_out', 'occurred_at_utc' => self::OUT, 'created_at' => self::OUT]), self::OUT);
        $overtime = $this->openSession($this->event(['session_type' => 'overtime', 'occurred_at_utc' => '2026-11-01 16:00:00', 'created_at' => '2026-11-01 16:00:00']),
            ['session_type' => 'overtime', 'opened_at_utc' => '2026-11-01 16:00:00', 'created_at' => '2026-11-01 16:00:00', 'updated_at' => '2026-11-01 16:00:00']);
        $this->assertSame([null, $this->staff['id']], $this->database->table('attendance_sessions')->orderBy('id')->pluck('open_user_id')->map(fn ($id) => $id === null ? null : (int) $id)->all());

        $second = $this->event(['occurred_at_utc' => '2026-11-01 17:00:00', 'created_at' => '2026-11-01 17:00:00']);
        $this->refused(1062, fn () => $this->openSession($second, ['opened_at_utc' => '2026-11-01 17:00:00', 'created_at' => '2026-11-01 17:00:00', 'updated_at' => '2026-11-01 17:00:00']));

        // The 24-hour close is a server movement without a command; its session awaits HR review instead of counting.
        $auto = $this->event(['session_type' => 'overtime', 'event_type' => 'clock_out', 'source' => 'server_auto', 'command_attempt_id' => null,
            'occurred_at_utc' => '2026-11-02 16:00:00', 'created_at' => '2026-11-02 16:05:00']);
        $this->database->table('attendance_sessions')->where('id', $overtime)->update(['status' => 'pending_review', 'end_event_id' => $auto, 'end_event_type' => 'clock_out',
            'original_end_at_utc' => '2026-11-02 16:00:00', 'auto_closed_at_utc' => '2026-11-02 16:00:00', 'version' => 2, 'updated_at' => '2026-11-02 16:05:00']);
        $rows = $this->database->table('attendance_sessions')->orderBy('id')->get(['id', 'status', 'open_user_id']);
        $this->assertSame([[$regular, 'completed', null], [$overtime, 'pending_review', null]], $rows->map(fn (object $row): array => [(int) $row->id, $row->status, $row->open_user_id])->all());
        $this->openSession($second, ['opened_at_utc' => '2026-11-01 17:00:00', 'created_at' => '2026-11-02 16:06:00', 'updated_at' => '2026-11-02 16:06:00']);
    }

    public static function invalidEvents(): array
    {
        return [
            'unknown session type' => [['session_type' => 'night']], 'case variant session type' => [['session_type' => 'Regular']],
            'padded event type' => [['event_type' => 'clock_in ']], 'unknown source' => [['source' => 'hr']],
            'employee movement without command' => [['command_attempt_id' => null]],
            'server clock in' => [['source' => 'server_auto', 'command_attempt_id' => null]],
            'server movement with command' => [['source' => 'server_auto', 'event_type' => 'clock_out']],
            'recorded before it occurred' => [['created_at' => '2026-11-01 06:59:59.999999']], 'ancient work date' => [['work_date' => '0999-12-31']],
        ];
    }

    #[DataProvider('invalidEvents')]
    public function test_database_refuses_an_invalid_original_movement(array $changes): void
    {
        $this->refused(4025, fn () => $this->event($changes));
    }

    public static function invalidSessions(): array
    {
        $end = ['end_event_id' => 'end', 'end_event_type' => 'clock_out'];
        $review = ['status' => 'pending_review', 'auto_closed_at_utc' => '2026-11-02 07:30:00', 'updated_at' => '2026-11-02 07:30:00'] + $end;

        return [
            'unknown status' => [['status' => 'closed']], 'case variant status' => [['status' => 'Open']], 'open with end' => [$end],
            'completed without end' => [['status' => 'completed']], 'end without type' => [['status' => 'completed', 'end_event_id' => 'end']],
            'start equals end' => [['status' => 'completed', 'end_event_id' => 'start', 'end_event_type' => 'clock_out']],
            'start type other than clock in' => [['start_event_type' => 'clock_out']],
            'review without automatic close' => [['auto_closed_at_utc' => null] + $review], 'completed with automatic close' => [['status' => 'completed'] + $review],
            'automatic close before 24 hours' => [['auto_closed_at_utc' => '2026-11-02 06:59:59.999999'] + $review],
            'automatic close after last update' => [['updated_at' => '2026-11-02 07:29:59'] + $review],
            'voided while open' => [['status' => 'voided']], 'zero version' => [['version' => 0]],
            'updated before created' => [['updated_at' => '2026-11-01 06:59:59']], 'opened after created' => [['created_at' => '2026-11-01 06:59:59']],
        ];
    }

    #[DataProvider('invalidSessions')]
    public function test_database_refuses_an_incoherent_session_state(array $changes): void
    {
        $start = $this->event();
        $session = $this->openSession($start);
        $end = $this->event(['event_type' => 'clock_out', 'occurred_at_utc' => self::OUT, 'created_at' => self::OUT]);
        $changes = array_map(fn ($value) => match ($value) {
            'end' => $end, 'start' => $start, default => $value,
        }, $changes);
        $this->refused(4025, fn () => $this->database->table('attendance_sessions')->where('id', $session)->update($changes));
    }

    public static function foreignEndpoints(): array
    {
        return [
            'overtime end of a regular session' => [['session_type' => 'overtime']], 'end on the next work date' => [['work_date' => '2026-11-02']],
            'end in another department' => [['department_id' => 'other']], 'end of another user' => [['user_id' => 'owner']],
            'clock in used as end' => [['event_type' => 'clock_in']],
        ];
    }

    #[DataProvider('foreignEndpoints')]
    public function test_session_end_must_be_a_clock_out_of_the_same_user_department_day_and_type(array $changes): void
    {
        $session = $this->openSession($this->event());
        $end = $this->event(array_map(fn ($value) => match ($value) {
            'other' => $this->otherDepartment(), 'owner' => (int) $this->database->table('users')->where('id', '<>', $this->staff['id'])->value('id'), default => $value,
        }, $changes) + ['event_type' => 'clock_out', 'occurred_at_utc' => self::OUT, 'created_at' => self::OUT]);
        $this->refused(1452, fn () => $this->database->table('attendance_sessions')->where('id', $session)
            ->update(['status' => 'completed', 'end_event_id' => $end, 'end_event_type' => 'clock_out', 'original_end_at_utc' => self::OUT, 'version' => 2, 'updated_at' => self::OUT]));
    }

    public function test_session_start_is_its_own_original_clock_in_with_the_same_identity_and_time(): void
    {
        $start = $this->event();
        foreach ([['opened_at_utc' => '2026-11-01 07:00:00.000001', 'created_at' => self::OUT, 'updated_at' => self::OUT], ['work_date' => '2026-10-31'],
            ['session_type' => 'overtime'], ['department_id' => $this->otherDepartment()]] as $changes) {
            $this->refused(1452, fn () => $this->openSession($start, $changes));
        }
        $this->refused(1452, fn () => $this->openSession($this->event(['event_type' => 'clock_out', 'occurred_at_utc' => self::OUT, 'created_at' => self::OUT]),
            ['opened_at_utc' => self::OUT, 'created_at' => self::OUT, 'updated_at' => self::OUT]));
        $this->assertSame(0, $this->database->table('attendance_sessions')->count());
    }

    public function test_original_movements_and_their_commands_cannot_be_reused_or_deleted(): void
    {
        $start = $this->event();
        $end = $this->event(['event_type' => 'clock_out', 'occurred_at_utc' => self::OUT, 'created_at' => self::OUT]);
        $this->complete($this->openSession($start), $end, self::OUT);
        // No session is open here: only start_unique, not the open-user key, can reject this reuse.
        $this->refused(1062, fn () => $this->openSession($start, ['created_at' => self::OUT, 'updated_at' => self::OUT]));
        // Opened before the reused exit, so 66's interval check passes and only end_unique can reject the reuse.
        $later = ['opened_at_utc' => '2026-11-01 14:00:00', 'created_at' => '2026-11-01 16:00:00', 'updated_at' => '2026-11-01 16:00:00'];
        $other = $this->openSession($this->event(['occurred_at_utc' => '2026-11-01 14:00:00', 'created_at' => '2026-11-01 16:00:00']), $later);
        $command = (int) $this->database->table('attendance_events')->where('id', $start)->value('command_attempt_id');
        foreach ([fn () => $this->complete($other, $end, '2026-11-01 16:00:00'),
            fn () => $this->event(['occurred_at_utc' => '2026-11-01 18:00:00', 'created_at' => '2026-11-01 18:00:00', 'command_attempt_id' => $command])] as $reuse) {
            $this->refused(1062, $reuse);
        }
        $this->refused(1451, fn () => $this->database->table('attendance_events')->where('id', $start)->delete());
        $this->refused(1451, fn () => $this->database->table('command_attempts')->where('id', $command)->delete());
    }

    public function test_uncommitted_open_session_blocks_a_peer_open_session_until_commit_then_duplicates(): void
    {
        // Schema proof only: the unique generated key, not the command service's user-row lock, serializes these two writers.
        config()->set('database.connections.mariadb_peer', config('database.connections.mariadb'));
        $peer = DB::connection('mariadb_peer');
        $peerOpen = function () use ($peer): void {
            $peer->beginTransaction();
            $command = (int) $peer->table('command_attempts')->insertGetId(['actor_user_id' => $this->staff['id'], 'command_type' => 'attendance.clock_in',
                'scope_key' => 'self', 'idempotency_key' => bin2hex(random_bytes(16)), 'payload_hash' => str_repeat('0', 64), 'state' => 'processing', 'created_at' => self::OUT]);
            $event = (int) $peer->table('attendance_events')->insertGetId($this->eventRow(['occurred_at_utc' => self::OUT, 'created_at' => self::OUT, 'command_attempt_id' => $command]));
            $peer->table('attendance_sessions')->insert($this->sessionRow($event, ['opened_at_utc' => self::OUT, 'created_at' => self::OUT, 'updated_at' => self::OUT]));
        };
        try {
            $this->database->beginTransaction();
            $this->openSession($this->event());
            $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $this->refused(1205, $peerOpen);
            $peer->rollBack();

            $this->database->commit();
            $this->refused(1062, $peerOpen);
            $peer->rollBack();
            $this->assertSame([1, 1], [$this->database->table('attendance_sessions')->count(), $this->database->table('attendance_events')->count()]);
        } finally {
            while ($peer->transactionLevel() > 0) {
                $peer->rollBack();
            }
            DB::purge('mariadb_peer');
        }
    }

    public function test_populated_rollback_refuses_before_dropping_either_attendance_table(): void
    {
        $this->openSession($this->event());
        $migration = require database_path('migrations/2026_11_01_000065_create_attendance_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must preserve attendance history.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of populated attendance tables.', $error->getMessage());
        }
        // The two 65 tables plus 66's anchors, adjustments and HR lock row table.
        $this->assertSame(5, (int) $this->database->selectOne("SELECT COUNT(*) AS count FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('attendance_events', 'attendance_sessions', 'attendance_session_anchors', 'attendance_adjustments', 'attendance_hr_locks')")->count);
        $this->assertSame([1, 1], [$this->database->table('attendance_events')->count(), $this->database->table('attendance_sessions')->count()]);
    }

    private function event(array $changes = []): int
    {
        if (! array_key_exists('command_attempt_id', $changes)) {
            $changes['command_attempt_id'] = (int) $this->database->table('command_attempts')->insertGetId([
                'actor_user_id' => $this->staff['id'], 'command_type' => 'attendance.clock_in', 'scope_key' => 'self',
                'idempotency_key' => bin2hex(random_bytes(16)), 'payload_hash' => str_repeat('0', 64), 'state' => 'processing', 'created_at' => self::IN,
            ]);
        }

        return (int) $this->database->table('attendance_events')->insertGetId($this->eventRow($changes));
    }

    private function eventRow(array $changes): array
    {
        return array_replace(['user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'work_date' => self::DAY,
            'session_type' => 'regular', 'event_type' => 'clock_in', 'occurred_at_utc' => self::IN, 'source' => 'employee', 'created_at' => self::IN], $changes);
    }

    private function openSession(int $start, array $changes = []): int
    {
        return (int) $this->database->table('attendance_sessions')->insertGetId($this->sessionRow($start, $changes));
    }

    private function sessionRow(int $start, array $changes): array
    {
        return array_replace(['user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'work_date' => self::DAY, 'session_type' => 'regular',
            'status' => 'open', 'start_event_id' => $start, 'start_event_type' => 'clock_in', 'opened_at_utc' => self::IN, 'version' => 1,
            'created_at' => self::IN, 'updated_at' => self::IN], $changes);
    }

    private function complete(int $session, int $end, string $at): int
    {
        // 66: the original exit time is a snapshot proven by the event's composite identity.
        $this->database->table('attendance_sessions')->where('id', $session)->update(['status' => 'completed', 'end_event_id' => $end, 'end_event_type' => 'clock_out',
            'original_end_at_utc' => $this->database->table('attendance_events')->where('id', $end)->value('occurred_at_utc'), 'version' => 2, 'updated_at' => $at]);

        return $session;
    }

    private function otherDepartment(): int
    {
        return (int) $this->database->table('departments')->insertGetId([
            'code' => 'OTHER', 'name_ar' => 'آخر', 'name_en' => 'Other', 'display_order' => 0, 'status' => 'active',
            'created_at' => '2026-10-31 00:00:00', 'updated_at' => '2026-10-31 00:00:00',
        ]);
    }

    private function refused(int $code, callable $write): void
    {
        try {
            $write();
            $this->fail('The attendance invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }
}
