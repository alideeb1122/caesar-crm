<?php

namespace App\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * ATT5 temporal read of the dated eligibility history that App\Identity\EligibilityHistory writes; nothing here writes. A
 * person is proven required on a work date only when the date is closed and one tracked state covers its whole
 * WorkDate::bounds window (06:00–06:00 Damascus): the latest user row before the window ends started at or before 06:00, so
 * no activation, role, department or status change falls inside the day; it is an active Employee or head system role in a
 * department whose own latest status row covers the window as active the same way. Every governing row must carry the audit
 * event of the command that wrote it (the snapshot: the activation's own event). An open-ended last row counts only while the
 * live account or department still matches it: a disagreeing live state means an untracked change at an unknown instant, so
 * that tail stays unknown. Changes reverted between observations cannot be detected. Anything not proven is unknown, never
 * absence; the reader decides the scope, the caller the meaning.
 */
final class AttendanceEligibility
{
    /** The longest run of dates one requiredBetween() query covers. */
    public const MAX_DAYS = 366;

    private const RECORDER_ROLES = ['employee', 'department_head'];

    private const USER_SOURCES = ['account_created' => 'user.created', 'account_activated' => 'user.activated'];

    private const DEPARTMENT_SOURCES = ['department_created' => 'department.created', 'department_activated' => 'department.activated'];

    /** Rows (c.user_id, c.department_id) of everyone proven required on the whole work date; none before it closes. */
    public function required(string $workDate, string $now): Builder
    {
        [$start, $end] = $this->window($workDate);
        $rows = $this->within($start, $end)->select(['c.user_id', 'c.department_id']);

        return $end <= $now ? $rows : $rows->whereRaw('0 = 1');
    }

    /**
     * Rows (w.work_date, c.user_id, c.department_id): required() for every closed date of [$from, $to], at most MAX_DAYS dates,
     * in one query. w is a derived table of each date's own WorkDate::bounds window, so the predicate is the same one.
     */
    public function requiredBetween(string $from, string $to, string $now): Builder
    {
        $windows = [];
        for ($date = $from; $date <= $to; $date = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'))->modify('+1 day')->format('Y-m-d')) {
            if (count($windows) === self::MAX_DAYS) {
                throw new InvalidArgumentException('Too many work dates.');
            }
            [$start, $end] = $this->window($date);
            $windows[] = [$date, $start, $end];
        }
        // Later dates close later, so the closed dates are a prefix; with none, the empty window of $from returns no row.
        $closed = array_values(array_filter($windows, fn (array $window): bool => $window[2] <= $now));
        $days = null;
        foreach ($closed === [] ? [[$from, ...$this->window($from)]] : $closed as $window) {
            $day = DB::connection('mariadb')->query()->selectRaw('CAST(? AS DATE) AS work_date, CAST(? AS DATETIME(6)) AS start_at, CAST(? AS DATETIME(6)) AS end_at', $window);
            $days = $days === null ? $day : $days->unionAll($day);
        }
        $rows = $this->within(new Expression('w.start_at'), new Expression('w.end_at'))->crossJoinSub($days, 'w')
            ->select(['w.work_date', 'c.user_id', 'c.department_id']);

        return $closed === [] ? $rows->whereRaw('0 = 1') : $rows;
    }

    /** @return array{0: string, 1: string} the UTC DATETIME(6) window of the work date */
    private function window(string $workDate): array
    {
        return array_map(fn ($instant): string => $instant->format('Y-m-d H:i:s.u'), WorkDate::bounds($workDate));
    }

    /** Proven required rows for a window given as bound instants or trusted columns. */
    private function within(Expression|string $start, Expression|string $end): Builder
    {
        $rows = $this->tracked()->join('users as u', 'u.id', '=', 'c.user_id')->join('departments as d', 'd.id', '=', 'c.department_id')
            ->where('m.activated_at', '<=', $start)->where('c.effective_at', '<=', $start);
        $this->governs($rows, 'attendance_user_eligibility_changes', 'c', 'user_id', $end);
        $this->openEnded($rows, 'attendance_user_eligibility_changes', 'c', 'user_id', $end,
            'u.current_role_id = c.role_id AND u.current_department_id <=> c.department_id AND BINARY u.status = BINARY c.status');
        $rows->whereExists(function (Builder $department) use ($start, $end): void {
            $department->selectRaw('1')->from('attendance_department_status_changes as dc')->whereColumn('dc.department_id', 'c.department_id')
                ->where('dc.effective_at', '<=', $start)->where('dc.status', 'active');
            $this->governs($department, 'attendance_department_status_changes', 'dc', 'department_id', $end);
            $this->openEnded($department, 'attendance_department_status_changes', 'dc', 'department_id', $end, 'BINARY d.status = BINARY dc.status');
            $this->provenance($department, 'dc', 'department_id', 'department', self::DEPARTMENT_SOURCES);
        });

        return $rows;
    }

    /** The same required rows restricted like AttendanceAccess::visible, by the proven historical department for a head. */
    public function visibleRequired(object $viewer, string $workDate, string $now): Builder
    {
        $rows = $this->required($workDate, $now);

        return match ($viewer->role) {
            'owner', 'hr' => $rows,
            'department_head' => $rows->where('c.department_id', $viewer->department_id),
            default => $rows->where('c.user_id', $viewer->id),
        };
    }

    /** Active Employee or head rows with real provenance once the history is activated. */
    private function tracked(): Builder
    {
        $rows = DB::connection('mariadb')->table('attendance_user_eligibility_changes as c')
            ->join('attendance_eligibility_activation as m', fn (JoinClause $marker) => $marker->where('m.id', 1)->whereNotNull('m.activated_at'))
            ->join('roles as r', 'r.id', '=', 'c.role_id')->where('r.is_system', 1)->whereIn('r.key', self::RECORDER_ROLES)
            ->whereRaw('BINARY c.status = ?', ['active'])->whereNotNull('c.department_id');
        $this->provenance($rows, 'c', 'user_id', 'user', self::USER_SOURCES);

        return $rows;
    }

    /** $row is the latest row of its key starting before $end. */
    private function governs(Builder $rows, string $table, string $row, string $key, Expression|string $end): void
    {
        $rows->whereNotExists(fn (Builder $later) => $later->selectRaw('1')->from($table.' as '.$row.'_later')
            ->whereColumn($row.'_later.'.$key, $row.'.'.$key)->where($row.'_later.effective_at', '<', $end)
            ->where(fn (Builder $after) => $after->whereColumn($row.'_later.effective_at', '>', $row.'.effective_at')
                ->orWhere(fn (Builder $tie) => $tie->whereColumn($row.'_later.effective_at', $row.'.effective_at')->whereColumn($row.'_later.id', '>', $row.'.id'))));
    }

    /** A later tracked row bounds $row; without one, the live state must still match it. */
    private function openEnded(Builder $rows, string $table, string $row, string $key, Expression|string $end, string $live): void
    {
        $rows->where(fn (Builder $tail) => $tail->whereExists(fn (Builder $next) => $next->selectRaw('1')->from($table.' as '.$row.'_next')
            ->whereColumn($row.'_next.'.$key, $row.'.'.$key)->where($row.'_next.effective_at', '>=', $end))->orWhereRaw($live));
    }

    /**
     * The row's audit event is a successful one of its own source: the snapshot the activation's event at the activation
     * instant; a lifecycle row its command's event about this same user or department, effective at
     * max(occurred_at, activated_at) exactly as EligibilityHistory records it. Anything else is unproven, so unknown.
     */
    private function provenance(Builder $rows, string $row, string $key, string $subject, array $sources): void
    {
        $audit = $row.'_audit';
        $rows->whereExists(fn (Builder $events) => $events->selectRaw('1')->from('audit_events as '.$audit)
            ->whereColumn($audit.'.id', $row.'.source_audit_event_id')->where($audit.'.result', 'success')
            ->where(function (Builder $match) use ($row, $key, $subject, $sources, $audit): void {
                $match->where(fn (Builder $snapshot) => $snapshot->where($row.'.source', 'activation_snapshot')
                    ->whereColumn($audit.'.id', 'm.audit_event_id')->where($audit.'.event_type', 'attendance.eligibility_activated')
                    ->whereColumn($row.'.effective_at', 'm.activated_at'));
                foreach ($sources as $source => $event) {
                    $match->orWhere(fn (Builder $own) => $own->where($row.'.source', $source)->where($audit.'.event_type', $event)
                        ->where($audit.'.subject_type', $subject)->whereColumn($audit.'.subject_id', $row.'.'.$key)
                        ->whereRaw($row.'.effective_at = GREATEST('.$audit.'.occurred_at, m.activated_at)'));
                }
            }));
    }
}
