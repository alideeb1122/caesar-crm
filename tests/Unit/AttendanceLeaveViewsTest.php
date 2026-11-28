<?php

namespace Tests\Unit;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * EMP-LEAVE synthetic Blade rendering inside a bare stub layout: the Employee's form and own history, a decision form only
 * at the viewer's own stage (the Owner's with a required reason), refusal reasons shown to everyone who sees the request,
 * the attendance page's entry card only while the feature is on, and the day screen's approved-leave badge. Scope and
 * authorization are proven on MariaDB in EmployeeLeaveTest.
 */
class AttendanceLeaveViewsTest extends TestCase
{
    private string $stub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stub = sys_get_temp_dir().'/caesar-leave-view-'.bin2hex(random_bytes(4));
        mkdir($this->stub);
        file_put_contents($this->stub.'/layout.blade.php', '@yield(\'content\')');
        View::addNamespace('leavestub', $this->stub);
    }

    protected function tearDown(): void
    {
        @unlink($this->stub.'/layout.blade.php');
        @rmdir($this->stub);
        parent::tearDown();
    }

    private function shell(string $role, string $area = 'staff', string $locale = 'ar'): array
    {
        app()->setLocale($locale);

        return ['shellLayout' => 'leavestub::layout', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'area' => $area,
            'errors' => new ViewErrorBag, 'idempotencyKey' => str_repeat('k', 32), 'earliestStart' => '2026-12-03',
            'viewer' => (object) ['id' => 7, 'role' => $role, 'role_id' => 2, 'department_id' => $role === 'owner' ? null : 9]];
    }

    private function request(array $changes = []): object
    {
        return (object) array_replace(['id' => 41, 'user_id' => 50, 'department_id' => 9, 'start_work_date' => '2026-12-03', 'end_work_date' => '2026-12-05',
            'reason' => 'سفر <b>عائلي</b>', 'status' => 'pending_head', 'submitted_at' => '2026-12-01 05:00:00.000000', 'days' => 3, 'stage' => null,
            'head_decision' => null, 'head_reason' => null, 'head_decided_at' => null, 'head_name_ar' => null, 'head_name_en' => null,
            'hr_decision' => null, 'hr_reason' => null, 'hr_decided_at' => null, 'hr_name_ar' => null, 'hr_name_en' => null,
            'owner_decision' => null, 'owner_reason' => null, 'owner_decided_at' => null, 'owner_name_ar' => null, 'owner_name_en' => null,
            'display_name_ar' => 'موظف', 'display_name_en' => 'Employee', 'account_code' => 'S-000050', 'department_name_ar' => 'الفيزا', 'department_name_en' => 'Visa'], $changes);
    }

    private function page(array $items): LengthAwarePaginator
    {
        return new LengthAwarePaginator($items, count($items), 25, 1, ['path' => '/staff/attendance/leave']);
    }

    public function test_employee_sees_the_form_and_their_history_with_a_refusal_reason_but_no_decision_form(): void
    {
        $html = view('attendance.leave.index', $this->shell('employee') + ['view' => 'all', 'canSubmit' => true, 'items' => $this->page([
            $this->request(['status' => 'rejected', 'head_decision' => 'rejected', 'head_reason' => 'ضغط <i>عمل</i>', 'head_decided_at' => '2026-12-01 06:00:00.000000',
                'head_name_ar' => 'رئيس', 'head_name_en' => 'Head']),
        ])])->render();
        $this->assertStringContainsString('action="'.route('staff.attendance.leave.store').'"', $html);
        $this->assertStringContainsString(e(__('attendance_leave.submit_entry')), $html);
        $this->assertSame(2, substr_count($html, 'min="2026-12-03"'));
        $this->assertStringContainsString('name="idempotency_key" value="'.str_repeat('k', 32).'"', $html);
        $this->assertStringContainsString(e('ضغط <i>عمل</i>'), $html, 'The refusal reason is shown, escaped.');
        $this->assertStringNotContainsString('<b>عائلي</b>', $html);
        $this->assertStringContainsString('data-leave-status="rejected"', $html);
        $this->assertStringNotContainsString('data-leave-decide', $html);
        $this->assertStringNotContainsString(e(__('attendance_leave.employee')), $html, 'An employee list does not repeat their own name.');
    }

    public function test_a_decision_form_appears_only_at_the_viewers_stage_and_the_owners_needs_a_reason(): void
    {
        $data = ['view' => 'waiting', 'canSubmit' => false, 'items' => $this->page([$this->request(['stage' => 'head']), $this->request(['id' => 42, 'status' => 'pending_hr',
            'head_decision' => 'approved', 'head_decided_at' => '2026-12-01 06:00:00.000000', 'head_name_ar' => 'رئيس', 'head_name_en' => 'Head'])])];
        $head = view('attendance.leave.index', $this->shell('department_head') + $data)->render();
        $this->assertSame(1, substr_count($head, 'data-leave-decide="head"'));
        $this->assertStringContainsString('action="'.route('staff.attendance.leave.decide', ['id' => 41]).'"', $head);
        $this->assertStringNotContainsString(route('staff.attendance.leave.decide', ['id' => 42]), $head);
        $this->assertStringContainsString(e(__('attendance_leave.approve_forward')), $head);
        $this->assertStringContainsString('name="view" value="waiting"', $head);
        $this->assertStringNotContainsString('action="'.route('staff.attendance.leave.store').'"', $head, 'Only an Employee submits.');
        $this->assertStringContainsString('S-000050', $head);

        $owner = view('attendance.leave.index', $this->shell('owner', 'owner') + ['view' => 'waiting', 'canSubmit' => false,
            'items' => $this->page([$this->request(['stage' => 'owner'])])])->render();
        $this->assertStringContainsString('action="'.route('owner.attendance.leave.decide', ['id' => 41]).'"', $owner);
        $this->assertStringContainsString(e(__('attendance_leave.owner_note')), $owner);
        $this->assertMatchesRegularExpression('/<textarea[^>]*name="reason"[^>]*required/', $owner);
        $this->assertStringContainsString(e(__('attendance_leave.approve_final')), $owner);

        // A decision refused on validation keeps its error and text under its own request only.
        $errors = (new ViewErrorBag)->put('leave_41', new MessageBag(['reason' => [__('attendance_leave.reason_required')]]));
        session()->flashInput(['decision_id' => '41', 'reason' => 'نص سابق']);
        request()->setLaravelSession(session()->driver());
        $refused = view('attendance.leave.index', ['errors' => $errors] + $this->shell('department_head') + $data)->render();
        $this->assertStringContainsString('id="leave-reason-41-error"', $refused);
        $this->assertStringContainsString('نص سابق', $refused);
    }

    public function test_attendance_page_shows_the_leave_entry_only_while_enabled_and_the_day_marks_approved_leave(): void
    {
        $index = fn (): string => view('attendance.index', $this->shell('employee') + ['routes' => 'staff.attendance.', 'asOwner' => false, 'scope' => 'mine',
            'recorder' => false, 'department' => (object) ['code' => 'VISA', 'status' => 'active'], 'context' => [], 'list' => null, 'listUnavailable' => false,
            'values' => ['from' => '2026-12-01', 'to' => '2026-12-07'], 'filterErrors' => new ViewErrorBag, 'commandErrors' => new MessageBag, 'reference' => null])->render();
        $this->assertStringNotContainsString('data-attendance-leave', $index());
        $this->assertStringNotContainsString('/attendance/leave', $index());
        config()->set('employee_leave.enabled', true);
        $enabled = $index();
        $this->assertStringContainsString('data-attendance-leave', $enabled);
        $this->assertStringContainsString(route('staff.attendance.leave.index', ['lang' => 'ar']), $enabled);
        $this->assertStringContainsString(e(__('attendance_leave.submit_entry')), $enabled);

        $summary = ['status' => 'exempt', 'user_id' => 7, 'work_date' => '2026-12-03', 'day_closed' => true, 'requirement_known' => true, 'required_regular_seconds' => 0,
            'day_exempt' => false, 'day_on_leave' => true, 'proven_department_id' => null, 'regular_seconds' => 3600, 'overtime_seconds' => 0,
            'remaining_regular_seconds' => 0, 'regular_deficit_seconds' => 0, 'open_sessions' => 0, 'pending_review_sessions' => 0, 'sessions' => []];
        $day = view('attendance.day', $this->shell('employee') + ['routes' => 'staff.attendance.', 'scope' => 'mine', 'summary' => $summary, 'summaryUnavailable' => false,
            'needsPerson' => false, 'values' => ['work_date' => '2026-12-03'], 'filterErrors' => new ViewErrorBag, 'reference' => null])->render();
        $this->assertStringContainsString('data-attendance-on-leave', $day);
        $this->assertStringNotContainsString(e(__('attendance_ui.day_exempt')), $day, 'Approved leave is not shown as an attendance exception.');
    }
}
