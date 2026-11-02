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
use RuntimeException;

/**
 * Authorized attendance reads. Durations are derived from the effective times (original movements or HR-sourced values,
 * grouped by the effective work date of D-273): only completed sessions count;
 * open and pending_review sessions count zero, regular and overtime stay separate, and overtime never offsets the D-120
 * regular target. No wages, no "not recorded" days (historical eligibility is not modelled yet), and no event or attempt IDs.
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

    private function summary(object $viewer, array $query): array
    {
        if ($viewer->role === 'employee' ? ($query['user_id'] ?? $viewer->id) !== $viewer->id : $query['user_id'] === null) {
            throw new AuthorizationException(__('attendance.forbidden'));
        }
        $userId = $query['user_id'] ?? $viewer->id;
        $now = DB::connection('mariadb')->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
        $rows = $this->rows($viewer, $userId)->where('attendance_sessions.effective_work_date', $query['work_date'])
            ->orderBy('attendance_sessions.effective_start_at_utc')->orderBy('attendance_sessions.id')->get()->map(fn (object $row): array => $this->row($row));
        $total = fn (string $type): int => $rows->where('session_type', $type)->sum('approved_seconds');
        // A department-only view may omit work before/after a transfer; empty days need dated eligibility, not guesses.
        $requirementKnown = $rows->isNotEmpty() && ($viewer->role !== 'department_head' || $userId === $viewer->id);
        $exempt = $requirementKnown ? $this->exceptions->coversRecordedDepartments($userId, $rows->pluck('department_id')->all(), $query['work_date']) : null;
        $required = $requirementKnown ? ($exempt ? 0 : self::REQUIRED_REGULAR_SECONDS) : null;
        $remaining = $required === null ? null : max(0, $required - $total('regular'));
        $openCount = $rows->where('status', 'open')->count();
        $reviewCount = $rows->where('status', 'pending_review')->count();
        $closed = WorkDate::bounds($query['work_date'])[1]->format('Y-m-d H:i:s.u') <= $now;

        return [
            'user_id' => $userId, 'work_date' => $query['work_date'], 'day_closed' => $closed,
            'requirement_known' => $requirementKnown, 'required_regular_seconds' => $required, 'day_exempt' => $exempt,
            'regular_seconds' => $total('regular'), 'overtime_seconds' => $total('overtime'),
            'remaining_regular_seconds' => $remaining, 'regular_deficit_seconds' => $closed && $openCount === 0 && $reviewCount === 0 ? $remaining : null,
            'open_sessions' => $openCount, 'pending_review_sessions' => $reviewCount,
            'sessions' => $rows->all(),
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
