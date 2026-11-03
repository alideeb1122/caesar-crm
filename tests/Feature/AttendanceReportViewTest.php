<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/** The new report and reminder views alone, inside a bare stub layout: unknowns stay unknown and nothing pretends to export. */
class AttendanceReportViewTest extends TestCase
{
    private string $stub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stub = sys_get_temp_dir().'/caesar-att4-view-'.bin2hex(random_bytes(4));
        mkdir($this->stub);
        file_put_contents($this->stub.'/layout.blade.php', '@yield(\'content\')');
        View::addNamespace('att4stub', $this->stub);
    }

    protected function tearDown(): void
    {
        @unlink($this->stub.'/layout.blade.php');
        @rmdir($this->stub);
        parent::tearDown();
    }

    private function shell(string $locale = 'en', string $role = 'hr'): array
    {
        app()->setLocale($locale);

        return ['shellLayout' => 'att4stub::layout', 'locale' => $locale, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr', 'otherLocale' => $locale === 'ar' ? 'en' : 'ar',
            'routes' => 'staff.attendance.', 'asOwner' => false, 'scope' => $role === 'department_head' ? 'team' : 'all', 'viewer' => (object) ['id' => 9, 'role' => $role],
            'reference' => null, 'filterErrors' => new ViewErrorBag, 'errors' => new ViewErrorBag, 'commandErrors' => new MessageBag];
    }

    private function day(array $changes): array
    {
        return $changes + ['status' => 'complete', 'user_id' => 5, 'work_date' => '2026-11-01', 'day_closed' => true, 'requirement_known' => true, 'required_regular_seconds' => 28800,
            'day_exempt' => false, 'proven_department_id' => null, 'regular_seconds' => 32400, 'overtime_seconds' => 0, 'remaining_regular_seconds' => 0, 'regular_deficit_seconds' => 0,
            'open_sessions' => 0, 'pending_review_sessions' => 0, 'sessions' => [['id' => 1, 'user_id' => 5, 'department_id' => 3, 'work_date' => '2026-11-01',
                'session_type' => 'regular', 'status' => 'completed', 'opened_at_utc' => '2026-11-01 05:00:00.000000', 'closed_at_utc' => '2026-11-01 14:00:00.000000',
                'auto_closed' => false, 'version' => 2, 'approved_seconds' => 32400, 'adjusted' => true]]];
    }

    public function test_daily_report_shows_recorded_facts_and_undetermined_partial_rows(): void
    {
        $partial = $this->day(['status' => 'partial_view', 'user_id' => 6, 'requirement_known' => false, 'required_regular_seconds' => null, 'remaining_regular_seconds' => null, 'regular_deficit_seconds' => null]);
        $html = view('attendance.report', $this->shell() + ['reportUnavailable' => false, 'values' => ['work_date' => '2026-11-01', 'page' => '1'],
            'names' => ['users' => [], 'departments' => []], 'report' => ['work_date' => '2026-11-01', 'page' => 1, 'has_more' => true, 'days' => [$this->day([]), $partial]]])->render();

        $this->assertStringContainsString('data-report-person="5" data-report-status="complete"', $html);
        $this->assertStringContainsString('data-report-person="6" data-report-status="partial_view"', $html);
        // 08:00 and 17:00 Damascus, the corrected badge, and undetermined (never zero) for the partial row.
        $this->assertStringContainsString('>2026-11-01 08:00</time>', $html);
        $this->assertStringContainsString('>2026-11-01 17:00</time>', $html);
        $this->assertStringContainsString(__('attendance_reports.adjusted'), $html);
        $this->assertSame(2, substr_count($html, '>'.__('attendance_ui.undetermined').'<'));
        $this->assertStringContainsString('page=2', $html);
        $this->assertStringContainsString(__('attendance_reports.export_pending'), $html);
        $this->assertStringNotContainsString('.pdf', $html);
        $this->assertStringNotContainsString('.xlsx', $html);

        $down = view('attendance.report', $this->shell('ar') + ['reportUnavailable' => true, 'values' => ['work_date' => '2026-11-01', 'page' => '1'],
            'names' => ['users' => [], 'departments' => []], 'report' => null, 'reference' => 'ref-123'])->render();
        $this->assertStringContainsString('data-attendance-report="unavailable"', $down);
        $this->assertStringNotContainsString('data-report-person', $down);
    }

    /** ATT5: a proven empty day shows 8h required and short with its proven department; a genuine zero-hour day is not it. */
    public function test_daily_report_tells_no_registration_from_a_worked_zero_day_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $empty = $this->day(['status' => 'no_registration', 'user_id' => 7, 'proven_department_id' => 3, 'regular_seconds' => 0,
                'remaining_regular_seconds' => 28800, 'regular_deficit_seconds' => 28800, 'sessions' => []]);
            $voided = $this->day(['status' => 'deficit', 'user_id' => 8, 'regular_seconds' => 0, 'remaining_regular_seconds' => 28800, 'regular_deficit_seconds' => 28800]);
            $voided['sessions'][0]['status'] = 'voided';
            $html = view('attendance.report', $this->shell($locale) + ['reportUnavailable' => false, 'values' => ['work_date' => '2026-11-01', 'page' => '1'],
                'names' => ['users' => [], 'departments' => [3 => (object) ['id' => 3, 'code' => 'SAL', 'name_ar' => 'المبيعات', 'name_en' => 'Sales', 'status' => 'active']]],
                'report' => ['work_date' => '2026-11-01', 'page' => 1, 'has_more' => false, 'days' => [$empty, $voided]]])->render();

            $this->assertStringContainsString('data-report-person="7" data-report-status="no_registration"', $html);
            $this->assertStringContainsString('data-report-person="8" data-report-status="deficit"', $html);
            $this->assertStringContainsString(e(trans('attendance_reports.statuses.no_registration', [], $locale)), $html);
            $this->assertStringContainsString($locale === 'ar' ? 'المبيعات' : 'Sales', $html);
            $this->assertStringContainsString(e(trans('attendance_ui.duration', ['hours' => 8, 'minutes' => '00'], $locale)), $html);
            $this->assertStringNotContainsString('>'.e(trans('attendance_ui.undetermined', [], $locale)).'<', $html);
        }
    }

    public function test_month_keeps_required_days_unknown_and_reminders_show_the_default_without_a_form_while_pending(): void
    {
        $month = ['user_id' => 5, 'month' => '2026-11', 'through_work_date' => '2026-11-02', 'required_days' => 1, 'not_recorded_days' => 0,
            'days_by_status' => ['complete' => 1, 'deficit' => 0, 'no_registration' => 0, 'pending' => 0, 'exempt' => 0, 'partial_view' => 0, 'no_visible_record' => 1],
            'regular_seconds' => 32400, 'overtime_seconds' => 0, 'adjusted_sessions' => 1, 'auto_closed_sessions' => 0,
            'closed_days' => 2, 'known_days' => 1, 'unknown_days' => 1, 'known_required_regular_seconds' => 28800, 'known_regular_deficit_seconds' => 0,
            'required_regular_seconds' => null, 'regular_deficit_seconds' => null,
            'days' => [['work_date' => '2026-11-01', 'status' => 'complete', 'proven_department_id' => null, 'regular_seconds' => 32400, 'overtime_seconds' => 0, 'regular_deficit_seconds' => 0, 'sessions' => 1],
                ['work_date' => '2026-11-02', 'status' => 'no_visible_record', 'proven_department_id' => null, 'regular_seconds' => 0, 'overtime_seconds' => 0, 'regular_deficit_seconds' => null, 'sessions' => 0]]];
        $html = view('attendance.month', ['scope' => 'mine'] + $this->shell('ar', 'employee') + ['month' => $month, 'monthUnavailable' => false, 'needsPerson' => false,
            'auxUnavailable' => false, 'values' => ['month' => '2026-11', 'user' => '', 'q' => ''], 'names' => ['users' => [], 'departments' => []], 'choices' => [], 'context' => []])->render();
        // An unknown closed day: the complete totals are undetermined, never zero; the settled subtotal and coverage are explicit.
        $this->assertStringContainsString('data-month-total="required">'.trans('attendance_ui.undetermined', [], 'ar').'<', $html);
        $this->assertStringContainsString('data-month-total="deficit">'.trans('attendance_ui.undetermined', [], 'ar').'<', $html);
        $this->assertStringContainsString('data-month-coverage="1/2"', $html);
        $this->assertStringContainsString('data-month-day="no_visible_record"', $html);
        $this->assertStringContainsString(trans('attendance_reports.unknown_note', [], 'ar'), $html);

        $settings = ['user_id' => 5, 'work_date' => '2026-11-02', 'current' => ['id' => null, 'enabled' => true, 'time' => '12:00'], 'versions' => [], 'has_more' => false];
        $base = $this->shell() + ['values' => ['user' => '5', 'q' => ''], 'choices' => [], 'chosen' => (object) ['id' => 5, 'account_code' => 'E1', 'display_name_ar' => 'م', 'display_name_en' => 'E'],
            'names' => ['users' => []], 'personRequired' => true, 'settings' => $settings, 'unavailable' => false, 'routes' => 'staff.attendance-hr.', 'auxUnavailable' => true];
        $form = ['command' => 'set_reminder', 'user_id' => '5', 'idempotency_key' => str_repeat('a', 32), 'old' => []];
        $ready = view('attendance-hr.reminders', $base + ['pending' => null, 'form' => $form])->render();
        $this->assertStringContainsString('data-reminder-current="enabled"', $ready);
        $this->assertStringContainsString('value="12:00"', $ready);
        $this->assertStringContainsString('reminders/set', $ready);
        $waiting = view('attendance-hr.reminders', $base + ['pending' => ['key' => str_repeat('b', 32), 'back' => '/x'], 'form' => $form])->render();
        $this->assertStringNotContainsString('reminders/set', $waiting);
        $this->assertStringContainsString(__('attendance_hr_ui.pending_title'), $waiting);
    }
}
