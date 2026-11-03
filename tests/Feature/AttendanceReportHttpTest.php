<?php

namespace Tests\Feature;

use Tests\Support\AttendanceTestCase;

/** Daily and monthly report screens over real clock commands, logins and MariaDB; nothing in the domain is mocked. */
class AttendanceReportHttpTest extends AttendanceTestCase
{
    private function staffHttp(string $code): void
    {
        $this->enableHttp();
        $this->httpRequest('/login?lang=en')->assertOk();
        $this->httpRequest('/login?lang=en', ['account_code' => $code, 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'en']));
    }

    private function switchTo(string $code): void
    {
        $this->httpRequest('/staff/logout?lang=en', [])->assertRedirect(route('login', ['lang' => 'en']));
        $this->staffHttp($code);
    }

    /**
     * "staff" works 08:00-17:00 on 2026-11-01 in department A; "other" works 09:00-10:00 in department B and again from
     * 05:59 to 06:30 on the next civil date, which still belongs to work date 2026-11-01. A head of A, HR, then 10:00 on 11-02.
     */
    private function workedDay(): void
    {
        $this->recorder();
        $this->member('other', 'employee', $this->department('ATTB'));
        $this->member('head', 'department_head', $this->staff['department']);
        $this->member('hr', 'hr', $this->department('HR'));
        $this->moveTo('2026-11-01 08:00:00');
        $staff = $this->clockIn();
        $this->moveTo('2026-11-01 09:00:00');
        $other = $this->clockIn('regular', 'other');
        $this->moveTo('2026-11-01 10:00:00');
        $this->clockOut($other, 'other');
        $this->moveTo('2026-11-01 17:00:00');
        $this->clockOut($staff);
        $this->moveTo('2026-11-02 05:59:00');
        $late = $this->clockIn('regular', 'other');
        $this->moveTo('2026-11-02 06:30:00');
        $this->clockOut($late, 'other');
        $this->moveTo('2026-11-02 10:00:00');
    }

    public function test_daily_report_lists_only_visible_people_and_never_invents_absence(): void
    {
        $this->workedDay();
        $this->staffHttp($this->actors['hr']['code']);
        $url = '/staff/attendance/report?lang=en&work_date=2026-11-01';
        $page = $this->httpRequest($url)->assertOk()->assertSee('data-attendance-report="ready"', false)
            ->assertSee('data-report-person="'.$this->staff['id'].'" data-report-status="complete"', false)
            ->assertSee('data-report-person="'.$this->actors['other']['id'].'" data-report-status="deficit"', false)
            ->assertSee(__('attendance_reports.daily_unknown_note', [], 'en'))->assertSee(__('attendance_reports.export_pending', [], 'en'))
            ->assertDontSee('data-report-person="'.$this->actors['head']['id'].'"', false);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        // The 05:59 session belongs to 11-01, so 11-02 has nobody yet; that is an empty list, not absence.
        $this->httpRequest('/staff/attendance/report?lang=en&work_date=2026-11-02')->assertOk()->assertSee('data-attendance-report-empty', false)
            ->assertDontSee('data-report-person=', false);
        foreach (['work_date=2026-02-30', 'work_date[]=1', 'work_date=2026-11-01&page=0', 'work_date=2026-11-01&page=1001'] as $query) {
            $this->httpRequest('/staff/attendance/report?lang=en&'.$query)->assertStatus(422)->assertDontSee('data-report-person=', false);
        }

        // A head sees only work recorded in the department, as a partial view without a requirement or shortfall.
        $this->switchTo($this->actors['head']['code']);
        $this->httpRequest($url)->assertOk()->assertSee('data-report-person="'.$this->staff['id'].'" data-report-status="partial_view"', false)
            ->assertDontSee('data-report-person="'.$this->actors['other']['id'].'"', false);
        $this->switchTo($this->staff['account_code']);
        $this->httpRequest($url)->assertForbidden();
        $this->httpRequest('/staff/attendance?lang=en')->assertOk()->assertSee(e(route('staff.attendance.month', ['lang' => 'en'])), false)
            ->assertDontSee(e(route('staff.attendance.report', ['lang' => 'en'])), false);
    }

    public function test_owner_reads_both_reports_and_a_revoked_head_loses_the_report_on_the_next_read(): void
    {
        $this->workedDay();
        $this->staffHttp($this->actors['head']['code']);
        $this->httpRequest('/staff/attendance/report?lang=en&work_date=2026-11-01')->assertOk();
        $this->database->table('users')->where('id', $this->actors['head']['id'])->update(['current_role_id' => $this->database->table('roles')->where('key', 'employee')->value('id')]);
        $this->assertContains($this->httpRequest('/staff/attendance/report?lang=en&work_date=2026-11-01')->getStatusCode(), [302, 403]);
        $this->httpRequest('/staff/logout?lang=en', []);

        $this->signInHttp();
        $this->httpRequest('/owner/attendance/report?lang=ar&work_date=2026-11-01')->assertOk()
            ->assertSee('data-report-person="'.$this->actors['other']['id'].'" data-report-status="deficit"', false);
        $this->httpRequest('/owner/attendance/month?lang=en&month=2026-11')->assertOk()->assertSee(__('attendance_reports.pick_person', [], 'en'))
            ->assertDontSee('data-attendance-month="ready"', false);
        // The only closed day (11-01) is settled and the open 11-02 is not counted, so the closed-day totals are determined.
        $this->httpRequest('/owner/attendance/month?lang=en&month=2026-11&user='.$this->staff['id'])->assertOk()
            ->assertSee('data-attendance-month="ready"', false)->assertSee('data-month-count="complete">1<', false)->assertSee('data-month-coverage="1/1"', false)
            ->assertSee('data-month-total="required">'.__('attendance_ui.duration', ['hours' => 8, 'minutes' => '00'], 'en').'<', false)
            ->assertSee('data-month-day="no_visible_record"', false);
    }

    public function test_monthly_report_is_personal_for_an_employee_and_partial_for_a_head_team_view(): void
    {
        $this->workedDay();
        $this->staffHttp($this->staff['account_code']);
        // An employee's own month; a submitted user is ignored rather than widening the scope.
        $this->httpRequest('/staff/attendance/month?lang=en&month=2026-11&user='.$this->actors['other']['id'])->assertOk()
            ->assertSee('data-month-count="complete">1<', false)->assertSee(__('attendance_reports.unknown_note', [], 'en'));
        $this->httpRequest('/staff/attendance/month?lang=en&month=2026-13')->assertStatus(422)->assertSee(__('attendance_reports.month_invalid', [], 'en'));
        $this->httpRequest('/staff/attendance/month?lang=en&month=2026-12')->assertOk()->assertSee(__('attendance_reports.future_month', [], 'en'));

        $this->switchTo($this->actors['head']['code']);
        $this->httpRequest('/staff/attendance/month?lang=en&view=team&month=2026-11&user='.$this->staff['id'])->assertOk()
            ->assertSee('data-month-count="partial_view">1<', false)->assertSee('data-month-count="complete">0<', false);
        // Another department's person shows nothing recorded in the head's department, never their figures.
        $this->httpRequest('/staff/attendance/month?lang=en&view=team&month=2026-11&user='.$this->actors['other']['id'])->assertOk()
            ->assertSee('data-month-count="partial_view">0<', false)->assertDontSee('data-month-day="deficit"', false);
    }
}
