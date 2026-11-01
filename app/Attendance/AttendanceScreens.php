<?php

namespace App\Attendance;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * S12-ATT1c read-only screen data: the current attendance viewer, display names for identifiers an authorized read already
 * returned, and the bounded person choices of the history filters. Every call rechecks the real session through
 * AttendanceAccess; nothing here writes or grants a permission. Names and choices only come from people and departments that
 * appear in the attendance rows the viewer may see, so a submitted identifier never reveals an unrelated account.
 */
final class AttendanceScreens
{
    public const PER_PAGE = 25;

    private const IDS_MAX = 100;

    public function __construct(private readonly AttendanceAccess $access) {}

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
    public function names(Session $session, bool $asOwner, bool $personal, array $userIds, array $departmentIds): array
    {
        return $this->as($session, $asOwner, function (object $viewer) use ($personal, $userIds, $departmentIds): array {
            $database = DB::connection('mariadb');
            $userIds = $this->ids($userIds);
            $departmentIds = $this->ids($departmentIds);

            return [
                'users' => $userIds === [] ? [] : $database->table('users')->whereIn('id', $userIds)
                    ->whereIn('id', $this->scope($viewer, $personal)->select('attendance_sessions.user_id'))
                    ->get(['id', 'account_code', 'display_name_ar', 'display_name_en'])->keyBy(fn (object $row): int => (int) $row->id)->all(),
                'departments' => $departmentIds === [] ? [] : $database->table('departments')->whereIn('id', $departmentIds)
                    ->whereIn('id', $this->scope($viewer, $personal)->select('attendance_sessions.department_id'))
                    ->get(['id', 'code', 'name_ar', 'name_en', 'status'])->keyBy(fn (object $row): int => (int) $row->id)->all(),
            ];
        });
    }

    /** Up to 25 people who have attendance rows the viewer may see (everyone for HR and the Owner, the department for a head). */
    public function choices(Session $session, bool $asOwner, string $search): array
    {
        return $this->as($session, $asOwner, function (object $viewer) use ($search): array {
            if ($viewer->role === 'employee') {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $query = DB::connection('mariadb')->table('users')
                ->whereIn('id', $this->scope($viewer, false)->select('attendance_sessions.user_id'))
                ->orderBy('account_code')->orderBy('id')->limit(self::PER_PAGE);
            if ($search !== '') {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $query->where(fn (Builder $match) => $match->where('display_name_ar', 'like', $like)->orWhere('display_name_en', 'like', $like)
                    ->orWhere('account_code', 'like', $like));
            }

            return $query->get(['id', 'account_code', 'display_name_ar', 'display_name_en'])->all();
        });
    }

    private function scope(object $viewer, bool $personal): Builder
    {
        $sessions = DB::connection('mariadb')->table('attendance_sessions');

        return $personal ? $sessions->where('attendance_sessions.user_id', $viewer->id) : $this->access->visible($sessions, $viewer);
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
