<?php

namespace App\Attendance;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Authorized attendance reads. Durations are derived from the effective times (original movements or HR-sourced values,
 * grouped by the effective work date of D-273): only completed sessions count;
 * open and pending_review sessions count zero, regular and overtime stay separate, and overtime never offsets the D-120
 * regular target. No wages and no event or attempt IDs. An empty day is "no registration" only when AttendanceEligibility
 * proves the whole closed day required (ATT5); otherwise it stays unknown, never absence.
 * Reads never mutate; an overdue open session is reported with its auto close instant until a command or worker closes it.
 */
final class AttendanceReads
{
    public const REQUIRED_REGULAR_SECONDS = 28800;

    private const PAGE_SIZE = 50;

    private const MAX_DAYS = 31;

    private const HISTORY_SIZE = 100;

    public function __construct(
        private readonly AttendanceAccess $access,
        private readonly AttendanceClock $clock,
        private readonly AttendanceExceptions $exceptions,
        private readonly AttendanceEligibility $eligibility,
    ) {}

    /** The recorder's own state for the clock buttons. */
    public function current(Session $session): array
    {
        return $this->access->asRecorder($session, function (object $actor): array {
            $database = DB::connection('mariadb');
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $open = $database->table('attendance_sessions')->where('user_id', $actor->id)->where('status', 'open')
                ->first(['id', 'session_type', 'work_date', 'effective_work_date', 'opened_at_utc', 'effective_start_at_utc', 'anchor_id', 'version']);

            // D-273/D-274: the clock shows the effective start and day, with the original movement time kept apart.
            return [
                'server_time_utc' => $now, 'work_date' => WorkDate::of(new DateTimeImmutable($now, new DateTimeZone('UTC'))),
                'open' => $open === null ? null : ['id' => (int) $open->id, 'session_type' => $open->session_type, 'work_date' => $open->effective_work_date,
                    'opened_at_utc' => $open->effective_start_at_utc, 'version' => (int) $open->version,
                    'auto_close_at_utc' => AttendanceIntervals::autoCloseAt($open->effective_start_at_utc),
                    'original_work_date' => $open->work_date, 'original_opened_at_utc' => $open->opened_at_utc, 'adjusted' => $open->anchor_id !== null],
                'last_movement_at_utc' => $database->table('attendance_events')->where('user_id', $actor->id)->max('occurred_at_utc'),
                'overtime_allowed' => $open === null && $this->clock->overtimeAllowed($actor->id, $now),
            ];
        });
    }

    public function sessions(Session $session, array $query): array
    {
        $query = $this->listQuery($query);

        return $this->access->asStaffViewer($session, fn (object $viewer): array => $this->list($viewer, $query));
    }

    public function sessionsForOwner(Session $session, array $query): array
    {
        $query = $this->listQuery($query);

        return $this->access->asOwner($session, fn (object $viewer): array => $this->list($viewer, $query));
    }

    public function day(Session $session, array $query): array
    {
        $query = $this->dayQuery($query);

        return $this->access->asStaffViewer($session, fn (object $viewer): array => $this->summary($viewer, $query));
    }

    public function dayForOwner(Session $session, array $query): array
    {
        $query = $this->dayQuery($query);

        return $this->access->asOwner($session, fn (object $viewer): array => $this->summary($viewer, $query));
    }

    /** D-122 monthly summary of one person, built from the same day reads; future work dates are not listed. */
    public function month(Session $session, array $query): array
    {
        $query = $this->monthQuery($query);

        return $this->access->asStaffViewer($session, fn (object $viewer): array => $this->monthly($viewer, $query));
    }

    public function monthForOwner(Session $session, array $query): array
    {
        $query = $this->monthQuery($query);

        return $this->access->asOwner($session, fn (object $viewer): array => $this->monthly($viewer, $query));
    }

    /**
     * Internal seam for one consistent export capture. $action($viewer, $now, $day, $month) runs inside one authorized access
     * transaction: the actor stays locked, so a revocation waits for the end, and every plain read sees the same InnoDB
     * snapshot. That snapshot needs REPEATABLE READ, so any other session isolation fails closed before anything is read.
     * $now is the one UTC read instant; $day(workDate, userId) and $month(month, ?userId) are the day and month reads
     * at $now with their own query validation and authorization, and refuse to run once $action has returned.
     */
    public function capture(Session $session, bool $asOwner, callable $action): mixed
    {
        $read = fn (object $viewer): mixed => $this->captured($viewer, $action);

        return $asOwner ? $this->access->asOwner($session, $read) : $this->access->asStaffViewer($session, $read);
    }

    /**
     * The same capture for an ATT6 export request worked without a browser session: AttendanceAccess::asExportRequest
     * authorizes the persisted requester and this claim inside the capture transaction, under the request's role and
     * department ceiling.
     */
    public function captureForRequest(int $requestId, string $token, callable $action): mixed
    {
        return $this->access->asExportRequest($requestId, $token, fn (object $viewer): mixed => $this->captured($viewer, $action));
    }

    /** The one capture core: one REPEATABLE READ snapshot, one read instant, and reads that refuse to outlive it. */
    private function captured(object $viewer, callable $action): mixed
    {
        $database = DB::connection('mariadb');
        if ($database->selectOne('SELECT @@session.tx_isolation AS level')->level !== 'REPEATABLE-READ') {
            throw new RuntimeException('An attendance capture needs REPEATABLE READ for one consistent snapshot.');
        }
        $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $open = true;
        $guard = function () use (&$open): void {
            if (! $open) {
                throw new LogicException('An attendance capture read ran after its capture ended.');
            }
        };
        $day = function (string $workDate, int $userId) use ($viewer, $now, $guard): array {
            $guard();

            return $this->summary($viewer, $this->dayQuery(['work_date' => $workDate, 'user_id' => $userId]), $now);
        };
        $month = function (string $month, ?int $userId) use ($viewer, $now, $guard): array {
            $guard();

            return $this->monthly($viewer, $this->monthQuery(['month' => $month] + ($userId === null ? [] : ['user_id' => $userId])), $now);
        };
        try {
            return $action(clone $viewer, $now, $day, $month);
        } finally {
            $open = false;
        }
    }

    /** The HR adjustment history of one session the viewer may see, oldest first and bounded. */
    public function adjustments(Session $session, array $query): array
    {
        $sessionId = $this->sessionQuery($query);

        return $this->access->asStaffViewer($session, fn (object $viewer): array => $this->history($viewer, $sessionId));
    }

    public function adjustmentsForOwner(Session $session, array $query): array
    {
        $sessionId = $this->sessionQuery($query);

        return $this->access->asOwner($session, fn (object $viewer): array => $this->history($viewer, $sessionId));
    }

    private function history(object $viewer, int $sessionId): array
    {
        // The same scope as a report row, plus a head's own personal history; an unseen session is not confirmed to exist.
        $target = $this->rows($viewer, null)->where('attendance_sessions.id', $sessionId)->first()
            ?? ($viewer->role === 'department_head' ? $this->rows($viewer, $viewer->id)->where('attendance_sessions.id', $sessionId)->first() : null);
        if ($target === null) {
            throw new AuthorizationException(__('attendance.forbidden'));
        }
        $rows = $target->anchor_id === null ? collect() : DB::connection('mariadb')->table('attendance_adjustments')->where('anchor_id', $target->anchor_id)
            ->orderBy('sequence')->limit(self::HISTORY_SIZE)->get();
        $state = fn (object $row, string $side): ?array => $row->{$side.'_status'} === null ? null : [
            'status' => $row->{$side.'_status'}, 'version' => (int) $row->{$side.'_version'}, 'work_date' => $row->{$side.'_work_date'},
            'start_at_utc' => $row->{$side.'_start_at_utc'}, 'end_at_utc' => $row->{$side.'_end_at_utc'},
        ];

        return ['session_id' => (int) $target->id, 'adjustments' => $rows->map(fn (object $row): array => [
            'id' => (int) $row->id, 'sequence' => (int) $row->sequence, 'kind' => $row->kind, 'start_at_utc' => $row->set_start_at_utc,
            'work_date' => $row->set_work_date, 'end_at_utc' => $row->set_end_at_utc, 'reason' => $row->reason,
            'eligible_attestation' => $row->eligible_attestation === null ? null : true, 'actor_user_id' => (int) $row->actor_user_id,
            'before' => $state($row, 'before'), 'after' => $state($row, 'after'), 'created_at' => $row->created_at,
        ])->all()];
    }

    private function list(object $viewer, array $query): array
    {
        $rows = $this->rows($viewer, $query['user_id'])->whereBetween('attendance_sessions.effective_work_date', [$query['from'], $query['to']])
            ->orderByDesc('attendance_sessions.effective_work_date')->orderByDesc('attendance_sessions.effective_start_at_utc')->orderByDesc('attendance_sessions.id')
            ->offset(($query['page'] - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)->get();

        return ['rows' => $rows->take(self::PAGE_SIZE)->map(fn (object $row): array => $this->row($row))->all(),
            'page' => $query['page'], 'has_more' => $rows->count() > self::PAGE_SIZE];
    }

    /** $now: the caller's read instant; a screen read takes its own. */
    private function summary(object $viewer, array $query, ?string $now = null): array
    {
        if ($viewer->role === 'employee' ? ($query['user_id'] ?? $viewer->id) !== $viewer->id : $query['user_id'] === null) {
            throw new AuthorizationException(__('attendance.forbidden'));
        }
        $userId = $query['user_id'] ?? $viewer->id;
        $now ??= DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $rows = $this->rows($viewer, $userId)->where('attendance_sessions.effective_work_date', $query['work_date'])
            ->orderBy('attendance_sessions.effective_start_at_utc')->orderBy('attendance_sessions.id')->get()->map(fn (object $row): array => $this->row($row));
        $total = fn (string $type): int => $rows->where('session_type', $type)->sum('approved_seconds');
        // A department-only view may omit work before/after a transfer; an empty day needs proven dated eligibility, not guesses.
        $proven = $rows->isEmpty() ? $this->provenDepartment($viewer, $userId, $query['work_date'], $now) : null;
        $requirementKnown = ($rows->isNotEmpty() && ($viewer->role !== 'department_head' || $userId === $viewer->id)) || $proven !== null;
        $exempt = $requirementKnown ? $this->exceptions->coversRecordedDepartments($userId, $proven === null ? $rows->pluck('department_id')->all() : [$proven], $query['work_date']) : null;
        // EMP-LEAVE: an approved leave removes the day's requirement like an exemption; recorded hours still count. Off: false.
        $onLeave = $requirementKnown ? LeaveRequests::covers($userId, $query['work_date']) : null;
        $required = $requirementKnown ? ($exempt || $onLeave ? 0 : self::REQUIRED_REGULAR_SECONDS) : null;
        $remaining = $required === null ? null : max(0, $required - $total('regular'));
        $openCount = $rows->where('status', 'open')->count();
        $reviewCount = $rows->where('status', 'pending_review')->count();
        $closed = WorkDate::bounds($query['work_date'])[1]->format('Y-m-d H:i:s.u') <= $now;
        $day = [
            'user_id' => $userId, 'work_date' => $query['work_date'], 'day_closed' => $closed,
            'requirement_known' => $requirementKnown, 'required_regular_seconds' => $required, 'day_exempt' => $exempt,
            'day_on_leave' => $onLeave, 'proven_department_id' => $proven,
            'regular_seconds' => $total('regular'), 'overtime_seconds' => $total('overtime'),
            'remaining_regular_seconds' => $remaining, 'regular_deficit_seconds' => $closed && $openCount === 0 && $reviewCount === 0 ? $remaining : null,
            'open_sessions' => $openCount, 'pending_review_sessions' => $reviewCount,
            'sessions' => $rows->all(),
        ];

        return ['status' => self::status($day)] + $day;
    }

    /**
     * The one interpretation of a day read for every report: null figures stay undetermined, never a shortfall or complete.
     * no_registration is only a closed empty day proven required; no_visible_record is an empty day whose requirement is unknown.
     * An approved leave day reports the existing not-required status; day_on_leave tells it apart from an exemption.
     */
    private static function status(array $day): string
    {
        return match (true) {
            $day['sessions'] === [] && ! $day['requirement_known'] => 'no_visible_record',
            ! $day['requirement_known'] => 'partial_view',
            $day['day_exempt'] === true || $day['day_on_leave'] === true => 'exempt',
            $day['regular_deficit_seconds'] === null => 'pending',
            $day['sessions'] === [] => 'no_registration',
            $day['regular_deficit_seconds'] > 0 => 'deficit',
            default => 'complete',
        };
    }

    /**
     * The historical department proving an empty closed day required. A head concludes about another person only inside the
     * head's own department and only when that person has no session anywhere on the date; otherwise its view is partial.
     */
    private function provenDepartment(object $viewer, int $userId, string $workDate, string $now): ?int
    {
        // required() already selects (user_id, department_id), and value() would return its first column; read the named one.
        $department = $this->eligibility->required($workDate, $now)->where('c.user_id', $userId)->first()?->department_id;
        if ($department === null || ($viewer->role === 'department_head' && $userId !== $viewer->id && ((int) $department !== $viewer->department_id
            || DB::connection('mariadb')->table('attendance_sessions')->where('user_id', $userId)->where('effective_work_date', $workDate)->exists()))) {
            return null;
        }

        return (int) $department;
    }

    /**
     * Each day is the day read itself, so the month can never disagree with it. Recorded hours always add up. Requirement
     * figures cover closed days only: the known subtotals add the closed days whose obligation is settled, and the complete
     * totals stay null while any closed day is unknown or not final, so an unknown day never becomes zero. Proven required
     * and no-registration days count closed proven dates only. A head's department-only view adds no target or deficit.
     * Every day of the month is read at one instant.
     */
    private function monthly(object $viewer, array $query, ?string $now = null): array
    {
        $now ??= DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $today = WorkDate::of(new DateTimeImmutable($now, new DateTimeZone('UTC')));
        $counts = array_fill_keys(['complete', 'deficit', 'no_registration', 'pending', 'exempt', 'partial_view', 'no_visible_record'], 0);
        $totals = ['regular_seconds' => 0, 'overtime_seconds' => 0, 'adjusted_sessions' => 0, 'auto_closed_sessions' => 0];
        $coverage = ['closed_days' => 0, 'known_days' => 0, 'unknown_days' => 0, 'required_days' => 0, 'not_recorded_days' => 0,
            'known_required_regular_seconds' => 0, 'known_regular_deficit_seconds' => 0];
        $days = [];
        for ($date = new DateTimeImmutable($query['month'].'-01'); $date->format('Y-m') === $query['month'] && $date->format('Y-m-d') <= $today; $date = $date->modify('+1 day')) {
            $day = $this->summary($viewer, ['work_date' => $date->format('Y-m-d'), 'user_id' => $query['user_id']], $now);
            $counts[$day['status']]++;
            $totals['regular_seconds'] += $day['regular_seconds'];
            $totals['overtime_seconds'] += $day['overtime_seconds'];
            $totals['adjusted_sessions'] += count(array_filter($day['sessions'], fn (array $row): bool => $row['adjusted']));
            $totals['auto_closed_sessions'] += count(array_filter($day['sessions'], fn (array $row): bool => $row['auto_closed']));
            if ($day['day_closed']) {
                $coverage['closed_days']++;
                $settled = $day['requirement_known'] && $day['regular_deficit_seconds'] !== null;
                $coverage['known_days'] += (int) $settled;
                $coverage['unknown_days'] += (int) ! $day['requirement_known'];
                $coverage['required_days'] += (int) ($settled && $day['required_regular_seconds'] > 0);
                $coverage['not_recorded_days'] += (int) ($day['status'] === 'no_registration');
                $coverage['known_required_regular_seconds'] += $settled ? $day['required_regular_seconds'] : 0;
                $coverage['known_regular_deficit_seconds'] += $settled ? $day['regular_deficit_seconds'] : 0;
            }
            $days[] = ['work_date' => $day['work_date'], 'status' => $day['status'], 'proven_department_id' => $day['proven_department_id'],
                'regular_seconds' => $day['regular_seconds'], 'overtime_seconds' => $day['overtime_seconds'],
                'regular_deficit_seconds' => $day['regular_deficit_seconds'], 'sessions' => count($day['sessions'])];
        }
        $complete = $coverage['known_days'] === $coverage['closed_days'];

        return ['user_id' => $query['user_id'] ?? $viewer->id, 'month' => $query['month'], 'through_work_date' => $days === [] ? null : end($days)['work_date'],
            'days_by_status' => $counts] + $totals + $coverage + [
                'required_regular_seconds' => $complete ? $coverage['known_required_regular_seconds'] : null,
                'regular_deficit_seconds' => $complete ? $coverage['known_regular_deficit_seconds'] : null,
                'days' => $days,
            ];
    }

    private function rows(object $viewer, ?int $userId): Builder
    {
        $root = DB::connection('mariadb')->table('attendance_sessions');
        // Personal history is distinct from the department report: never widen the report with an OR creator fallback.
        $sessions = $viewer->role === 'department_head' && $userId === $viewer->id
            ? $root->where('attendance_sessions.user_id', $viewer->id) : $this->access->visible($root, $viewer);
        if ($userId !== null) {
            $sessions->where('attendance_sessions.user_id', $userId);
        }

        return $sessions->select([
            'attendance_sessions.id', 'attendance_sessions.user_id', 'attendance_sessions.department_id', 'attendance_sessions.work_date',
            'attendance_sessions.effective_work_date', 'attendance_sessions.session_type', 'attendance_sessions.status', 'attendance_sessions.opened_at_utc',
            'attendance_sessions.effective_start_at_utc', 'attendance_sessions.original_end_at_utc', 'attendance_sessions.effective_end_at_utc',
            'attendance_sessions.auto_closed_at_utc', 'attendance_sessions.anchor_id', 'attendance_sessions.version',
        ]);
    }

    /** Effective values come first for the existing fields; the original movement facts stay alongside. */
    private function row(object $row): array
    {
        if ($row->effective_end_at_utc !== null && $row->effective_end_at_utc <= $row->effective_start_at_utc) {
            throw new RuntimeException('Attendance session interval is inconsistent.');
        }

        return [
            'id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'department_id' => (int) $row->department_id, 'work_date' => $row->effective_work_date,
            'session_type' => $row->session_type, 'status' => $row->status, 'opened_at_utc' => $row->effective_start_at_utc, 'closed_at_utc' => $row->effective_end_at_utc,
            'auto_closed' => $row->auto_closed_at_utc !== null, 'version' => (int) $row->version,
            // Whole seconds, rounded down, so the day total is exactly the sum of its rows.
            'approved_seconds' => AttendanceIntervals::approvedSeconds($row->status, $row->effective_start_at_utc, $row->effective_end_at_utc),
            'adjusted' => $row->anchor_id !== null, 'original_work_date' => $row->work_date, 'original_opened_at_utc' => $row->opened_at_utc,
            'original_closed_at_utc' => $row->original_end_at_utc, 'auto_closed_at_utc' => $row->auto_closed_at_utc,
        ];
    }

    private function listQuery(array $query): array
    {
        $this->only($query, ['from', 'to'], ['user_id', 'page']);
        $from = $this->workDate($query['from']);
        $to = $this->workDate($query['to']);
        $days = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
        if ($days < 0 || $days >= self::MAX_DAYS) {
            $this->invalid();
        }
        $page = $this->positive($query['page'] ?? 1);

        return ['from' => $from, 'to' => $to, 'page' => $page <= 1000 ? $page : $this->invalid(),
            'user_id' => array_key_exists('user_id', $query) ? $this->positive($query['user_id']) : null];
    }

    private function dayQuery(array $query): array
    {
        $this->only($query, ['work_date'], ['user_id']);

        return ['work_date' => $this->workDate($query['work_date']),
            'user_id' => array_key_exists('user_id', $query) ? $this->positive($query['user_id']) : null];
    }

    private function monthQuery(array $query): array
    {
        $this->only($query, ['month'], ['user_id']);
        if (! is_string($query['month']) || preg_match('/\A[1-9][0-9]{3}-(0[1-9]|1[0-2])\z/', $query['month']) !== 1) {
            $this->invalid();
        }
        $this->workDate($query['month'].'-01');

        return ['month' => $query['month'], 'user_id' => array_key_exists('user_id', $query) ? $this->positive($query['user_id']) : null];
    }

    private function sessionQuery(array $query): int
    {
        $this->only($query, ['session_id'], []);

        return $this->positive($query['session_id']);
    }

    private function only(array $query, array $required, array $optional): void
    {
        if (array_diff($required, array_keys($query)) !== [] || array_diff(array_keys($query), [...$required, ...$optional]) !== []) {
            $this->invalid();
        }
    }

    private function workDate(mixed $value): string
    {
        if (is_string($value)) {
            try {
                WorkDate::bounds($value);

                return $value;
            } catch (InvalidArgumentException) {
            }
        }
        $this->invalid();
    }

    private function positive(mixed $value): int
    {
        if (is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1) {
            return (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : $this->invalid();
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['attendance' => [__('attendance.range_invalid')]]);
    }
}
