<?php

namespace Tests\Feature;

use App\Attendance\AttendanceReads;
use App\Attendance\AttendanceReminders;
use App\Attendance\LeaveRequests;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AttendanceTestCase;

/**
 * EMP-LEAVE over real accounts, sessions and MariaDB with synthetic data (D-056, D-069, D-085, D-110): an Employee's own
 * requests with the 24-hour lead time and the no-overlap rule, the head's decision for their department only, HR's final
 * decision only after the head, the Owner's exceptional final decision with a reason, audit rows for each step, and the
 * approved-leave effects on reminders and day reads that exist only while the feature is on, never erasing recorded hours.
 */
class EmployeeLeaveTest extends AttendanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, $this->database->table('employee_leave_requests')->count());
        config()->set('employee_leave.enabled', true);
        $this->recorder();
        $this->member('head', 'department_head', $this->staff['department']);
        $this->member('colleague', 'employee', $this->staff['department']);
        $this->member('hr', 'hr', $this->department('HR'));
        $this->member('other_head', 'department_head', $other = $this->department('OTHER'));
        $this->member('other', 'employee', $other);
        $this->moveTo('2026-12-01 08:00:00');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            while ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $this->database->table('employee_leave_requests')->delete();
            $this->database->table('command_attempts')->where('command_type', 'leave.submit')->delete();
        }
        parent::tearDown();
    }

    public function test_an_employee_submits_with_lead_time_without_overlap_and_a_replay_is_one_request(): void
    {
        $leave = app(LeaveRequests::class);
        // 2026-12-02 starts at 06:00 Damascus, 22 hours away.
        $this->invalid('start_work_date', fn () => $this->submit('2026-12-02', '2026-12-02'));
        $this->invalid('end_work_date', fn () => $this->submit('2026-12-05', '2026-12-03'));
        $this->invalid('reason', fn () => $this->submit('2026-12-03', '2026-12-03', 'staff', " \t "));

        $id = $this->submit('2026-12-03', '2026-12-05', 'staff', 'سفر عائلي', $key = $this->key());
        $this->assertSame($id, $this->submit('2026-12-03', '2026-12-05', 'staff', 'سفر عائلي', $key));
        $this->invalid('form', fn () => $this->submit('2026-12-03', '2026-12-06', 'staff', 'سفر عائلي', $key));
        $this->assertSame(1, $this->database->table('employee_leave_requests')->count());
        $row = $this->database->table('employee_leave_requests')->where('id', $id)->sole();
        $this->assertSame(['pending_head', $this->staff['department'], $this->staff['id'], 'سفر عائلي'],
            [$row->status, (int) $row->department_id, (int) $row->user_id, $row->reason]);
        $this->assertSame(1, $this->audits('attendance.leave_submitted', $id));

        // No second pending or approved request may share a work date; the next day is free.
        $this->invalid('start_work_date', fn () => $this->submit('2026-12-05', '2026-12-07'));
        $this->submit('2026-12-06', '2026-12-06');
        // Another person's days are their own.
        $this->submit('2026-12-03', '2026-12-05', 'colleague');

        // Only an Employee submits.
        foreach (['head', 'hr'] as $actor) {
            $this->assertForbidden(fn () => $leave->submit($this->actors[$actor]['session'], $this->key(),
                ['start_work_date' => '2026-12-10', 'end_work_date' => '2026-12-10', 'reason' => 'محاولة']));
        }

        // Own history only.
        $mine = $leave->index('staff', $this->actors['staff']['session'], 'all', 1);
        $this->assertTrue($mine['canSubmit']);
        $this->assertSame('2026-12-03', $mine['earliestStart']);
        $this->assertSame([$this->staff['id']], $mine['items']->getCollection()->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all());
        $this->assertSame(0, $leave->index('staff', $this->actors['other_head']['session'], 'all', 1)['items']->total());
        $this->assertSame(3, $leave->index('staff', $this->actors['head']['session'], 'waiting', 1)['items']->total());
    }

    public function test_the_head_forwards_or_rejects_and_hr_decides_only_after_the_head(): void
    {
        $leave = app(LeaveRequests::class);
        $id = $this->submit('2026-12-03', '2026-12-04');

        $this->assertNotFound(fn () => $this->decide('other_head', $id, 'approve'));
        $this->assertForbidden(fn () => $this->decide('staff', $id, 'approve'));
        $this->assertSame('already', $this->decide('hr', $id, 'approve'));
        $this->assertSame('pending_head', $this->leaveStatus($id));
        $this->invalid('reason', fn () => $this->decide('head', $id, 'reject'));

        $this->assertSame('forwarded', $this->decide('head', $id, 'approve'));
        $this->assertSame('pending_hr', $this->leaveStatus($id));
        $this->assertSame('already', $this->decide('head', $id, 'reject', 'متأخر'));
        $this->invalid('reason', fn () => $this->decide('hr', $id, 'reject'));
        $this->assertSame(1, $leave->index('staff', $this->actors['hr']['session'], 'waiting', 1)['items']->total());
        $this->assertSame('approved', $this->decide('hr', $id, 'approve'));
        $row = $this->database->table('employee_leave_requests')->where('id', $id)->sole();
        $this->assertSame(['approved', 'approved', $this->actors['head']['id'], 'approved', $this->actors['hr']['id'], null],
            [$row->status, $row->head_decision, (int) $row->head_user_id, $row->hr_decision, (int) $row->hr_user_id, $row->owner_decision]);
        $this->assertSame(1, $this->audits('attendance.leave_head_approved', $id));
        $this->assertSame(1, $this->audits('attendance.leave_hr_approved', $id));

        // A head's rejection closes the request with its reason and frees its days; an HR rejection keeps its reason too.
        $rejected = $this->submit('2026-12-10', '2026-12-10');
        $this->assertSame('rejected', $this->decide('head', $rejected, 'reject', 'ضغط عمل في القسم'));
        $this->assertSame(['rejected', 'ضغط عمل في القسم'], array_values((array) $this->database->table('employee_leave_requests')->where('id', $rejected)->first(['status', 'head_reason'])));
        $this->assertSame('ضغط عمل في القسم', $this->database->table('audit_events')->where('event_type', 'attendance.leave_head_rejected')->where('subject_id', $rejected)->value('reason'));
        $again = $this->submit('2026-12-10', '2026-12-10');
        $this->decide('head', $again, 'approve');
        $this->assertSame('rejected', $this->decide('hr', $again, 'reject', 'رصيد التغطية غير كاف'));
        $shown = $leave->index('staff', $this->actors['staff']['session'], 'all', 1)['items']->getCollection()->firstWhere('id', $again);
        $this->assertSame('رصيد التغطية غير كاف', $shown->hr_reason, 'The employee sees the refusal reason.');
    }

    public function test_the_owner_sees_everything_and_decides_finally_at_either_pending_stage_only_with_a_reason(): void
    {
        $leave = app(LeaveRequests::class);
        $first = $this->submit('2026-12-03', '2026-12-03');
        $second = $this->submit('2026-12-04', '2026-12-04', 'other');
        $this->decide('other_head', $second, 'approve');

        $this->assertSame(2, $leave->index('owner', $this->session, 'waiting', 1)['items']->total());
        $this->invalid('reason', fn () => $leave->decide('owner', $this->session, $first, ['decision' => 'approve']));
        $this->assertSame('rejected', $leave->decide('owner', $this->session, $first, ['decision' => 'reject', 'reason' => 'تعارض مع موعد سفر الإدارة']));
        $this->assertSame('approved', $leave->decide('owner', $this->session, $second, ['decision' => 'approve', 'reason' => 'ظرف عائلي طارئ موثق']));
        $this->assertSame('already', $leave->decide('owner', $this->session, $second, ['decision' => 'reject', 'reason' => 'تراجع']));
        $row = $this->database->table('employee_leave_requests')->where('id', $second)->sole();
        $this->assertSame(['approved', 'approved', 'approved', null], [$row->status, $row->head_decision, $row->owner_decision, $row->hr_decision]);
        $audit = $this->database->table('audit_events')->where('event_type', 'attendance.leave_owner_approved')->where('subject_id', $second)->sole();
        $this->assertSame(['ظرف عائلي طارئ موثق', ['status' => 'pending_hr'], ['status' => 'approved']],
            [$audit->reason, json_decode($audit->before_json, true), json_decode($audit->after_json, true)]);
        // HR can no longer decide what the Owner decided.
        $this->assertSame('already', $this->decide('hr', $second, 'reject', 'متأخر'));
    }

    public function test_approved_leave_suppresses_reminders_and_the_day_requirement_only_while_enabled_and_keeps_recorded_hours(): void
    {
        $id = $this->submit('2026-12-03', '2026-12-04');
        $this->decide('head', $id, 'approve');
        $this->decide('hr', $id, 'approve');
        // Pending requests have no effect: the colleague's pending leave on 2026-12-04 still gets a reminder.
        $this->submit('2026-12-04', '2026-12-04', 'colleague');

        $this->moveTo('2026-12-03 09:00:00');
        $started = $this->clockIn();
        $this->moveTo('2026-12-03 10:00:00');
        $this->clockOut($started);

        $this->moveTo('2026-12-04 12:30:00');
        app(AttendanceReminders::class)->deliverDue();
        $reminded = $this->database->table('attendance_missing_checkin_alerts')->where('work_date', '2026-12-04')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
        $this->assertNotContains($this->staff['id'], $reminded);
        $this->assertContains($this->actors['colleague']['id'], $reminded);
        $this->assertContains($this->actors['other']['id'], $reminded);
        // D-110: off, leave affects nothing, so the same day's reminder now goes out.
        config()->set('employee_leave.enabled', false);
        $this->tick(60);
        app(AttendanceReminders::class)->deliverDue();
        $this->assertSame(1, $this->database->table('attendance_missing_checkin_alerts')->where('work_date', '2026-12-04')->where('user_id', $this->staff['id'])->count());

        $this->moveTo('2026-12-05 07:00:00');
        $read = fn (): array => app(AttendanceReads::class)->day($this->actors['staff']['session'], ['work_date' => '2026-12-03']);
        $off = $read();
        $this->assertSame([false, 28800, 3600, 25200, 'deficit'], [$off['day_on_leave'], $off['required_regular_seconds'], $off['regular_seconds'], $off['regular_deficit_seconds'], $off['status']]);
        config()->set('employee_leave.enabled', true);
        $on = $read();
        $this->assertSame([true, false, 0, 3600, 0, 'exempt'], [$on['day_on_leave'], $on['day_exempt'], $on['required_regular_seconds'], $on['regular_seconds'],
            $on['regular_deficit_seconds'], $on['status']]);
        $this->assertCount(1, $on['sessions'], 'Recorded work on a leave day is never erased.');
        // A head's department view of someone's day stays partial (D-085), so it asserts no leave either way.
        $this->assertNull(app(AttendanceReads::class)->day($this->actors['head']['session'], ['work_date' => '2026-12-03', 'user_id' => $this->staff['id']])['day_on_leave']);
    }

    public function test_disabled_every_entry_point_is_not_found_even_with_approved_rows(): void
    {
        $id = $this->submit('2026-12-03', '2026-12-03');
        $this->decide('head', $id, 'approve');
        $this->decide('hr', $id, 'approve');
        config()->set('employee_leave.enabled', false);
        $leave = app(LeaveRequests::class);
        $this->assertNotFound(fn () => $leave->index('staff', $this->actors['staff']['session'], 'all', 1));
        $this->assertNotFound(fn () => $this->submit('2026-12-08', '2026-12-08'));
        $this->assertNotFound(fn () => $leave->decide('owner', $this->session, $id, ['decision' => 'reject', 'reason' => 'x']));
        $this->assertFalse(LeaveRequests::covers($this->staff['id'], '2026-12-03'));
        $this->assertSame('approved', $this->leaveStatus($id), 'Disabling hides the feature; it never changes the rows.');
    }

    public function test_the_doam_page_offers_the_request_only_while_enabled_and_the_form_posts_one_request(): void
    {
        // The file session expiry uses the real file modification time.
        $this->clock(time());
        $workDate = Date::now('Asia/Damascus')->addDays(2)->toDateString();

        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));

        $this->httpRequest('/staff/attendance?lang=ar')->assertOk()->assertSee(__('attendance_leave.submit_entry', [], 'ar'))
            ->assertSee(route('staff.attendance.leave.index', ['lang' => 'ar']), false);
        $page = $this->httpRequest('/staff/attendance/leave?lang=ar')->assertOk()->assertSee('name="start_work_date"', false);
        $this->assertSame(1, preg_match('/name="idempotency_key" value="([A-Za-z0-9-]{16,64})"/', $page->getContent(), $match));
        $this->httpRequest('/staff/attendance/leave', ['lang' => 'ar', 'idempotency_key' => $match[1], 'start_work_date' => $workDate,
            'end_work_date' => $workDate, 'reason' => 'موعد طبي'])->assertStatus(303)->assertSessionHasNoErrors();
        $this->httpRequest('/staff/attendance/leave', ['lang' => 'ar', 'idempotency_key' => $match[1], 'start_work_date' => $workDate,
            'end_work_date' => $workDate, 'reason' => 'موعد طبي'])->assertStatus(303)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->database->table('employee_leave_requests')->where('user_id', $this->staff['id'])->count());
        $this->httpRequest('/staff/attendance/leave/'.$this->database->table('employee_leave_requests')->value('id').'/decide', ['lang' => 'ar', 'decision' => 'approve'])
            ->assertForbidden();

        config()->set('employee_leave.enabled', false);
        $this->httpRequest('/staff/attendance?lang=ar')->assertOk()->assertDontSee('data-attendance-leave', false)->assertDontSee('/attendance/leave', false);
        $this->httpRequest('/staff/attendance/leave?lang=ar')->assertNotFound();
    }

    private function submit(string $start, string $end, string $actor = 'staff', string $reason = 'ظرف شخصي', ?string $key = null): int
    {
        return app(LeaveRequests::class)->submit($this->actors[$actor]['session'], $key ?? $this->key(),
            ['start_work_date' => $start, 'end_work_date' => $end, 'reason' => $reason]);
    }

    private function decide(string $actor, int $id, string $decision, ?string $reason = null): string
    {
        return app(LeaveRequests::class)->decide('staff', $this->actors[$actor]['session'], $id, ['decision' => $decision] + ($reason === null ? [] : ['reason' => $reason]));
    }

    private function leaveStatus(int $id): string
    {
        return $this->database->table('employee_leave_requests')->where('id', $id)->value('status');
    }

    private function audits(string $type, int $id): int
    {
        return $this->database->table('audit_events')->where('event_type', $type)->where('subject_type', 'employee_leave_request')->where('subject_id', $id)->count();
    }

    private function invalid(string $field, callable $action): void
    {
        try {
            $action();
            $this->fail('The leave command must be refused.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
        }
    }

    private function assertForbidden(callable $action): void
    {
        try {
            $action();
            $this->fail('The leave command must be forbidden.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertNotFound(callable $action): void
    {
        try {
            $action();
            $this->fail('The leave request must not be found.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }
    }
}
