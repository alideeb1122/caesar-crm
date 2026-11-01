<?php

namespace Tests\Feature;

use App\Attendance\AttendanceClock;
use App\Attendance\AttendanceCorrections;
use App\Attendance\AttendanceReads;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\AttendanceTestCase;

/** Real MariaDB/auth/service regressions for D273–277; no synthetic employee movements for HR-created periods. */
class AttendanceCorrectionsTest extends AttendanceTestCase
{
    private function prepareHr(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-01 10:00:00');
    }

    private function correct(array $session, array $change, ?string $key = null): array
    {
        return app(AttendanceCorrections::class)->correctTime($this->actors['hr']['session'], $key ?? $this->key(),
            ['session_id' => $session['id'], 'version' => $session['version'], 'reason' => 'تصحيح موثّق بناء على سجل العمل'] + $change);
    }

    private function missing(array $changes = [], ?string $key = null): array
    {
        return app(AttendanceCorrections::class)->addSession($this->actors['hr']['session'], $key ?? $this->key(), $changes + [
            'user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'type' => 'regular',
            'start_at_utc' => $this->utc('2026-10-31 08:00'), 'end_at_utc' => $this->utc('2026-10-31 16:00'),
            'eligible_attestation' => true, 'reason' => 'أقرّ أن الموظف كان مطالباً بالدوام في الفترة والقسم المحددين',
        ]);
    }

    public function test_an_open_start_crosses_the_workday_boundary_without_rewriting_original_movement_or_replay(): void
    {
        $this->recorder();
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-01 06:10');
        $key = $this->key();
        $started = $this->clockIn('regular', 'staff', $key);
        $original = (array) $this->database->table('attendance_events')->where('id', $started['event']['id'])->sole();
        $changed = $this->correct($started['session'], ['start_at_utc' => $this->utc('2026-11-01 05:50')]);
        $row = $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->sole();
        $this->assertSame('2026-10-31', $row->effective_work_date);
        $this->assertSame('2026-11-01', $row->work_date);
        $this->assertSame($this->utc('2026-11-01 06:10'), $row->opened_at_utc);
        $this->assertSame($this->utc('2026-11-01 05:50'), $row->effective_start_at_utc);
        $this->assertSame('open', $changed['session']['status']);
        $this->assertSame($original, (array) $this->database->table('attendance_events')->where('id', $started['event']['id'])->sole());
        $replayed = $this->clockIn('regular', 'staff', $key);
        $this->assertTrue($replayed['replayed']);
        $this->assertSame($started['event'], $replayed['event']);
        $this->assertSame($changed['session'], $replayed['session']);
        $this->tick(60);
        $closed = app(AttendanceClock::class)->clockOut($this->staffSession, $this->key(), [
            'session_id' => $row->id, 'version' => $changed['session']['version'], 'type' => 'regular',
        ]);
        $this->assertSame('completed', $closed['session']['status']);
        $day = app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-31']);
        $this->assertSame(21 * 60, $day['regular_seconds']);
    }

    public function test_correcting_an_open_start_to_overdue_freezes_its_new_closure_basis_and_counts_zero(): void
    {
        $this->prepareHr();
        $started = $this->clockIn();
        $changed = $this->correct($started['session'], ['start_at_utc' => $this->utc('2026-10-31 09:00')]);
        $row = $this->database->table('attendance_sessions')->where('id', $started['session']['id'])->sole();
        $this->assertSame('pending_review', $changed['session']['status']);
        $this->assertSame($this->utc('2026-11-01 09:00'), $row->auto_closed_at_utc);
        $this->assertSame($changed['adjustment']['id'], (int) $row->auto_close_basis_adjustment_id);
        $this->assertSame($this->utc('2026-10-31 09:00'), $row->auto_close_basis_at_utc);
        $this->assertSame($this->utc('2026-11-01 10:00'), $row->opened_at_utc);
        $day = app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-31']);
        $this->assertSame(0, $day['regular_seconds']);
        $this->assertSame(1, $day['pending_review_sessions']);
        $approved = app(AttendanceCorrections::class)->approveAutoClose($this->actors['hr']['session'], $this->key(), [
            'session_id' => $row->id, 'version' => $row->version, 'actual_end_at_utc' => $this->utc('2026-10-31 17:00'),
            'reason' => 'تأكيد وقت الخروج الفعلي بعد المراجعة',
        ]);
        $after = $this->database->table('attendance_sessions')->where('id', $row->id)->sole();
        $this->assertSame('completed', $approved['session']['status']);
        $this->assertSame($row->end_event_id, $after->end_event_id);
        $this->assertSame($row->auto_closed_at_utc, $after->auto_closed_at_utc);
        $this->assertSame($row->auto_close_basis_at_utc, $after->auto_close_basis_at_utc);
        $this->assertSame(8 * 3600, app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-31'])['regular_seconds']);
    }

    public function test_missing_period_requires_the_explicit_attestation_and_creates_no_employee_event(): void
    {
        $this->prepareHr();
        foreach ([false, 1, 'true', null] as $invalid) {
            $this->refused('attestation_required', fn () => $this->missing(['eligible_attestation' => $invalid]));
        }
        $this->assertSame(0, $this->database->table('attendance_sessions')->count());
        $added = $this->missing();
        $row = $this->database->table('attendance_sessions')->where('id', $added['session']['id'])->sole();
        $this->assertNull($row->start_event_id);
        $this->assertNull($row->end_event_id);
        $this->assertSame('hr', $row->anchor_origin);
        $this->assertSame($added['adjustment']['id'], (int) $row->origin_adjustment_id);
        $this->assertSame(0, $this->database->table('attendance_events')->count());
        $journal = $this->database->table('attendance_adjustments')->sole();
        $this->assertSame(1, (int) $journal->eligible_attestation);
        $this->assertSame($this->actors['hr']['id'], (int) $journal->actor_user_id);
        $this->assertNull($journal->before_status);
        $this->assertSame(8 * 3600, app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-31'])['regular_seconds']);
        $this->assertNull(app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-30'])['required_regular_seconds']);
    }

    public function test_a_documented_historical_period_is_not_rejected_merely_because_the_current_role_is_hr(): void
    {
        $this->prepareHr();
        $this->missing(['user_id' => $this->actors['hr']['id'], 'department_id' => $this->staff['department']]);
        $row = $this->database->table('attendance_sessions')->sole();
        $this->assertSame($this->actors['hr']['id'], (int) $row->user_id);
        $this->assertSame($this->staff['department'], (int) $row->department_id);
        $this->forbidden(fn () => $this->clockIn('regular', 'hr'));
    }

    public function test_overlap_and_the_final_24_hour_cap_leave_no_partial_adjustment(): void
    {
        $this->prepareHr();
        $added = $this->missing();
        $this->refused('overlap', fn () => $this->missing(['start_at_utc' => $this->utc('2026-10-31 15:00')]));
        $this->refused('duration_invalid', fn () => $this->correct($added['session'], ['end_at_utc' => $this->utc('2026-11-01 08:00:01')]));
        $this->assertSame(1, $this->database->table('attendance_adjustments')->count());
        $this->assertSame(1, $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->count());
        $atLimit = $this->correct($added['session'], ['end_at_utc' => $this->utc('2026-11-01 08:00')]);
        $this->assertSame('completed', $atLimit['session']['status']);
        $this->assertSame(86400, app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-31'])['regular_seconds']);
    }

    public function test_voiding_the_regular_session_does_not_delete_or_retype_existing_overtime(): void
    {
        $this->prepareHr();
        $regular = $this->missing();
        $overtime = $this->missing(['type' => 'overtime', 'start_at_utc' => $this->utc('2026-10-31 16:00'), 'end_at_utc' => $this->utc('2026-10-31 17:00')]);
        $before = (array) $this->database->table('attendance_sessions')->where('id', $overtime['session']['id'])->sole();
        app(AttendanceCorrections::class)->voidSession($this->actors['hr']['session'], $this->key(), [
            'session_id' => $regular['session']['id'], 'version' => $regular['session']['version'], 'reason' => 'إلغاء احتساب الأساسي مع حفظ الإضافي وتاريخه',
        ]);
        $this->assertSame($before, (array) $this->database->table('attendance_sessions')->where('id', $overtime['session']['id'])->sole());
        $day = app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-31']);
        $this->assertSame(0, $day['regular_seconds']);
        $this->assertSame(3600, $day['overtime_seconds']);
        $this->refused('overtime_requires_regular', fn () => $this->missing(['type' => 'overtime',
            'start_at_utc' => $this->utc('2026-10-31 17:00'), 'end_at_utc' => $this->utc('2026-10-31 18:00')]));
    }

    public function test_hr_replays_the_same_adjustment_but_cannot_reuse_its_key_with_different_content(): void
    {
        $this->prepareHr();
        $key = $this->key();
        $added = $this->missing([], $key);
        $this->correct($added['session'], ['start_at_utc' => $this->utc('2026-10-31 07:50')]);
        $replayed = $this->missing([], $key);
        $this->assertTrue($replayed['replayed']);
        $this->assertSame($added['adjustment'], $replayed['adjustment']);
        $this->assertSame(2, $replayed['session']['version']);
        $this->refused('idempotency_conflict', fn () => $this->missing(['reason' => 'محتوى مختلف'], $key));
        $lookup = app(AttendanceCorrections::class)->attempt($this->actors['hr']['session'], 'add_session', $key);
        $this->assertSame($replayed, $lookup);
        $this->assertSame(2, $this->database->table('attendance_adjustments')->count());
    }

    public function test_only_hr_can_correct_and_a_stale_version_never_rewrites_the_current_state(): void
    {
        $this->prepareHr();
        $started = $this->clockIn();
        $intent = ['session_id' => $started['session']['id'], 'version' => 1, 'start_at_utc' => $this->utc('2026-11-01 09:50'), 'reason' => 'سبب موثّق'];
        $this->forbidden(fn () => app(AttendanceCorrections::class)->correctTime($this->staffSession, $this->key(), $intent));
        $this->member('head', 'department_head', $this->staff['department']);
        $this->forbidden(fn () => app(AttendanceCorrections::class)->correctTime($this->actors['head']['session'], $this->key(), $intent));
        try {
            app(AttendanceCorrections::class)->correctTime($this->session, $this->key(), $intent);
            $this->fail('The real Owner login cannot be used as an HR login.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('login', $error->errors());
        }
        $this->correct($started['session'], ['start_at_utc' => $intent['start_at_utc']]);
        $this->refused('session_stale', fn () => $this->correct($started['session'], ['start_at_utc' => $this->utc('2026-11-01 09:40')]));
        $this->assertSame(1, $this->database->table('attendance_adjustments')->count());
    }

    public function test_hr_adds_a_forgotten_exit_without_fabricating_an_employee_movement_and_replays_it(): void
    {
        $this->prepareHr();
        $started = $this->clockIn();
        $this->tick(600);
        $key = $this->key();
        $input = ['session_id' => $started['session']['id'], 'version' => 1, 'end_at_utc' => $this->utc('2026-11-01 10:05'), 'reason' => 'خروج منسي ومثبت'];
        $hr = app(AttendanceCorrections::class);
        $added = $hr->addExit($this->actors['hr']['session'], $key, $input);
        $this->assertSame('completed', $added['session']['status']);
        $this->assertSame($added['adjustment'], $hr->addExit($this->actors['hr']['session'], $key, $input)['adjustment']);
        $this->assertSame(1, $this->database->table('attendance_events')->count(), 'only the real original clock in exists');
        $row = $this->database->table('attendance_sessions')->sole();
        $this->assertNull($row->end_event_id);
        $this->assertSame($added['adjustment']['id'], (int) $row->end_adjustment_id);
        $this->assertSame(300, app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-11-01'])['regular_seconds']);
    }

    public function test_a_missing_open_period_is_immediately_closed_for_review_when_already_due(): void
    {
        $this->prepareHr();
        $added = app(AttendanceCorrections::class)->addSession($this->actors['hr']['session'], $this->key(), [
            'user_id' => $this->staff['id'], 'department_id' => $this->staff['department'], 'type' => 'regular',
            'start_at_utc' => $this->utc('2026-10-31 08:00'), 'eligible_attestation' => true,
            'reason' => 'إقرار بالفترة المنسية المفتوحة دون وقت خروج مثبت',
        ]);
        $this->assertSame('pending_review', $added['session']['status']);
        $row = $this->database->table('attendance_sessions')->sole();
        $this->assertNull($row->start_event_id);
        $this->assertSame($this->utc('2026-11-01 08:00'), $row->auto_closed_at_utc);
        $auto = $this->database->table('attendance_events')->sole();
        $this->assertSame('server_auto', $auto->source);
        $this->assertNull($auto->command_attempt_id);
        $this->assertSame(0, app(AttendanceReads::class)->day($this->staffSession, ['work_date' => '2026-10-31'])['regular_seconds']);
    }

    public function test_reverse_boundary_correction_moves_filters_and_later_correction_keeps_the_frozen_closure_basis(): void
    {
        $this->prepareHr();
        $added = $this->missing(['start_at_utc' => $this->utc('2026-10-31 05:50'), 'end_at_utc' => $this->utc('2026-10-31 09:00')]);
        $this->assertSame(1, count(app(AttendanceReads::class)->sessions($this->staffSession, ['from' => '2026-10-30', 'to' => '2026-10-30'])['rows']));
        $this->correct($added['session'], ['start_at_utc' => $this->utc('2026-10-31 06:10')]);
        $this->assertSame([], app(AttendanceReads::class)->sessions($this->staffSession, ['from' => '2026-10-30', 'to' => '2026-10-30'])['rows']);
        $this->assertSame(1, count(app(AttendanceReads::class)->sessions($this->staffSession, ['from' => '2026-10-31', 'to' => '2026-10-31'])['rows']));
        $open = $this->clockIn();
        $first = $this->correct($open['session'], ['start_at_utc' => $this->utc('2026-10-31 09:30')]);
        $before = $this->database->table('attendance_sessions')->where('id', $open['session']['id'])->sole();
        $this->correct($first['session'], ['start_at_utc' => $this->utc('2026-10-31 09:40')]);
        $after = $this->database->table('attendance_sessions')->where('id', $open['session']['id'])->sole();
        $this->assertSame($before->auto_closed_at_utc, $after->auto_closed_at_utc);
        $this->assertSame($before->auto_close_basis_adjustment_id, $after->auto_close_basis_adjustment_id);
        $this->assertSame($before->auto_close_basis_at_utc, $after->auto_close_basis_at_utc);
        $this->assertSame($before->end_event_id, $after->end_event_id);
        $this->assertSame('pending_review', $after->status);
    }

    public function test_auto_close_audit_failure_rolls_back_the_start_correction_and_a_later_refusal_preserves_reconciliation(): void
    {
        $this->prepareHr();
        $started = $this->clockIn();
        $armed = true;
        $this->database->beforeExecuting(function (string $query, array $bindings) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`') && in_array('attendance.auto_closed', $bindings, true)) {
                $armed = false;
                throw new RuntimeException('Injected automatic closure audit failure');
            }
        });
        try {
            $this->correct($started['session'], ['start_at_utc' => $this->utc('2026-10-31 09:00')]);
            $this->fail('The closure and correction must roll back together.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected automatic closure audit failure', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertSame('open', $this->database->table('attendance_sessions')->sole()->status);
        $this->assertSame(0, $this->database->table('attendance_adjustments')->count());
        $this->assertSame(0, $this->database->table('attendance_session_anchors')->count());
        $this->assertSame(1, $this->database->table('attendance_events')->count());
        $this->moveTo('2026-11-02 11:00');
        $this->refused('session_stale', fn () => app(AttendanceCorrections::class)->addExit($this->actors['hr']['session'], $this->key(), [
            'session_id' => $started['session']['id'], 'version' => 1, 'end_at_utc' => $this->utc('2026-11-01 18:00'), 'reason' => 'خروج متأخر بعد استحقاق الإغلاق',
        ]));
        $this->assertSame('pending_review', $this->database->table('attendance_sessions')->sole()->status);
        $this->assertSame(0, $this->database->table('attendance_adjustments')->count());
        $this->assertSame(1, $this->database->table('attendance_events')->where('source', 'server_auto')->count());
    }

    public function test_an_audit_failure_rolls_back_the_anchor_journal_session_and_command_together(): void
    {
        $this->prepareHr();
        $armed = true;
        $this->database->beforeExecuting(function (string $query, array $bindings) use (&$armed): void {
            if ($armed && str_starts_with($query, 'insert into `audit_events`') && in_array('attendance.session_added', $bindings, true)) {
                $armed = false;
                throw new RuntimeException('Injected attendance audit failure');
            }
        });
        try {
            $this->missing();
            $this->fail('The injected audit failure must abort the command.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected attendance audit failure', $error->getMessage());
        }
        $this->assertFalse($armed);
        foreach (['attendance_sessions', 'attendance_session_anchors', 'attendance_adjustments', 'attendance_events'] as $table) {
            $this->assertSame(0, $this->database->table($table)->count(), $table);
        }
        $this->assertSame(0, $this->database->table('command_attempts')->where('command_type', 'like', 'attendance.%')->count());
    }
}
