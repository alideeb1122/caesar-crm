<?php

namespace App\Calendar;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * S-12-CAL3 read-only screen data: the current calendar viewer and the bounded recipient choices of the publishing form.
 * Every read rechecks the real session through CalendarAccess; nothing here writes or grants a permission. The choices only
 * mirror the eligibility CalendarAudience locks again inside the command, so a stale or forged choice is still refused there.
 * Labels are local names with account or department codes; an identifier is never an authority.
 */
final class CalendarScreens
{
    public const PER_PAGE = 25;

    public const KINDS = ['departments', 'users'];

    private const PUBLISHERS = ['owner', 'hr', 'department_head'];

    public function __construct(private readonly CalendarAccess $access) {}

    /** The current calendar viewer, for presentation choices only (whether to show the publishing actions). */
    public function viewer(Session $session, bool $asOwner): object
    {
        return $this->as($session, $asOwner, fn (object $viewer): object => $viewer);
    }

    /** One page of active choices of $kind within the viewer's publishing scope; a head only sees its own department. */
    public function options(Session $session, bool $asOwner, string $kind, string $search, int $page): LengthAwarePaginator
    {
        return $this->as($session, $asOwner, function (object $viewer) use ($kind, $search, $page): LengthAwarePaginator {
            $this->publisher($viewer);
            $query = $this->query($viewer, $kind);
            if ($search !== '') {
                $like = '%'.addcslashes($search, '\\%_').'%';
                [$ar, $en, $code] = $kind === 'users' ? ['u.display_name_ar', 'u.display_name_en', 'u.account_code'] : ['d.name_ar', 'd.name_en', 'd.code'];
                $query->where(fn (Builder $match) => $match->where($ar, 'like', $like)->orWhere($en, 'like', $like)->orWhere($code, 'like', $like));
            }

            return $query->paginate(self::PER_PAGE, ['*'], 'page', $page);
        });
    }

    /**
     * Labels for already chosen identifiers (old input or a managed event), under the same scope as options(); an identifier
     * outside it stays unlabelled, so a submitted identifier never reveals a name the viewer could not have chosen.
     *
     * @return array{departments: array<int, object>, users: array<int, object>}
     */
    public function chosen(Session $session, bool $asOwner, array $departmentIds, array $userIds): array
    {
        return $this->as($session, $asOwner, function (object $viewer) use ($departmentIds, $userIds): array {
            $this->publisher($viewer);
            $chosen = [];
            foreach (['departments' => $departmentIds, 'users' => $userIds] as $kind => $ids) {
                $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, CalendarInput::IDS_MAX);
                $chosen[$kind] = $ids === [] ? [] : $this->query($viewer, $kind)->whereIn($kind === 'users' ? 'u.id' : 'd.id', $ids)
                    ->get()->keyBy(fn (object $row): int => (int) $row->id)->all();
            }

            return $chosen;
        });
    }

    private function query(object $viewer, string $kind): Builder
    {
        $database = DB::connection('mariadb');
        if ($kind === 'departments') {
            return $database->table('departments as d')->where('d.status', 'active')
                ->when($viewer->role === 'department_head', fn (Builder $own) => $own->where('d.id', $viewer->department_id))
                ->orderBy('d.display_order')->orderBy('d.id')->select(['d.id', 'd.code', 'd.name_ar', 'd.name_en']);
        }

        return $database->table('users as u')->join('roles as r', 'r.id', '=', 'u.current_role_id')
            ->leftJoin('departments as d', 'd.id', '=', 'u.current_department_id')
            ->where('u.status', 'active')->where('r.is_system', 1)
            ->where(fn (Builder $eligible) => $eligible->where('r.key', 'owner')->orWhere(fn (Builder $staff) => $staff->where('d.status', 'active')
                ->whereIn('r.key', ['employee', 'department_head', 'hr'])))
            ->when($viewer->role === 'department_head', fn (Builder $own) => $own->where('u.current_department_id', $viewer->department_id))
            ->orderBy('u.account_code')->orderBy('u.id')
            ->select(['u.id', 'u.account_code', 'u.display_name_ar', 'u.display_name_en', 'd.name_ar as department_ar', 'd.name_en as department_en']);
    }

    private function publisher(object $viewer): void
    {
        if (! in_array($viewer->role, self::PUBLISHERS, true)) {
            throw new AuthorizationException(__('calendar.forbidden'));
        }
    }

    private function as(Session $session, bool $asOwner, callable $action): mixed
    {
        return $asOwner ? $this->access->asOwner($session, $action) : $this->access->asStaff($session, $action);
    }
}
