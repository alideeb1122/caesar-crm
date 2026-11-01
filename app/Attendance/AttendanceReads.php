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
 * Authorized attendance reads. Durations are derived from the original movement times: only completed sessions count;
 * open and pending_review sessions count zero, regular and overtime stay separate, and overtime never offsets the D-120
 * regular target. No wages, no "not recorded" days (historical eligibility is not modelled yet), and no event or attempt IDs.
 * Reads never mutate; an overdue open session is reported with its auto close instant until a command or worker closes it.
 */
final class AttendanceReads
{
    public const REQUIRED_REGULAR_SECONDS = 28800;

    private const PAGE_SIZE = 50;

    private const MAX_DAYS = 31;

    public function __construct(private readonly AttendanceAccess $access, private readonly AttendanceClock $clock) {}

    /** The recorder's own state for the clock buttons. */
    public function current(Session $session): array
    {
        return $this->access->asRecorder($session, function (object $actor): array {
            $database = DB::connection('mariadb');
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            $open = $database->table('attendance_sessions')->where('user_id', $actor->id)->where('status', 'open')
                ->first(['id', 'session_type', 'work_date', 'opened_at_utc', 'version']);

            return [
                'server_time_utc' => $now, 'work_date' => WorkDate::of(new DateTimeImmutable($now, new DateTimeZone('UTC'))),
                'open' => $open === null ? null : ['id' => (int) $open->id, 'session_type' => $open->session_type, 'work_date' => $open->work_date,
                    'opened_at_utc' => $open->opened_at_utc, 'version' => (int) $open->version,
                    'auto_close_at_utc' => DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $open->opened_at_utc, new DateTimeZone('UTC'))
                        ->modify('+24 hours')->format('Y-m-d H:i:s.u')],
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

    private function list(object $viewer, array $query): array
    {
        $rows = $this->rows($viewer, $query['user_id'])->whereBetween('attendance_sessions.work_date', [$query['from'], $query['to']])
            ->orderByDesc('attendance_sessions.work_date')->orderByDesc('attendance_sessions.opened_at_utc')->orderByDesc('attendance_sessions.id')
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
        $rows = $this->rows($viewer, $userId)->where('attendance_sessions.work_date', $query['work_date'])
            ->orderBy('attendance_sessions.opened_at_utc')->orderBy('attendance_sessions.id')->get()->map(fn (object $row): array => $this->row($row));
        $total = fn (string $type): int => $rows->where('session_type', $type)->sum('approved_seconds');
        // A department-only view may omit work before/after a transfer; empty days need dated eligibility, not guesses.
        $requirementKnown = $rows->isNotEmpty() && ($viewer->role !== 'department_head' || $userId === $viewer->id);
        $remaining = $requirementKnown ? max(0, self::REQUIRED_REGULAR_SECONDS - $total('regular')) : null;
        $openCount = $rows->where('status', 'open')->count();
        $reviewCount = $rows->where('status', 'pending_review')->count();
        $closed = WorkDate::bounds($query['work_date'])[1]->format('Y-m-d H:i:s.u') <= $now;

        return [
            'user_id' => $userId, 'work_date' => $query['work_date'], 'day_closed' => $closed,
            'requirement_known' => $requirementKnown, 'required_regular_seconds' => $requirementKnown ? self::REQUIRED_REGULAR_SECONDS : null,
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

        return $sessions->leftJoin('attendance_events as ended', 'ended.id', '=', 'attendance_sessions.end_event_id')->select([
            'attendance_sessions.id', 'attendance_sessions.user_id', 'attendance_sessions.department_id', 'attendance_sessions.work_date',
            'attendance_sessions.session_type', 'attendance_sessions.status', 'attendance_sessions.opened_at_utc',
            'attendance_sessions.auto_closed_at_utc', 'attendance_sessions.version', 'ended.occurred_at_utc as closed_at_utc',
        ]);
    }

    private function row(object $row): array
    {
        $seconds = 0;
        if ($row->closed_at_utc !== null) {
            $start = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $row->opened_at_utc, new DateTimeZone('UTC'));
            $end = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $row->closed_at_utc, new DateTimeZone('UTC'));
            if ($end <= $start) {
                throw new RuntimeException('Attendance session interval is inconsistent.');
            }
            // Whole seconds, rounded down, so the day total is exactly the sum of its rows.
            $seconds = $row->status === 'completed' ? $end->getTimestamp() - $start->getTimestamp() - ((int) $end->format('u') < (int) $start->format('u') ? 1 : 0) : 0;
        }

        return [
            'id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'department_id' => (int) $row->department_id, 'work_date' => $row->work_date,
            'session_type' => $row->session_type, 'status' => $row->status, 'opened_at_utc' => $row->opened_at_utc, 'closed_at_utc' => $row->closed_at_utc,
            'auto_closed' => $row->auto_closed_at_utc !== null, 'version' => (int) $row->version, 'approved_seconds' => $seconds,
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
