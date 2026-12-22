<?php

namespace App\Attendance;

use App\Identity\UserSessionRows;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * EMP-LEAVE first slice (D-056, D-069, D-110): an Employee's request for an inclusive run of work dates with a reason, the
 * head's decision (approve forwards to HR, reject closes with a reason), HR's final decision after the head's approval, and
 * the Owner's exceptional final decision with a reason at either pending stage. Every read and command runs through
 * LeaveAccess in the locked session transaction of its area. A request is accepted only when its first work date starts
 * (06:00 Damascus, WorkDate) at least 24 hours after the server instant, and only when no pending or approved request of the
 * same person shares a work date; the account lock serializes both checks. Each command writes its audit row in the same
 * transaction. While the feature is off (D-110) every entry point refuses as not found and covers() is false, so no report
 * or reminder reads leave rows. No balances, attachments, cancellation, notices or HR routing changes in this slice.
 */
final class LeaveRequests
{
    public const PER_PAGE = 25;

    public const STATUSES = ['pending_head', 'pending_hr', 'approved', 'rejected'];

    /** D-056: the first work date must start at least this long after the request. */
    public const LEAD_SECONDS = 86400;

    /** A technical bound on one request's inclusive length; no approved decision sets a maximum (see EMP_LEAVE.md). */
    public const MAX_DAYS = 366;

    private const COMMAND = 'leave.submit';

    private const OPEN = ['pending_head', 'pending_hr', 'approved'];

    public function __construct(
        private readonly LeaveAccess $access,
        private readonly UserSessionRows $digests,
    ) {}

    public static function enabled(): bool
    {
        return config('employee_leave.enabled') === true;
    }

    /** The requests waiting for this viewer's decision, for the menu; null while employee leave is off. */
    public function waiting(string $area, Session $session): ?int
    {
        return ! self::enabled() ? null : $this->as($area, $session, fn (object $viewer): int => $this->access->visible($this->database()->table('employee_leave_requests as l'), $viewer)
            ->whereIn('l.status', LeaveAccess::waiting($viewer))->where('l.user_id', '<>', $viewer->id)->count());
    }

    /**
     * The viewer's requests, newest first: an Employee's own, a head's department, HR and the Owner everything. 'waiting'
     * keeps only the requests pending at the viewer's own stage; an Employee always sees their whole history.
     *
     * @return array{viewer: object, view: string, items: LengthAwarePaginator, canSubmit: bool, earliestStart: string}
     */
    public function index(string $area, Session $session, string $view, int $page): array
    {
        $this->assertEnabled();

        return $this->as($area, $session, function (object $viewer) use ($view, $page): array {
            $waiting = LeaveAccess::waiting($viewer);
            $view = $waiting !== [] && $view === 'waiting' ? 'waiting' : 'all';
            $items = $this->access->visible($this->database()->table('employee_leave_requests as l'), $viewer)
                ->join('users as u', 'u.id', '=', 'l.user_id')->join('departments as d', 'd.id', '=', 'l.department_id')
                ->leftJoin('users as h', 'h.id', '=', 'l.head_user_id')->leftJoin('users as r', 'r.id', '=', 'l.hr_user_id')
                ->leftJoin('users as o', 'o.id', '=', 'l.owner_user_id')
                ->when($view === 'waiting', fn (Builder $query) => $query->whereIn('l.status', $waiting))
                ->orderByDesc('l.submitted_at')->orderByDesc('l.id')
                ->paginate(self::PER_PAGE, ['l.id', 'l.user_id', 'l.department_id', 'l.start_work_date', 'l.end_work_date', 'l.reason', 'l.status',
                    'l.submitted_at', 'l.head_decision', 'l.head_reason', 'l.head_decided_at', 'l.hr_decision', 'l.hr_reason', 'l.hr_decided_at',
                    'l.owner_decision', 'l.owner_reason', 'l.owner_decided_at', 'u.display_name_ar', 'u.display_name_en', 'u.account_code',
                    'd.name_ar as department_name_ar', 'd.name_en as department_name_en', 'h.display_name_ar as head_name_ar', 'h.display_name_en as head_name_en',
                    'r.display_name_ar as hr_name_ar', 'r.display_name_en as hr_name_en', 'o.display_name_ar as owner_name_ar', 'o.display_name_en as owner_name_en',
                ], 'page', $page);
            $items->setCollection($items->getCollection()->map(function (object $row) use ($viewer): object {
                $row->stage = LeaveAccess::stage($viewer, $row);
                $row->days = self::days($row->start_work_date, $row->end_work_date);

                return $row;
            }));

            return ['viewer' => $viewer, 'view' => $view, 'items' => $items, 'canSubmit' => LeaveAccess::submits($viewer),
                'earliestStart' => self::earliestStart($this->now())];
        });
    }

    /** An Employee submits one request; a repeated submission of the same form returns the first request's id. */
    public function submit(Session $session, mixed $key, array $input): int
    {
        $this->assertEnabled();
        if (! is_string($key) || preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $key) !== 1) {
            throw ValidationException::withMessages(['form' => __('attendance_leave.resubmit')]);
        }
        [$start, $end] = $this->dates($input['start_work_date'] ?? null, $input['end_work_date'] ?? null);
        $reason = $this->reason($input['reason'] ?? null, 'reason', true);

        return $this->access->asStaff($session, function (object $viewer) use ($key, $start, $end, $reason): int {
            if (! LeaveAccess::submits($viewer)) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $hash = $this->digests->digest('caesar:command:'.self::COMMAND.':v1', json_encode([$start, $end, $reason], JSON_THROW_ON_ERROR));
            $database = $this->database();
            $prior = $database->table('command_attempts')->where('actor_user_id', $viewer->id)->where('command_type', self::COMMAND)
                ->where('scope_key', 'new')->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                if (! hash_equals($prior->payload_hash, $hash) || $prior->state !== 'completed' || $prior->result_kind !== 'employee_leave_request') {
                    throw ValidationException::withMessages(['form' => __('attendance_leave.resubmit')]);
                }

                return (int) $prior->result_id;
            }
            $now = $this->now();
            if (! self::leadTimeMet($start, $now)) {
                throw ValidationException::withMessages(['start_work_date' => __('attendance_leave.lead_time')]);
            }
            // The account row is locked for this whole transaction, so two submissions of one person cannot both pass.
            $overlap = $database->table('employee_leave_requests')->where('user_id', $viewer->id)->whereIn('status', self::OPEN)
                ->where('start_work_date', '<=', $end)->where('end_work_date', '>=', $start)->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['start_work_date' => __('attendance_leave.overlap')]);
            }
            $commandId = (int) $database->table('command_attempts')->insertGetId([
                'actor_user_id' => $viewer->id, 'command_type' => self::COMMAND, 'scope_key' => 'new',
                'idempotency_key' => $key, 'payload_hash' => $hash, 'state' => 'processing', 'created_at' => $now,
            ]);
            $id = (int) $database->table('employee_leave_requests')->insertGetId([
                'user_id' => $viewer->id, 'department_id' => $viewer->department_id, 'start_work_date' => $start, 'end_work_date' => $end,
                'reason' => $reason, 'status' => 'pending_head', 'creation_command_id' => $commandId, 'submitted_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit($viewer, 'submitted', $id, $viewer->department_id, null, null,
                ['status' => 'pending_head', 'start_work_date' => $start, 'end_work_date' => $end], $now);
            $database->table('command_attempts')->where('id', $commandId)->update([
                'state' => 'completed', 'result_kind' => 'employee_leave_request', 'result_id' => $id, 'completed_at' => $now,
            ]);

            return $id;
        });
    }

    /**
     * The viewer's decision at their own stage: approve or reject. A rejection always needs a reason, and so does every Owner
     * decision. A request no longer pending at the viewer's stage changes nothing (a repeated or late submission).
     *
     * @return string forwarded, approved, rejected or already
     */
    public function decide(string $area, Session $session, int $id, array $input): string
    {
        $this->assertEnabled();
        $decision = $input['decision'] ?? null;
        if (! in_array($decision, ['approve', 'reject'], true)) {
            throw ValidationException::withMessages(['decision' => __('attendance_leave.decision_invalid')]);
        }

        return $this->as($area, $session, function (object $viewer) use ($id, $decision, $input): string {
            if (LeaveAccess::waiting($viewer) === []) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $database = $this->database();
            $request = $this->access->visible($database->table('employee_leave_requests as l'), $viewer)->where('l.id', $id)->lockForUpdate()
                ->first(['l.id', 'l.user_id', 'l.department_id', 'l.status']);
            if ($request === null) {
                throw new NotFoundHttpException;
            }
            $stage = LeaveAccess::stage($viewer, $request);
            if ($stage === null) {
                return 'already';
            }
            $reason = $this->reason($input['reason'] ?? null, 'reason', $decision === 'reject' || $stage === 'owner');
            $outcome = $decision === 'reject' ? 'rejected' : 'approved';
            $status = $outcome === 'approved' && $stage === 'head' ? 'pending_hr' : $outcome;
            $now = $this->now();
            $updated = $database->table('employee_leave_requests')->where('id', $id)->where('status', $request->status)->update([
                'status' => $status, $stage.'_user_id' => $viewer->id, $stage.'_decision' => $outcome, $stage.'_reason' => $reason,
                $stage.'_decided_at' => $now, 'updated_at' => $now,
            ]);
            if ($updated !== 1) {
                throw new RuntimeException('The leave request changed while locked.');
            }
            $this->audit($viewer, $stage.'_'.$outcome, $id, (int) $request->department_id, $reason, ['status' => $request->status], ['status' => $status], $now);

            return $status === 'pending_hr' ? 'forwarded' : $outcome;
        });
    }

    /**
     * Whether an approved request of the person covers the work date. Always false while the feature is off (D-110): no
     * report, day read or reminder takes leave into account then.
     */
    public static function covers(int $userId, string $workDate): bool
    {
        return self::enabled() && DB::connection('mariadb')->table('employee_leave_requests')->where('user_id', $userId)->where('status', 'approved')
            ->where('start_work_date', '<=', $workDate)->where('end_work_date', '>=', $workDate)->exists();
    }

    /**
     * The one approved-leave rule, as the subquery $leaves: an approved request of the person over the work date. Work date and
     * person are bound values or trusted columns. Callers apply it only while enabled().
     */
    public static function approved(Builder $leaves, Expression|string $workDate, Expression|int $userId): Builder
    {
        return $leaves->selectRaw('1')->from('employee_leave_requests as lv')->where('lv.status', 'approved')
            ->where('lv.start_work_date', '<=', $workDate)->where('lv.end_work_date', '>=', $workDate)->where('lv.user_id', $userId);
    }

    /** D-056: the first work date starts (06:00 Damascus) at least 24 hours after $nowUtc. */
    public static function leadTimeMet(string $startWorkDate, string $nowUtc): bool
    {
        return WorkDate::bounds($startWorkDate)[0] >= AttendanceIntervals::instant($nowUtc)->modify('+'.self::LEAD_SECONDS.' seconds');
    }

    /** The first work date a request submitted at $nowUtc may start on. */
    public static function earliestStart(string $nowUtc): string
    {
        $date = WorkDate::of(AttendanceIntervals::instant($nowUtc)->modify('+'.self::LEAD_SECONDS.' seconds'));

        return self::leadTimeMet($date, $nowUtc) ? $date : (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    }

    /** The inclusive number of work dates of a request. */
    public static function days(string $start, string $end): int
    {
        return (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->format('%r%a') + 1;
    }

    private function as(string $area, Session $session, callable $action): mixed
    {
        return match ($area) {
            'owner' => $this->access->asOwner($session, $action),
            'staff' => $this->access->asStaff($session, $action),
            default => throw new RuntimeException('Unknown leave area.'),
        };
    }

    /** @return array{0: string, 1: string} two valid work dates, in order and within MAX_DAYS */
    private function dates(mixed $start, mixed $end): array
    {
        foreach (['start_work_date' => $start, 'end_work_date' => $end] as $field => $value) {
            try {
                is_string($value) ? WorkDate::bounds($value) : throw new InvalidArgumentException;
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([$field => __('attendance_leave.date_invalid')]);
            }
        }
        if ($end < $start) {
            throw ValidationException::withMessages(['end_work_date' => __('attendance_leave.range_invalid')]);
        }
        if (self::days($start, $end) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['end_work_date' => __('attendance_leave.range_too_long', ['days' => self::MAX_DAYS])]);
        }

        return [$start, $end];
    }

    /** A single-line reason without control characters, at most 1000 characters; null when optional and empty. */
    private function reason(mixed $value, string $field, bool $required): ?string
    {
        $value = is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value)) : '';
        if ($value === '') {
            if ($required) {
                throw ValidationException::withMessages([$field => __('attendance_leave.reason_required')]);
            }

            return null;
        }
        if (mb_strlen($value) > 1000) {
            throw ValidationException::withMessages([$field => __('attendance_leave.reason_too_long')]);
        }

        return $value;
    }

    private function audit(object $viewer, string $event, int $id, ?int $departmentId, ?string $reason, ?array $before, array $after, string $now): void
    {
        $this->database()->table('audit_events')->insert([
            'event_type' => 'attendance.leave_'.$event, 'actor_user_id' => $viewer->id, 'actor_role_id' => $viewer->role_id,
            'actor_department_id' => $viewer->department_id, 'subject_type' => 'employee_leave_request', 'subject_id' => $id, 'department_id' => $departmentId,
            'reason' => $reason, 'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR), 'result' => 'success', 'occurred_at' => $now,
        ]);
    }

    private function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw new NotFoundHttpException;
        }
    }

    private function now(): string
    {
        return $this->database()->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
    }

    private function database(): ConnectionInterface
    {
        return DB::connection('mariadb');
    }
}
