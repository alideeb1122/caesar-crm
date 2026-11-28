<?php

namespace App\Attendance;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Department aggregate of AttendanceReads' no_registration over a run of dates, without reading day by day. The cohort is the
 * person days AttendanceEligibility proves required on a whole closed day in one of the given historical departments; one of
 * them is no_registration exactly when the person has no session on that effective work date (any department, any status)
 * and no active exemption covers the proven department or the person (nor, while EMP-LEAVE is enabled, an approved leave
 * of the person). Everything unproven is outside the cohort, so this is
 * a proven subset, never the company's absence. One query per run of at most AttendanceEligibility::MAX_DAYS dates.
 */
final class AttendanceMissingRegistrations
{
    public function __construct(private readonly AttendanceEligibility $eligibility) {}

    /**
     * known_not_recorded_days is null when nobody is proven required, so an empty cohort never reads as zero missing days.
     *
     * @param  list<int>  $departmentIds  the reader's already authorized department scope
     * @return array{proven_person_days: int, known_not_recorded_days: ?int}
     */
    public function forDepartments(array $departmentIds, string $from, string $to, string $now): array
    {
        $proven = $this->eligibility->requiredBetween($from, $to, $now)->whereIn('c.department_id', $departmentIds)
            ->selectSub(fn (Builder $sessions) => $sessions->selectRaw('1')->from('attendance_sessions as s')
                ->whereColumn('s.user_id', 'c.user_id')->whereColumn('s.effective_work_date', 'w.work_date')->limit(1), 'recorded')
            ->selectSub(fn (Builder $exceptions) => AttendanceExceptions::active($exceptions, new Expression('w.work_date'), 'c.department_id',
                new Expression('c.user_id'))->limit(1), 'exempt');
        // EMP-LEAVE: an approved leave day is not a missing registration, only while the feature is on (D-110).
        $leave = LeaveRequests::enabled();
        if ($leave) {
            $proven->selectSub(fn (Builder $leaves) => LeaveRequests::approved($leaves, new Expression('w.work_date'), new Expression('c.user_id'))->limit(1), 'on_leave');
        }
        $row = DB::connection('mariadb')->query()->fromSub($proven, 'p')
            ->selectRaw('COUNT(*) AS proven, COALESCE(SUM(p.recorded IS NULL AND p.exempt IS NULL'.($leave ? ' AND p.on_leave IS NULL' : '').'), 0) AS missing')->first();

        return ['proven_person_days' => (int) $row->proven, 'known_not_recorded_days' => (int) $row->proven === 0 ? null : (int) $row->missing];
    }
}
