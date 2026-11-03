<?php

namespace App\Attendance;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * S12-ATT1c read-only screen data: the current attendance viewer, display names for identifiers an authorized read already
 * returned, and the bounded person choices of the history filters. Every call rechecks the real session through
 * AttendanceAccess; nothing here writes or grants a permission. Names and choices only come from people and departments that
 * appear in the attendance rows the viewer may see, or, for names on one given work date, in the ATT5 proven-required rows
 * the viewer may see on it (a head: by historical department), so a submitted identifier never reveals an unrelated or
 * merely current account. Person choices stay session-based.
 */
final class AttendanceScreens
{
    public const PER_PAGE = 25;

    private const IDS_MAX = 100;

    private const PERIOD_MAX = 31;

    public function __construct(private readonly AttendanceAccess $access, private readonly AttendanceEligibility $eligibility) {}

    /** The current attendance viewer, for presentation choices only (clock panel, history scope and filters). */
    public function viewer(Session $session, bool $asOwner): object
    {
        return $this->as($session, $asOwner, fn (object $viewer): object => $viewer);
    }

    /**
     * Names and codes of users and departments within the viewer's attendance scope; $personal limits a head to its own rows
     * (its personal history may come from an earlier department). Archived departments keep their recorded identity.
     *
     * @return array{users: array<int, object>, departments: array<int, object>}
     */
    public function names(Session $session, bool $asOwner, bool $personal, array $userIds, array $departmentIds, ?string $workDate = null): array
    {
        return $this->as($session, $asOwner, fn (object $viewer): array => $this->scopedNames($viewer, $personal, $userIds, $departmentIds,
            $workDate === null ? [] : [$workDate], null));
    }

    /**
     * Internal export seam: names() for a viewer the caller authorized inside the same transaction, through its proven dates
     * (one month at most) at its read instant. At most 100 identifiers of each kind per call, like names().
     *
     * @return array{users: array<int, object>, departments: array<int, object>}
     */
    public function namesFor(object $viewer, bool $personal, array $userIds, array $departmentIds, array $workDates, string $now): array
    {
        if (count($workDates) > self::PERIOD_MAX) {
            throw new InvalidArgumentException('A report period spans one month at most.');
        }

        return $this->scopedNames($viewer, $personal, $userIds, $departmentIds, $workDates, $now);
    }

    private function scopedNames(object $viewer, bool $personal, array $userIds, array $departmentIds, array $workDates, ?string $now): array
    {
        $database = DB::connection('mariadb');
        $userIds = $this->ids($userIds);
        $departmentIds = $this->ids($departmentIds);

        return [
            'users' => $userIds === [] ? [] : $database->table('users')->whereIn('id', $userIds)
                ->where(fn (Builder $scope) => $this->within($scope, $viewer, $personal, 'user_id', $workDates, $now))
                ->get(['id', 'account_code', 'display_name_ar', 'display_name_en'])->keyBy(fn (object $row): int => (int) $row->id)->all(),
            'departments' => $departmentIds === [] ? [] : $database->table('departments')->whereIn('id', $departmentIds)
                ->where(fn (Builder $scope) => $this->within($scope, $viewer, $personal, 'department_id', $workDates, $now))
                ->get(['id', 'code', 'name_ar', 'name_en', 'status'])->keyBy(fn (object $row): int => (int) $row->id)->all(),
        ];
    }

    /**
     * Up to 25 people who have attendance rows the viewer may see (everyone for HR and the Owner, the department for a head).
     * A report screen passes its period ($workDates, one month at most): people the viewer may see as proven required on one of
     * those closed dates are choosable too, so a person who never registered can be reported. The history filter passes none.
     */
    public function choices(Session $session, bool $asOwner, string $search, array $workDates = []): array
    {
        if (count($workDates) > self::PERIOD_MAX) {
            throw new InvalidArgumentException('A report period spans one month at most.');
        }

        return $this->as($session, $asOwner, function (object $viewer) use ($search, $workDates): array {
            if ($viewer->role === 'employee') {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $query = DB::connection('mariadb')->table('users')
                ->where(fn (Builder $scope) => $this->within($scope, $viewer, false, 'user_id', $workDates))
                ->orderBy('account_code')->orderBy('id')->limit(self::PER_PAGE);
            if ($search !== '') {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $query->where(fn (Builder $match) => $match->where('display_name_ar', 'like', $like)->orWhere('display_name_en', 'like', $like)
                    ->orWhere('account_code', 'like', $like));
            }

            return $query->get(['id', 'account_code', 'display_name_ar', 'display_name_en'])->all();
        });
    }

    /**
     * id in the viewer's session scope ($column: user_id or department_id), or, for the given dates only, in the rows the
     * viewer may see as proven required on those closed dates: exactly the empty-day rows a report can return, nothing date-free.
     */
    private function within(Builder $scope, object $viewer, bool $personal, string $column, array $workDates, ?string $now = null): void
    {
        $database = DB::connection('mariadb');
        $sessions = $database->table('attendance_sessions');
        $sessions = $personal ? $sessions->where('attendance_sessions.user_id', $viewer->id) : $this->access->visible($sessions, $viewer);
        $scope->whereIn('id', $sessions->select('attendance_sessions.'.$column));
        $now = $workDates === [] ? null : ($now ?? $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now);
        foreach ($workDates as $workDate) {
            $required = $personal ? $this->eligibility->required($workDate, $now)->where('c.user_id', $viewer->id)
                : $this->eligibility->visibleRequired($viewer, $workDate, $now);
            $scope->orWhereIn('id', $required->select('c.'.$column));
        }
    }

    private function ids(array $ids): array
    {
        return array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0))), 0, self::IDS_MAX);
    }

    private function as(Session $session, bool $asOwner, callable $action): mixed
    {
        return $asOwner ? $this->access->asOwner($session, $action) : $this->access->asStaffViewer($session, $action);
    }
}
