<?php

namespace App\Attendance;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ATT2-HR read-only screen data for the HR role only: the pending-review queue, one session with its original and effective
 * facts, and the bounded choices of the missing-period form. Every call rechecks the real session through
 * AttendanceAccess::asHrViewer; nothing here writes. People choices are staff accounts by identity, not by attendance rows,
 * so a first-ever missing period (D-277, the current HR role included) can be chosen; only names and codes are exposed.
 */
final class AttendanceHrScreens
{
    public const PER_PAGE = 25;

    private const HISTORY_MAX = 100;

    private const DEPARTMENTS_MAX = 200;

    public function __construct(private readonly AttendanceAccess $access) {}

    /** The HR viewer itself (403 for anyone else). */
    public function viewer(Session $session): object
    {
        return $this->access->asHrViewer($session, fn (object $viewer): object => $viewer);
    }

    /** Sessions awaiting HR review, oldest effective start first, one bounded page with a "more" flag. */
    public function pending(Session $session, int $page): array
    {
        return $this->access->asHrViewer($session, function () use ($page): array {
            $rows = $this->sessions()->where('attendance_sessions.status', 'pending_review')
                ->orderBy('attendance_sessions.effective_start_at_utc')->orderBy('attendance_sessions.id')
                ->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();

            return ['rows' => $rows->take(self::PER_PAGE)->all(), 'page' => $page, 'has_more' => $rows->count() > self::PER_PAGE];
        });
    }

    /** The sessions waiting for HR's review, for the menu. */
    public function waiting(Session $session): int
    {
        return $this->access->asHrViewer($session, fn (): int => $this->sessions()->where('attendance_sessions.status', 'pending_review')->count());
    }

    /**
     * One session in one read transaction: its person and recorded department, its HR adjustments oldest first (bounded,
     * with their total) and the names of their actors, so the page never mixes states. An unknown session is refused.
     *
     * @return array{row: object, history: array<int, array>, total: int, actors: array<int, object>}
     */
    public function detail(Session $session, int $id): array
    {
        return $this->access->asHrViewer($session, function () use ($id): array {
            $database = DB::connection('mariadb');
            $row = $this->sessions()->where('attendance_sessions.id', $id)
                ->addSelect(['attendance_sessions.anchor_origin', 'attendance_sessions.origin_kind'])->first();
            if ($row === null) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $adjustments = $row->anchor_id === null ? collect() : $database->table('attendance_adjustments')->where('anchor_id', $row->anchor_id)
                ->orderBy('sequence')->limit(self::HISTORY_MAX)->get();
            $state = fn (object $entry, string $side): ?array => $entry->{$side.'_status'} === null ? null
                : ['status' => $entry->{$side.'_status'}, 'start_at_utc' => $entry->{$side.'_start_at_utc'}, 'end_at_utc' => $entry->{$side.'_end_at_utc'}];
            $actors = $adjustments->pluck('actor_user_id')->unique()->values()->all();

            return [
                'row' => $row,
                'history' => $adjustments->map(fn (object $entry): array => ['kind' => $entry->kind, 'reason' => $entry->reason,
                    'eligible_attestation' => $entry->eligible_attestation !== null, 'actor_user_id' => (int) $entry->actor_user_id,
                    'before' => $state($entry, 'before'), 'after' => $state($entry, 'after'), 'created_at' => $entry->created_at])->all(),
                'total' => $row->anchor_id === null ? 0 : $database->table('attendance_adjustments')->where('anchor_id', $row->anchor_id)->count(),
                'actors' => $actors === [] ? [] : $database->table('users')->whereIn('id', $actors)
                    ->get(['id', 'account_code', 'display_name_ar', 'display_name_en'])->keyBy(fn (object $user): int => (int) $user->id)->all(),
            ];
        });
    }

    /** Up to 25 staff accounts (any current role but the Owner, with or without attendance), by name or code. */
    public function people(Session $session, string $search, ?int $chosen = null): array
    {
        return $this->access->asHrViewer($session, function () use ($search, $chosen): array {
            $query = $this->staff()->orderBy('users.account_code')->orderBy('users.id')->limit(self::PER_PAGE);
            if ($search !== '') {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $query->where(fn (Builder $match) => $match->where('users.display_name_ar', 'like', $like)->orWhere('users.display_name_en', 'like', $like)
                    ->orWhere('users.account_code', 'like', $like));
            }
            $rows = $query->get(['users.id', 'users.account_code', 'users.display_name_ar', 'users.display_name_en'])->all();
            $person = $chosen === null ? null : $this->staff()->where('users.id', $chosen)
                ->first(['users.id', 'users.account_code', 'users.display_name_ar', 'users.display_name_en']);

            return ['choices' => $rows, 'chosen' => $person];
        });
    }

    /** Every department, archived ones included: a missing period belongs to the department it was worked in. */
    public function departments(Session $session): array
    {
        return $this->access->asHrViewer($session, fn (): array => DB::connection('mariadb')->table('departments')
            ->orderBy('display_order')->orderBy('code')->orderBy('id')->limit(self::DEPARTMENTS_MAX)->get(['id', 'code', 'name_ar', 'name_en', 'status'])->all());
    }

    private function staff(): Builder
    {
        return DB::connection('mariadb')->table('users')->join('roles', 'roles.id', '=', 'users.current_role_id')->where('roles.key', '<>', 'owner');
    }

    private function sessions(): Builder
    {
        return DB::connection('mariadb')->table('attendance_sessions')
            ->join('users', 'users.id', '=', 'attendance_sessions.user_id')->join('departments', 'departments.id', '=', 'attendance_sessions.department_id')
            ->select([
                'attendance_sessions.id', 'attendance_sessions.user_id', 'attendance_sessions.department_id', 'attendance_sessions.session_type',
                'attendance_sessions.status', 'attendance_sessions.version', 'attendance_sessions.work_date', 'attendance_sessions.effective_work_date',
                'attendance_sessions.opened_at_utc', 'attendance_sessions.original_end_at_utc', 'attendance_sessions.auto_closed_at_utc',
                'attendance_sessions.effective_start_at_utc', 'attendance_sessions.effective_end_at_utc', 'attendance_sessions.anchor_id',
                'users.account_code', 'users.display_name_ar', 'users.display_name_en',
                'departments.code as department_code', 'departments.name_ar as department_name_ar', 'departments.name_en as department_name_en',
                'departments.status as department_status',
            ]);
    }
}
