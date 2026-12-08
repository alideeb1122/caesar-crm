<?php

namespace Tests\Feature;

use App\Attendance\AttendanceReads;
use App\Dashboards\ExecutiveSummary;
use Tests\Support\AttendanceTestCase;

/** The executive summary's attendance section over real clock commands, a real transfer and the Owner's department filter. */
class DashboardAttendanceTest extends AttendanceTestCase
{
    public function test_owner_totals_follow_the_historical_department_and_keep_overtime_apart(): void
    {
        $this->recorder();
        $first = (string) $this->database->table('departments')->where('id', $this->staff['department'])->value('code');
        $second = $this->department('ATTB');
        $this->moveTo('2026-11-01 08:00:00');
        $regular = $this->clockIn();
        $this->moveTo('2026-11-01 10:00:00');
        $this->clockOut($regular);
        $overtime = $this->clockIn('overtime');
        $this->moveTo('2026-11-01 10:30:00');
        $this->clockOut($overtime);

        // After a transfer the earlier day stays with the first department; the new work belongs to the second.
        $this->transfer('staff', $second);
        $this->moveTo('2026-11-02 09:00:00');
        $later = $this->clockIn();
        $this->moveTo('2026-11-02 12:00:00');
        $this->clockOut($later);
        $this->moveTo('2026-11-02 13:00:00');
        $this->clockIn();

        $read = fn (?string $department): array => app(ExecutiveSummary::class)->forOwner($this->session,
            ['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-02'] + ($department === null ? [] : ['department' => $department]));
        $totals = fn (int $sessions, int $completed, int $open, int $regular, int $overtime): array => ['people' => 1, 'sessions' => $sessions, 'open_sessions' => $open,
            'completed_sessions' => $completed, 'pending_review_sessions' => 0, 'voided_sessions' => 0, 'regular_seconds' => $regular, 'overtime_seconds' => $overtime,
            'adjusted_sessions' => 0, 'auto_closed_sessions' => 0];

        $oldSummary = $read($first);
        $old = $oldSummary['attendance'];
        $this->assertSame([$totals(2, 2, 0, 7200, 1800), ['open_sessions' => 0, 'pending_review_sessions' => 0], null],
            [$old['current'], $old['now'], $old['not_recorded_days']]);
        $newSummary = $read('ATTB');
        $new = $newSummary['attendance'];
        $this->assertSame([$totals(2, 1, 1, 10800, 0), ['open_sessions' => 1, 'pending_review_sessions' => 0]], [$new['current'], $new['now']]);
        $allSummary = $read(null);
        $all = $allSummary['attendance'];
        $this->assertSame($totals(4, 3, 1, 18000, 1800), $all['current']);
        $this->assertSame(0, $all['comparison']['sessions']);
        $this->assertSame('2026-11-02', $allSummary['today']['work_date']);
        $this->assertSame([0, 1, 1], [$oldSummary['today']['attendance_people'],
            $newSummary['today']['attendance_people'], $allSummary['today']['attendance_people']]);

        // One reading of approved seconds: the dashboard equals the authorized day read of the same person.
        $day = app(AttendanceReads::class)->dayForOwner($this->session, ['work_date' => '2026-11-01', 'user_id' => $this->staff['id']]);
        $this->assertSame([$day['regular_seconds'], $day['overtime_seconds']], [$old['current']['regular_seconds'], $old['current']['overtime_seconds']]);
    }
}
