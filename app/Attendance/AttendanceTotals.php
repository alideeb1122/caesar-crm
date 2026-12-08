<?php

namespace App\Attendance;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Recorded attendance aggregates by effective work date (D-273), for a caller that has already authorized the reader inside
 * its own transaction and passes the departments or user it may see. Sessions count in their recorded historical
 * department. Approved seconds are AttendanceIntervals::approvedSeconds summed in SQL: completed sessions only, whole
 * seconds rounded down per session, regular and overtime apart. A completed interval outside the D-275 cap is refused, never
 * summed. These are facts of recorded sessions only: days without any record are not counted as absence, because historical
 * eligibility is not recorded (D-277 attests one added session, not a person's past days).
 */
final class AttendanceTotals
{
    /** @param list<int> $departmentIds historical departments of the sessions */
    public function forDepartments(array $departmentIds, string $from, string $to): array
    {
        return $this->totals($this->sessions()->whereIn('department_id', $departmentIds)->whereBetween('effective_work_date', [$from, $to]));
    }

    /** Sessions open now and sessions waiting for HR, by historical department; independent of any period. */
    public function nowForDepartments(array $departmentIds): array
    {
        $row = $this->sessions()->whereIn('department_id', $departmentIds)->whereIn('status', ['open', 'pending_review'])
            ->selectRaw("COALESCE(SUM(status = 'open'), 0) AS open_sessions, COALESCE(SUM(status = 'pending_review'), 0) AS pending_review")->first();

        return ['open_sessions' => (int) $row->open_sessions, 'pending_review_sessions' => (int) $row->pending_review];
    }

    /**
     * People with a recorded session on one work date, by historical department: open, completed or awaiting HR, never
     * voided (AttendanceToday's people_today). A day count, not the sessions open now.
     */
    public function peopleOnWorkDate(array $departmentIds, string $workDate): int
    {
        return $this->sessions()->whereIn('department_id', $departmentIds)->where('effective_work_date', $workDate)
            ->whereIn('status', ['open', 'completed', 'pending_review'])->distinct()->count('user_id');
    }

    private function totals(Builder $sessions): array
    {
        return $this->row($this->measure($sessions)->first());
    }

    private function sessions(): Builder
    {
        return DB::connection('mariadb')->table('attendance_sessions');
    }

    private function measure(Builder $sessions): Builder
    {
        $approved = fn (string $type): string => "COALESCE(SUM(CASE WHEN status = 'completed' AND session_type = '$type'"
            .' THEN TIMESTAMPDIFF(MICROSECOND, effective_start_at_utc, effective_end_at_utc) DIV 1000000 END), 0)';

        return $sessions->selectRaw('COUNT(DISTINCT user_id) AS people, COUNT(*) AS sessions')
            ->selectRaw("COALESCE(SUM(status = 'open'), 0) AS open_sessions, COALESCE(SUM(status = 'completed'), 0) AS completed_sessions")
            ->selectRaw("COALESCE(SUM(status = 'pending_review'), 0) AS pending_review_sessions, COALESCE(SUM(status = 'voided'), 0) AS voided_sessions")
            ->selectRaw($approved('regular').' AS regular_seconds, '.$approved('overtime').' AS overtime_seconds')
            ->selectRaw('COALESCE(SUM(anchor_id IS NOT NULL), 0) AS adjusted_sessions, COALESCE(SUM(auto_closed_at_utc IS NOT NULL), 0) AS auto_closed_sessions')
            ->selectRaw("COALESCE(SUM(status = 'completed' AND (effective_end_at_utc IS NULL OR effective_end_at_utc <= effective_start_at_utc"
                .' OR effective_end_at_utc > effective_start_at_utc + INTERVAL 24 HOUR)), 0) AS inconsistent');
    }

    private function row(object $row): array
    {
        if ((int) $row->inconsistent !== 0) {
            throw new RuntimeException('Attendance session interval is inconsistent.');
        }

        return ['people' => (int) $row->people, 'sessions' => (int) $row->sessions, 'open_sessions' => (int) $row->open_sessions,
            'completed_sessions' => (int) $row->completed_sessions, 'pending_review_sessions' => (int) $row->pending_review_sessions,
            'voided_sessions' => (int) $row->voided_sessions, 'regular_seconds' => (int) $row->regular_seconds, 'overtime_seconds' => (int) $row->overtime_seconds,
            'adjusted_sessions' => (int) $row->adjusted_sessions, 'auto_closed_sessions' => (int) $row->auto_closed_sessions];
    }
}
