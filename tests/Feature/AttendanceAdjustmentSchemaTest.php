<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\RestoresArgoReports;
use Tests\Support\StaffSetupTestCase;

/** ATT2-HRa schema only (migration 66): rows are written directly to prove the invariants below the HR command service. */
class AttendanceAdjustmentSchemaTest extends StaffSetupTestCase
{
    use RestoresArgoReports;

    private const DAY = '2026-11-01';

    private const IN = '2026-11-01 07:00:00.000000';

    private const OUT = '2026-11-01 15:00:00.000000';

    private const LATER = '2026-11-02 08:00:00.000000';

    private bool $restoreNotices = false;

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
        // 69 depends on 67 and 65; roll it back first so the older exact metadata stays comparable.
        if (Schema::connection('mariadb')->hasTable('attendance_missing_checkin_alerts')) {
            (require database_path('migrations/2026_11_02_000069_add_attendance_reminders.php'))->down();
            $this->restoreReminders = true;
        }
        if (Schema::connection('mariadb')->hasTable('attendance_calendar_exceptions')) {
            (require database_path('migrations/2026_11_02_000068_create_attendance_exceptions.php'))->down();
            $this->restoreExceptions = true;
        }
        // Exercise the exact 66/65 contracts without later incoming notice FKs; restore 67 after cleanup.
        if (Schema::connection('mariadb')->hasColumn('notification_events', 'attendance_user_id')) {
            (require database_path('migrations/2026_11_01_000067_add_attendance_notifications.php'))->down();
            $this->restoreNotices = true;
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
            if (! Schema::connection('mariadb')->hasTable('attendance_adjustments')) {
                $this->restore66();
            }
            $this->database->table('attendance_sessions')->delete();
            $this->database->table('attendance_adjustments')->orderByDesc('sequence')->delete();
            $this->database->table('attendance_session_anchors')->delete();
            $this->database->table('attendance_events')->delete();
            $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->delete();
            if ($this->restoreNotices) {
                (require database_path('migrations/2026_11_01_000067_add_attendance_notifications.php'))->up();
            }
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

    public function test_new_tables_have_exact_columns_restrict_keys_a_single_lock_row_and_stored_effective_times(): void
    {
        $columns = fn (string $table): array => array_column($this->database->select("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION", [$table]), 'COLUMN_NAME');
        $this->assertSame(['id', 'user_id', 'department_id', 'work_date', 'session_type', 'origin', 'original_start_event_id', 'original_start_event_type',
            'original_opened_at_utc', 'created_at'], $columns('attendance_session_anchors'));
        $this->assertSame(['id', 'anchor_id', 'user_id', 'department_id', 'session_type', 'anchor_origin', 'sequence', 'previous_sequence', 'kind',
            'set_start_at_utc', 'set_work_date', 'set_end_at_utc', 'eligible_attestation', 'reason', 'before_status', 'before_version', 'before_work_date',
            'before_start_at_utc', 'before_end_at_utc', 'after_status', 'after_version', 'after_work_date', 'after_start_at_utc', 'after_end_at_utc',
            'actor_user_id', 'actor_role_id', 'actor_department_id', 'command_attempt_id', 'created_at'], $columns('attendance_adjustments'));
        $this->assertSame(['corrections'], $this->database->table('attendance_hr_locks')->pluck('name')->all());
        $this->refused(4025, fn () => $this->database->table('attendance_hr_locks')->insert(['name' => 'other']));

        foreach (['effective_work_date' => 'adj_work_date', 'effective_start_at_utc' => 'adj_start_at_utc', 'effective_end_at_utc' => 'adj_end_at_utc'] as $column => $source) {
            $generated = $this->database->selectOne("SELECT EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND TABLE_NAME = 'attendance_sessions' AND COLUMN_NAME = ?", [$column]);
            $this->assertMatchesRegularExpression('/\A(STORED|PERSISTENT) GENERATED\z/', $generated->EXTRA);
            $this->assertStringContainsString($source, $generated->GENERATION_EXPRESSION);
        }
        $counts = collect($this->database->select("SELECT TABLE_NAME, COUNT(*) AS count FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('attendance_events', 'attendance_sessions', 'attendance_session_anchors', 'attendance_adjustments') AND DELETE_RULE = 'RESTRICT' AND UPDATE_RULE = 'RESTRICT' GROUP BY TABLE_NAME"))
            ->mapWithKeys(fn (object $row): array => [$row->TABLE_NAME => (int) $row->count])->sortKeys()->all();
        $this->assertSame(['attendance_adjustments' => 6, 'attendance_events' => 3, 'attendance_session_anchors' => 3, 'attendance_sessions' => 19], $counts);
        // Acyclic: anchors and adjustments never reference sessions, and only adjustments reference themselves (the sequence).
        $back = $this->database->select("SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND TABLE_NAME IN ('attendance_session_anchors', 'attendance_adjustments', 'attendance_events') AND REFERENCED_TABLE_NAME IN ('attendance_sessions', 'attendance_session_anchors', 'attendance_adjustments')");
        $this->assertSame([['attendance_adjustments', 'attendance_adjustments'], ['attendance_adjustments', 'attendance_session_anchors']],
            collect($back)->map(fn (object $row): array => [$row->TABLE_NAME, $row->REFERENCED_TABLE_NAME])->sort()->values()->all());
    }

    public function test_an_employee_anchor_is_exactly_its_sessions_original_clock_in(): void
    {
        $start = $this->event();
        $this->insertSession($start);
        foreach ([['work_date' => '2026-10-31'], ['session_type' => 'overtime'], ['original_opened_at_utc' => '2026-11-01 07:00:00.000001'],
            ['department_id' => $this->otherDepartment()]] as $changes) {
            $this->refused(1452, fn () => $this->anchor($start, $changes));
        }
        $this->refused(4025, fn () => $this->anchor($start, ['origin' => 'hr']));
        $this->refused(4025, fn () => $this->anchor($start, ['original_start_event_type' => null]));
        $this->anchor($start);
        $this->refused(1062, fn () => $this->anchor($start));
    }

    public function test_session_pointers_need_their_own_anchor_and_the_exact_sourced_value(): void
    {
        $start = $this->event();
        $session = $this->insertSession($start);
        $anchor = $this->anchor($start);
        $adjustment = $this->adjustment($anchor);
        $otherStart = $this->event(['occurred_at_utc' => '2026-11-01 16:00:00', 'created_at' => '2026-11-01 16:00:00']);
        $otherAnchor = $this->anchor($otherStart);
        $foreign = $this->adjustment($otherAnchor, ['before_start_at_utc' => '2026-11-01 16:00:00']);
        $pointer = ['anchor_id' => $anchor, 'anchor_origin' => 'employee', 'start_adjustment_id' => $adjustment, 'adj_start_at_utc' => '2026-11-01 06:30:00',
            'adj_work_date' => self::DAY, 'version' => 2, 'updated_at' => self::LATER];

        foreach ([1452 => [['adj_start_at_utc' => '2026-11-01 06:30:00.000001'], ['adj_work_date' => '2026-10-31'], ['start_adjustment_id' => $foreign],
            ['anchor_id' => $otherAnchor]], 4025 => [['adj_start_at_utc' => null, 'adj_work_date' => null], ['anchor_id' => null, 'anchor_origin' => null],
                ['anchor_origin' => 'hr']]] as $code => $cases) {
            foreach ($cases as $changes) {
                $this->refused($code, fn () => $this->update($session, array_replace($pointer, $changes)));
            }
        }
        $this->update($session, $pointer);
        $row = $this->database->table('attendance_sessions')->where('id', $session)->first();
        $this->assertSame([self::IN, self::DAY, '2026-11-01 06:30:00.000000', self::DAY, null], [$row->opened_at_utc, $row->work_date,
            $row->effective_start_at_utc, $row->effective_work_date, $row->effective_end_at_utc]);

        // No status or version is tied to the HR snapshot: the employee's own exit still completes the corrected session.
        $end = $this->event(['event_type' => 'clock_out', 'occurred_at_utc' => self::OUT, 'created_at' => self::OUT]);
        $exit = ['status' => 'completed', 'end_event_id' => $end, 'end_event_type' => 'clock_out', 'original_end_at_utc' => self::OUT, 'version' => 3];
        $this->refused(4025, fn () => $this->update($session, ['original_end_at_utc' => null] + $exit));
        $this->refused(1452, fn () => $this->update($session, ['original_end_at_utc' => '2026-11-01 15:00:00.000001'] + $exit));
        $this->update($session, $exit);
        $this->assertSame(self::OUT, $this->database->table('attendance_sessions')->where('id', $session)->value('effective_end_at_utc'));

        // A nullable end can neither leave its owner nor exist without its value.
        $ending = $this->adjustment($anchor, ['sequence' => 2, 'previous_sequence' => 1, 'set_start_at_utc' => null, 'set_work_date' => null,
            'set_end_at_utc' => '2026-11-01 14:00:00', 'before_status' => 'completed', 'before_version' => 3, 'before_start_at_utc' => '2026-11-01 06:30:00',
            'before_end_at_utc' => self::OUT, 'after_status' => 'completed', 'after_version' => 4, 'after_start_at_utc' => '2026-11-01 06:30:00',
            'after_end_at_utc' => '2026-11-01 14:00:00']);
        $this->refused(4025, fn () => $this->update($session, ['end_adjustment_id' => $ending]));
        $this->refused(1452, fn () => $this->update($session, ['end_adjustment_id' => $foreign, 'adj_end_at_utc' => '2026-11-01 14:00:00']));
        $this->update($session, ['end_adjustment_id' => $ending, 'adj_end_at_utc' => '2026-11-01 14:00:00', 'version' => 4]);
        $this->assertSame([$end, self::OUT, '2026-11-01 14:00:00.000000'], array_values((array) $this->database->table('attendance_sessions')
            ->where('id', $session)->first(['end_event_id', 'original_end_at_utc', 'effective_end_at_utc'])));
        $this->assertSame((int) $end, (int) $this->database->table('attendance_sessions')->where('id', $session)->value('end_event_id'));
    }

    public function test_a_completed_auto_close_needs_a_real_approval_and_a_void_needs_a_real_void(): void
    {
        $start = $this->event();
        $session = $this->insertSession($start);
        $boundary = '2026-11-02 07:00:00.000000';
        $auto = $this->event(['event_type' => 'clock_out', 'source' => 'server_auto', 'command_attempt_id' => null, 'occurred_at_utc' => $boundary, 'created_at' => self::LATER]);
        $review = ['status' => 'pending_review', 'end_event_id' => $auto, 'end_event_type' => 'clock_out', 'original_end_at_utc' => $boundary,
            'auto_closed_at_utc' => $boundary, 'version' => 2, 'updated_at' => self::LATER];
        // Exactly the basis plus 24 hours, and the original exit is that automatic movement.
        $this->refused(4025, fn () => $this->update($session, ['auto_closed_at_utc' => '2026-11-02 07:00:00.000001'] + $review));
        $this->update($session, $review);
        $this->refused(4025, fn () => $this->update($session, ['status' => 'completed']));

        $anchor = $this->anchor($start);
        $correction = $this->adjustment($anchor, ['before_status' => 'pending_review', 'before_version' => 2, 'before_end_at_utc' => $boundary,
            'set_end_at_utc' => '2026-11-02 06:30:00', 'after_status' => 'pending_review', 'after_version' => 3, 'after_end_at_utc' => '2026-11-02 06:30:00']);
        $approval = $this->adjustment($anchor, ['sequence' => 2, 'previous_sequence' => 1, 'kind' => 'approve_auto_close', 'set_start_at_utc' => null,
            'set_work_date' => null, 'set_end_at_utc' => self::OUT, 'before_status' => 'pending_review', 'before_version' => 3,
            'before_start_at_utc' => '2026-11-01 06:30:00', 'before_end_at_utc' => '2026-11-02 06:30:00', 'after_status' => 'completed', 'after_version' => 4,
            'after_start_at_utc' => '2026-11-01 06:30:00', 'after_end_at_utc' => self::OUT]);
        $approved = ['status' => 'completed', 'anchor_id' => $anchor, 'anchor_origin' => 'employee', 'end_adjustment_id' => $approval, 'adj_end_at_utc' => self::OUT,
            'approval_adjustment_id' => $approval, 'approval_kind' => 'approve_auto_close', 'version' => 4];
        $this->refused(1452, fn () => $this->update($session, ['approval_adjustment_id' => $correction] + $approved));
        $this->refused(4025, fn () => $this->update($session, ['end_adjustment_id' => null, 'adj_end_at_utc' => null] + $approved));
        $this->refused(4025, fn () => $this->update($session, ['auto_closed_at_utc' => null] + $approved));
        $this->update($session, $approved);
        $this->assertSame([$boundary, $boundary, 'completed'], array_values((array) $this->database->table('attendance_sessions')->where('id', $session)
            ->first(['auto_closed_at_utc', 'original_end_at_utc', 'status'])));

        $this->refused(4025, fn () => $this->update($session, ['status' => 'voided']));
        $this->refused(1452, fn () => $this->update($session, ['status' => 'voided', 'void_adjustment_id' => $approval, 'void_kind' => 'void']));
        // Nothing follows a void.
        $void = $this->adjustment($anchor, ['sequence' => 3, 'previous_sequence' => 2, 'kind' => 'void', 'set_start_at_utc' => null, 'set_work_date' => null,
            'before_status' => 'completed', 'before_version' => 4, 'before_start_at_utc' => '2026-11-01 06:30:00', 'before_end_at_utc' => self::OUT, 'after_status' => 'voided', 'after_version' => 5,
            'after_end_at_utc' => self::OUT]);
        $this->refused(4025, fn () => $this->adjustment($anchor, ['sequence' => 4, 'previous_sequence' => 3, 'before_status' => 'voided', 'before_version' => 5,
            'after_status' => 'voided', 'after_version' => 6]));
        $this->update($session, ['status' => 'voided', 'void_adjustment_id' => $void, 'void_kind' => 'void', 'version' => 5]);
    }

    public function test_the_24_hour_cap_holds_for_sessions_and_hr_snapshots(): void
    {
        $session = $this->insertSession($this->event());
        $end = $this->event(['event_type' => 'clock_out', 'occurred_at_utc' => '2026-11-02 07:00:00.000001', 'created_at' => self::LATER]);
        $this->refused(4025, fn () => $this->update($session, ['status' => 'completed', 'end_event_id' => $end, 'end_event_type' => 'clock_out',
            'original_end_at_utc' => '2026-11-02 07:00:00.000001', 'version' => 2]));
        $anchor = $this->anchor((int) $this->database->table('attendance_sessions')->where('id', $session)->value('start_event_id'));
        $this->refused(4025, fn () => $this->adjustment($anchor, ['set_start_at_utc' => null, 'set_work_date' => null, 'set_end_at_utc' => '2026-11-02 07:00:00.000001',
            'before_status' => 'completed', 'before_end_at_utc' => self::OUT, 'after_status' => 'completed', 'after_start_at_utc' => self::IN,
            'after_end_at_utc' => '2026-11-02 07:00:00.000001']));
        $this->refused(4025, fn () => $this->adjustment($anchor, ['reason' => '   ']));
        $this->refused(4025, fn () => $this->adjustment($anchor, ['eligible_attestation' => 1]));
        $this->refused(4025, fn () => $this->adjustment($anchor, ['set_start_at_utc' => null, 'set_work_date' => null]));
        $this->refused(4025, fn () => $this->adjustment($anchor, ['before_version' => null]));
        $this->adjustment($anchor);
        $this->refused(4025, fn () => $this->adjustment($anchor, ['sequence' => 2, 'previous_sequence' => null]));
    }

    public function test_an_hr_session_without_clock_in_needs_its_add_session_origin_and_a_gapless_sequence(): void
    {
        $orphan = ['start_event_id' => null, 'opened_at_utc' => '2026-10-31 07:00:00', 'work_date' => '2026-10-31', 'status' => 'open'];
        $this->refused(4025, fn () => $this->database->table('attendance_sessions')->insert($this->sessionRow(0, $orphan)));
        $anchor = (int) $this->database->table('attendance_session_anchors')->insertGetId(['user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
            'work_date' => '2026-10-31', 'session_type' => 'regular', 'origin' => 'hr', 'created_at' => self::LATER]);
        $this->refused(1452, fn () => $this->adjustment($anchor, ['anchor_origin' => 'hr', 'sequence' => 2, 'previous_sequence' => 1]));
        $this->refused(4025, fn () => $this->adjustment($anchor, ['anchor_origin' => 'hr']));
        $added = ['anchor_origin' => 'hr', 'kind' => 'add_session', 'set_start_at_utc' => '2026-10-31 07:00:00', 'set_work_date' => '2026-10-31',
            'eligible_attestation' => 1, 'before_status' => null, 'before_version' => null, 'before_work_date' => null, 'before_start_at_utc' => null,
            'after_status' => 'open', 'after_version' => 1, 'after_work_date' => '2026-10-31', 'after_start_at_utc' => '2026-10-31 07:00:00'];
        $this->refused(4025, fn () => $this->adjustment($anchor, ['eligible_attestation' => null] + $added));
        $origin = $this->adjustment($anchor, $added);
        $later = $this->adjustment($anchor, ['anchor_origin' => 'hr', 'sequence' => 2, 'previous_sequence' => 1, 'set_start_at_utc' => '2026-10-31 07:00:00',
            'set_work_date' => '2026-10-31', 'before_start_at_utc' => '2026-10-31 06:00:00', 'before_work_date' => '2026-10-31', 'after_work_date' => '2026-10-31',
            'after_start_at_utc' => '2026-10-31 07:00:00']);
        $hr = ['anchor_id' => $anchor, 'anchor_origin' => 'hr', 'origin_kind' => 'add_session', 'work_date' => '2026-10-31', 'created_at' => self::LATER, 'updated_at' => self::LATER];
        $this->refused(1452, fn () => $this->database->table('attendance_sessions')->insert($this->sessionRow(0, ['origin_adjustment_id' => $later] + $hr + $orphan)));
        $this->refused(1452, fn () => $this->database->table('attendance_sessions')->insert($this->sessionRow(0, ['origin_adjustment_id' => $origin, 'opened_at_utc' => '2026-10-31 07:00:01'] + $hr + $orphan)));
        $this->refused(4025, fn () => $this->database->table('attendance_sessions')->insert($this->sessionRow(0, ['origin_adjustment_id' => $origin, 'start_event_id' => $this->event()] + $hr + $orphan)));
        $this->database->table('attendance_sessions')->insert($this->sessionRow(0, ['origin_adjustment_id' => $origin] + $hr + $orphan));
        $this->assertSame(1, $this->database->table('attendance_sessions')->whereNull('start_event_id')->where('status', 'open')->count());
        $this->refused(1451, fn () => $this->database->table('attendance_adjustments')->where('id', $origin)->delete());
    }

    public function test_populated_hr_history_refuses_rollback_before_any_ddl(): void
    {
        $start = $this->event();
        $this->insertSession($start);
        $this->adjustment($this->anchor($start));
        $before = $this->schema();
        try {
            $this->migration66()->down();
            $this->fail('Rollback must preserve HR adjustment history.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing rollback of attendance HR adjustment history.', $error->getMessage());
        }
        $this->assertSame($before, $this->schema());
        $this->assertSame([1, 1], [$this->database->table('attendance_adjustments')->count(), $this->database->table('attendance_session_anchors')->count()]);
    }

    public function test_untouched_history_survives_rollback_to_the_exact_65_contract_and_recreation(): void
    {
        $completed = $this->insertSession($this->event());
        $end = $this->event(['event_type' => 'clock_out', 'occurred_at_utc' => self::OUT, 'created_at' => self::OUT]);
        $this->update($completed, ['status' => 'completed', 'end_event_id' => $end, 'end_event_type' => 'clock_out', 'original_end_at_utc' => self::OUT, 'version' => 2]);
        $kept = fn (): array => $this->database->table('attendance_sessions')->orderBy('id')->get(['id', 'status', 'start_event_id', 'end_event_id', 'opened_at_utc', 'version'])
            ->map(fn (object $row): array => (array) $row)->all();
        $rows = $kept();

        $this->migration66()->down();
        $this->assertSame($rows, $kept());
        $restored = $this->schema();
        $this->assertFalse(Schema::connection('mariadb')->hasTable('attendance_session_anchors'));

        // Preflight before DDL: a 65 closure that is not exactly its start plus 24 hours is refused, not rewritten.
        $legacy = $this->insertSession($this->event(['occurred_at_utc' => '2026-11-01 16:00:00', 'created_at' => '2026-11-01 16:00:00']),
            ['opened_at_utc' => '2026-11-01 16:00:00', 'created_at' => '2026-11-01 16:00:00', 'updated_at' => '2026-11-01 16:00:00']);
        $auto = $this->event(['event_type' => 'clock_out', 'source' => 'server_auto', 'command_attempt_id' => null, 'occurred_at_utc' => '2026-11-02 16:00:00', 'created_at' => '2026-11-02 16:05:00']);
        $this->update($legacy, ['status' => 'pending_review', 'end_event_id' => $auto, 'end_event_type' => 'clock_out', 'auto_closed_at_utc' => '2026-11-02 16:05:00',
            'version' => 2, 'updated_at' => '2026-11-02 16:05:00']);
        try {
            $this->migration66()->up();
            $this->fail('The extension must refuse an inexact legacy closure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Refusing attendance HR adjustments migration: existing sessions do not satisfy the extended contract.', $error->getMessage());
        }
        $this->assertSame($restored, $this->schema());
        $this->update($legacy, ['auto_closed_at_utc' => '2026-11-02 16:00:00', 'updated_at' => '2026-11-02 16:05:00']);

        // The restored schema equals a fresh 65.
        $history = $this->database->table('attendance_sessions')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $events = $this->database->table('attendance_events')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $this->database->table('attendance_sessions')->delete();
        $this->database->table('attendance_events')->delete();
        $migration65 = require database_path('migrations/2026_11_01_000065_create_attendance_tables.php');
        $migration65->down();
        $migration65->up();
        $this->assertSame($restored, $this->schema());
        $this->database->table('attendance_events')->insert($events);
        $this->database->table('attendance_sessions')->insert(array_map(fn (array $row): array => array_diff_key($row, ['open_user_id' => true]), $history));

        $this->migration66()->up();
        $this->assertSame($rows, array_slice($kept(), 0, 1));
        $effective = $this->database->table('attendance_sessions')->orderBy('id')->get(['original_end_at_utc', 'effective_start_at_utc', 'effective_end_at_utc', 'effective_work_date']);
        $this->assertSame([[self::OUT, self::IN, self::OUT, self::DAY], ['2026-11-02 16:00:00.000000', '2026-11-01 16:00:00.000000', '2026-11-02 16:00:00.000000', self::DAY]],
            $effective->map(fn (object $row): array => array_values((array) $row))->all());
    }

    /** Columns, indexes, keys and checks of the two 65 tables, compared exactly. */
    private function schema(): array
    {
        $tables = "TABLE_NAME IN ('attendance_events', 'attendance_sessions', 'attendance_session_anchors', 'attendance_adjustments', 'attendance_hr_locks')";
        $rows = fn (string $sql): array => array_map(fn (object $row): array => (array) $row, $this->database->select($sql));

        return [
            $rows("SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, GENERATION_EXPRESSION, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, ORDINAL_POSITION"),
            $rows("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX"),
            $rows("SELECT TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = 'crm_ci_test' AND $tables AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION"),
            $rows("SELECT TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = 'crm_ci_test' AND $tables ORDER BY TABLE_NAME, CONSTRAINT_NAME"),
        ];
    }

    private function migration66(): object
    {
        return require database_path('migrations/2026_11_01_000066_add_attendance_hr_adjustments.php');
    }

    /** A failed rollback test must not leave later tests on the 65 schema. */
    private function restore66(): void
    {
        if (! Schema::connection('mariadb')->hasTable('attendance_sessions')) {
            (require database_path('migrations/2026_11_01_000065_create_attendance_tables.php'))->up();
        }
        $this->database->table('attendance_sessions')->delete();
        $this->database->table('attendance_events')->delete();
        $this->migration66()->up();
    }

    private function event(array $changes = []): int
    {
        if (! array_key_exists('command_attempt_id', $changes)) {
            $changes['command_attempt_id'] = $this->attempt('attendance.clock_in', 'self');
        }

        return (int) $this->database->table('attendance_events')->insertGetId(array_replace(['user_id' => $this->staff['id'], 'department_id' => $this->staff['department'],
            'work_date' => self::DAY, 'session_type' => 'regular', 'event_type' => 'clock_in', 'occurred_at_utc' => self::IN, 'source' => 'employee', 'created_at' => self::IN], $changes));
    }

    private function insertSession(int $start, array $changes = []): int
    {
        return (int) $this->database->table('attendance_sessions')->insertGetId($this->sessionRow($start, $changes));
    }

    private function sessionRow(int $start, array $changes): array
    {
        return array_replace(['user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'work_date' => self::DAY, 'session_type' => 'regular',
            'status' => 'open', 'start_event_id' => $start, 'start_event_type' => 'clock_in', 'opened_at_utc' => self::IN, 'version' => 1,
            'created_at' => self::IN, 'updated_at' => self::IN], $changes);
    }

    private function update(int $session, array $changes): void
    {
        $this->database->table('attendance_sessions')->where('id', $session)->update($changes + ['updated_at' => self::LATER]);
    }

    private function anchor(int $start, array $changes = []): int
    {
        $event = $this->database->table('attendance_events')->where('id', $start)->first();

        return (int) $this->database->table('attendance_session_anchors')->insertGetId(array_replace(['user_id' => $event->user_id, 'department_id' => $event->department_id,
            'work_date' => $event->work_date, 'session_type' => $event->session_type, 'origin' => 'employee', 'original_start_event_id' => $start,
            'original_start_event_type' => 'clock_in', 'original_opened_at_utc' => $event->occurred_at_utc, 'created_at' => self::LATER], $changes));
    }

    /** By default the first correction of an open employee session's start to 06:30 UTC. */
    private function adjustment(int $anchor, array $changes = []): int
    {
        return (int) $this->database->table('attendance_adjustments')->insertGetId(array_replace(['anchor_id' => $anchor, 'user_id' => $this->staff['id'],
            'department_id' => $this->staff['department'], 'session_type' => 'regular', 'anchor_origin' => 'employee', 'sequence' => 1, 'previous_sequence' => null,
            'kind' => 'correct_time', 'set_start_at_utc' => '2026-11-01 06:30:00', 'set_work_date' => self::DAY, 'set_end_at_utc' => null, 'eligible_attestation' => null,
            'reason' => 'تصحيح وقت الدخول', 'before_status' => 'open', 'before_version' => 1, 'before_work_date' => self::DAY, 'before_start_at_utc' => self::IN,
            'before_end_at_utc' => null, 'after_status' => 'open', 'after_version' => 2, 'after_work_date' => self::DAY, 'after_start_at_utc' => '2026-11-01 06:30:00',
            'after_end_at_utc' => null, 'actor_user_id' => $this->staff['id'],
            'actor_role_id' => (int) $this->database->table('users')->where('id', $this->staff['id'])->value('current_role_id'),
            'actor_department_id' => $this->staff['department'], 'command_attempt_id' => $this->attempt('attendance.correct_time', 'hr'), 'created_at' => self::LATER], $changes));
    }

    private function attempt(string $command, string $scope): int
    {
        return (int) $this->database->table('command_attempts')->insertGetId(['actor_user_id' => $this->staff['id'], 'command_type' => $command, 'scope_key' => $scope,
            'idempotency_key' => bin2hex(random_bytes(16)), 'payload_hash' => str_repeat('0', 64), 'state' => 'processing', 'created_at' => self::IN]);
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
            $this->fail('The attendance HR invariant must also hold below the service boundary.');
        } catch (QueryException $error) {
            $this->assertSame($code, (int) $error->errorInfo[1]);
        }
    }
}
