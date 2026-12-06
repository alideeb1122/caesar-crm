<?php

namespace Tests\Feature;

use App\Organization\Departments;
use RuntimeException;
use Tests\Support\StaffSetupTestCase;

/** OWN2-UI-HELD over HTTP on MariaDB: the Owner and head homes render the live summary; filters fail on the page, never as a sign-out. */
class ExecutiveDashboardHomeTest extends StaffSetupTestCase
{
    private function signInStaff(string $role, string $code = 'RESERVATIONS'): void
    {
        $this->activeStaff($role);
        if ($this->database->table('departments')->where('id', $this->staff['department'])->value('status') !== 'active') {
            app(Departments::class)->activateForOwner($this->session, $this->staff['department'], ['reason' => 'تفعيل القسم']);
        }
        $this->database->table('departments')->where('id', $this->staff['department'])->update(['code' => $code]);
        $this->enableHttp();
        $this->httpRequest('/login?lang=ar')->assertOk();
        $this->httpRequest('/login?lang=ar', ['account_code' => $this->staff['account_code'], 'password' => self::PASSWORD])->assertRedirect(route('staff.home', ['lang' => 'ar']));
    }

    public function test_owner_home_shows_the_live_summary_with_explicit_periods_and_filters(): void
    {
        $this->signInHttp();
        $this->httpRequest('/owner?lang=en&period=week')->assertOk()
            ->assertSee('data-executive-dashboard="ready"', false)->assertSee('data-dashboard-period="week"', false)
            ->assertSeeInOrder(['Last 7 days', 'Compared with the previous 7 days'])
            ->assertSee('data-dashboard-attendance="connected"', false)->assertSee('data-dashboard-count="attendance.now.pending_review_sessions">0</bdi>', false)->assertSee('data-dashboard-attendance-unknown', false)->assertSee('data-dashboard-count="finance.held.count"', false)
            ->assertSee('data-dashboard-section="tickets"', false)->assertSee(e(route('owner.finance-delivery', ['lang' => 'en'])), false)
            ->assertSee('data-owner-overview', false)->assertSee('data-owner-series', false)->assertSee('data-owner-activity', false)->assertSee('ui/vuexy/charts/apexcharts.js', false)
            ->assertSee('data-owner-count=', false)->assertSee('data-executive-details-only', false)->assertDontSee('data-executive-chart="operations"', false);
        // Empty form fields mean "not chosen"; the month is the month to date.
        $this->httpRequest('/owner?lang=en&period=month&from=&to=&department=')->assertOk()
            ->assertSee('data-dashboard-period="month"', false)->assertSee('Month to date');
        // OWNER-OVERVIEW: company activity first, then Finance, the department cards and quick access, then the charts and folded details.
        $this->httpRequest('/owner?lang=ar')->assertOk()->assertSeeInOrder(['data-owner-stat="visa"', 'data-owner-finance-panel=', 'data-owner-panel="visa"', 'data-owner-panel="hr"',
            'data-owner-quick-access', 'data-owner-activity', 'data-executive-details-only', trans('executive_dashboard.title', [], 'ar')], false);
    }

    public function test_owner_invalid_filters_render_on_the_page_without_figures_or_sign_out(): void
    {
        $this->signInHttp();
        foreach (['period=year', 'period=today&from=2026-01-01', 'department=NOPE', 'period=custom&from=2026-02-30&to=2026-03-01', 'extra=1'] as $query) {
            $this->httpRequest('/owner?lang=en&'.$query)->assertOk()->assertSee('data-executive-dashboard="invalid"', false)
                ->assertDontSee('data-dashboard-count=', false)->assertDontSee('data-dashboard-attendance', false)
                ->assertDontSee('data-executive-charts', false)->assertDontSee('apexcharts', false);
        }
        $this->httpRequest('/owner?lang=en&department=%3Cscript%3Ex')->assertOk()->assertSee('data-executive-dashboard="invalid"', false)
            ->assertDontSee('<script>x', false);
        $this->httpRequest('/owner?lang=en')->assertOk()->assertSee('data-executive-dashboard="ready"', false);
    }

    public function test_head_home_is_scoped_to_the_current_department_and_rejects_a_chosen_department(): void
    {
        $this->signInStaff('department_head');
        $this->httpRequest('/staff?lang=en&period=week')->assertOk()->assertSee('data-executive-dashboard="ready"', false)
            ->assertSee('data-dashboard-section="tickets"', false)->assertSee('data-dashboard-section="ground"', false)
            ->assertDontSee('data-dashboard-section="visa"', false)->assertDontSee('id="dashboard-department"', false)
            ->assertSee('data-reservation-summary', false)->assertSee(e(route('staff.finance-delivery.index', ['lang' => 'en'])), false)
            ->assertSee('"label":"Ordinary tickets"', false)->assertSee('"label":"Ground orders"', false)->assertDontSee('"label":"Visa requests"', false);
        $this->httpRequest('/staff?lang=en&department=RESERVATIONS')->assertOk()->assertSee('data-executive-dashboard="invalid"', false)
            ->assertDontSee('data-dashboard-count=', false);
    }

    public function test_employee_home_has_no_executive_summary(): void
    {
        $this->signInStaff('employee');
        $this->httpRequest('/staff?lang=en&period=week')->assertOk()->assertDontSee('data-executive-dashboard', false)
            ->assertSee('data-reservation-summary', false)->assertDontSee('data-executive-charts', false)->assertDontSee('apexcharts', false);
    }

    public function test_failed_read_shows_an_unavailable_reference_without_leaking_sql_or_reporting_zero(): void
    {
        $this->signInHttp();
        $armed = true;
        $this->database->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_contains($sql, 'from `visa_requests`')) {
                $armed = false;
                throw new RuntimeException('Injected SQL failure with private payload');
            }
        });
        $this->httpRequest('/owner?lang=en')->assertOk()->assertSee('data-executive-dashboard="unavailable"', false)
            ->assertSee(__('executive_dashboard.reference', [], 'en'))->assertDontSee('data-dashboard-count=', false)
            ->assertDontSee('Injected SQL failure')->assertDontSee('private payload');
        $this->assertFalse($armed);
        $this->httpRequest('/owner?lang=en')->assertOk()->assertSee('data-executive-dashboard="ready"', false);
    }
}
