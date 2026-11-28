<?php

namespace Tests\Unit;

use App\Attendance\LeaveAccess;
use App\Attendance\LeaveRequests;
use App\Http\Middleware\EnsureEmployeeLeaveEnabled;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * EMP-LEAVE rules that need no database: the D-056 lead time against Damascus work-date bounds, the inclusive length, who
 * decides at which stage (D-069), and the D-110 central switch that is off by default and refuses every route and service
 * entry point before any session or row is read. Persistence and authorization are proven on MariaDB in EmployeeLeaveTest.
 */
class AttendanceLeaveRulesTest extends TestCase
{
    public function test_the_feature_is_off_by_default_and_only_a_real_true_turns_it_on(): void
    {
        $this->assertFalse(config('employee_leave.enabled'));
        $this->assertFalse(LeaveRequests::enabled());
        foreach (['1', 'true', 1] as $value) {
            config()->set('employee_leave.enabled', $value);
            $this->assertFalse(LeaveRequests::enabled(), var_export($value, true));
        }
        config()->set('employee_leave.enabled', true);
        $this->assertTrue(LeaveRequests::enabled());
    }

    public function test_every_leave_route_is_not_found_while_disabled(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);
        foreach (['/staff/attendance/leave', '/owner/attendance/leave'] as $path) {
            $this->get($path.'?lang=ar')->assertNotFound();
            $this->post($path.'/5/decide', ['decision' => 'approve', 'reason' => 'x'])->assertNotFound();
        }
        $this->post('/staff/attendance/leave', ['start_work_date' => '2030-01-02', 'end_work_date' => '2030-01-02', 'reason' => 'x'])->assertNotFound();
        // The Owner area has no submission route at all.
        $this->post('/owner/attendance/leave', [])->assertNotFound();
        $this->assertFalse(app('router')->has('owner.attendance.leave.store'));
    }

    public function test_the_middleware_and_the_service_refuse_while_disabled_and_the_middleware_passes_when_enabled(): void
    {
        $middleware = new EnsureEmployeeLeaveEnabled;
        try {
            $middleware->handle(Request::create('/staff/attendance/leave'), fn () => response('reached'));
            $this->fail('A disabled feature must not reach the route.');
        } catch (NotFoundHttpException) {
        }
        $session = new Store('test', new ArraySessionHandler(10));
        $leave = app(LeaveRequests::class);
        foreach ([fn () => $leave->index('staff', $session, 'all', 1), fn () => $leave->submit($session, str_repeat('a', 32), []),
            fn () => $leave->decide('owner', $session, 1, ['decision' => 'approve'])] as $call) {
            try {
                $call();
                $this->fail('A disabled feature must refuse before reading the session.');
            } catch (NotFoundHttpException) {
            }
        }
        // Off: no report or reminder reads leave rows at all; this returns before any query.
        $this->assertFalse(LeaveRequests::covers(1, '2030-01-02'));

        config()->set('employee_leave.enabled', true);
        $this->assertSame('reached', $middleware->handle(Request::create('/staff/attendance/leave'), fn () => response('reached'))->getContent());
    }

    public function test_the_first_work_date_must_start_at_least_24_hours_after_the_request(): void
    {
        // 2026-12-02 starts at 06:00 Damascus = 03:00 UTC.
        $this->assertTrue(LeaveRequests::leadTimeMet('2026-12-02', '2026-12-01 03:00:00.000000'));
        $this->assertFalse(LeaveRequests::leadTimeMet('2026-12-02', '2026-12-01 03:00:00.000001'));
        $this->assertFalse(LeaveRequests::leadTimeMet('2026-12-02', '2026-12-01 05:00:00.000000'));
        $this->assertTrue(LeaveRequests::leadTimeMet('2026-12-03', '2026-12-01 05:00:00.000000'));
        $this->assertFalse(LeaveRequests::leadTimeMet('2026-11-30', '2026-12-01 05:00:00.000000'));

        $this->assertSame('2026-12-02', LeaveRequests::earliestStart('2026-12-01 03:00:00.000000'));
        $this->assertSame('2026-12-03', LeaveRequests::earliestStart('2026-12-01 05:00:00.000000'));
        // 05:00 Damascus still belongs to the previous work date; the next day's 06:00 start is then 25 hours away.
        $this->assertSame('2026-12-02', LeaveRequests::earliestStart('2026-12-01 02:00:00.000000'));
        foreach (['2026-12-01 03:00:00.000000', '2026-12-01 05:00:00.000000', '2026-12-01 02:00:00.000000', '2026-12-31 21:30:00.000000'] as $now) {
            $this->assertTrue(LeaveRequests::leadTimeMet(LeaveRequests::earliestStart($now), $now), $now);
        }

        $this->assertSame(1, LeaveRequests::days('2026-12-03', '2026-12-03'));
        $this->assertSame(3, LeaveRequests::days('2026-12-30', '2027-01-01'));
    }

    public function test_each_stage_has_exactly_one_decider_and_nobody_decides_their_own_request(): void
    {
        $viewer = fn (string $role, ?int $department = 9, int $id = 1): object => (object) ['id' => $id, 'role' => $role, 'role_id' => 2, 'department_id' => $department];
        $request = fn (string $status, int $department = 9, int $user = 50): object => (object) ['user_id' => $user, 'department_id' => $department, 'status' => $status];

        $this->assertSame('head', LeaveAccess::stage($viewer('department_head'), $request('pending_head')));
        $this->assertNull(LeaveAccess::stage($viewer('department_head', 8), $request('pending_head')), 'another department');
        $this->assertNull(LeaveAccess::stage($viewer('department_head'), $request('pending_hr')));
        $this->assertNull(LeaveAccess::stage($viewer('hr', 3), $request('pending_head')), 'HR only after the head');
        $this->assertSame('hr', LeaveAccess::stage($viewer('hr', 3), $request('pending_hr')));
        $this->assertSame('owner', LeaveAccess::stage($viewer('owner', null), $request('pending_head')));
        $this->assertSame('owner', LeaveAccess::stage($viewer('owner', null), $request('pending_hr')));
        foreach (['approved', 'rejected'] as $final) {
            foreach ([['department_head', 9], ['hr', 3], ['owner', null]] as [$role, $department]) {
                $this->assertNull(LeaveAccess::stage($viewer($role, $department), $request($final)), $role.' '.$final);
            }
        }
        $this->assertNull(LeaveAccess::stage($viewer('department_head', 9, 50), $request('pending_head')), 'own request');
        $this->assertNull(LeaveAccess::stage($viewer('employee'), $request('pending_head')));

        $this->assertSame([], LeaveAccess::waiting($viewer('employee')));
        $this->assertSame(['pending_head', 'pending_hr'], LeaveAccess::waiting($viewer('owner', null)));
        $this->assertTrue(LeaveAccess::submits($viewer('employee')));
        foreach (['department_head', 'hr', 'owner'] as $role) {
            $this->assertFalse(LeaveAccess::submits($viewer($role)), $role);
        }

        $active = (object) ['code' => 'VISA', 'status' => 'active'];
        $this->assertTrue(LeaveAccess::eligible('employee', $active));
        $this->assertFalse(LeaveAccess::eligible('employee', (object) ['code' => 'VISA', 'status' => 'inactive']));
        $this->assertFalse(LeaveAccess::eligible('hr', $active), 'HR only inside the HR department');
        $this->assertTrue(LeaveAccess::eligible('hr', (object) ['code' => 'HR', 'status' => 'active']));
        $this->assertTrue(LeaveAccess::eligible('owner', null));
    }
}
