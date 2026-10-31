<?php

namespace App\Calendar;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Session eligibility is rechecked on every command/read, never supplied as role or department form fields. */
final class CalendarAccess
{
    public function __construct(private readonly StaffSessions $staff, private readonly OwnerSessions $owners) {}

    public function asStaff(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): mixed => $action($this->viewer($user)));
    }

    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $user): mixed => $action($this->viewer($user)));
    }

    public function publish(object $viewer, array $draft): void
    {
        if (! in_array($viewer->role, ['owner', 'hr', 'department_head'], true)
            || ($viewer->role === 'department_head' && ($draft['audience'] === 'company'
                || ($draft['audience'] === 'departments' && $draft['department_ids'] !== [$viewer->department_id])))) {
            throw new AuthorizationException(__('calendar.forbidden'));
        }
    }

    /**
     * D-265/D-266: the Owner may intervene in any event (the command requires its reason) and may retarget it to any scope.
     * Anyone else only manages an event they created while their current role is still that publishing role. A head must
     * still be in the creation department and the event must still be bounded to it: a demotion, a transfer or an Owner
     * expansion never leaves the head in control. A replacement audience is then checked with publish() as for creation.
     */
    public function manage(object $viewer, object $event): void
    {
        if (! $this->canManage($viewer, $event)) {
            throw new AuthorizationException(__('calendar.manage_forbidden'));
        }
    }

    public function canManage(object $viewer, object $event): bool
    {
        return $viewer->role === 'owner' || ((int) $event->creator_user_id === $viewer->id && $event->creator_role === $viewer->role
            && in_array($viewer->role, ['hr', 'department_head'], true)
            && ($viewer->role !== 'department_head' || ((int) $event->owner_department_id === $viewer->department_id
                && (int) $event->audience_department_id === $viewer->department_id)));
    }

    /** Restricts the root query before any detail or content is returned. Creator visibility never grants edit permission. */
    public function visible(Builder $events, object $viewer): Builder
    {
        if ($viewer->role === 'owner') {
            return $events;
        }

        // A head-bounded event stays inside its department, even for its transferred creator; an Owner expansion clears it.
        return $events->where(fn (Builder $boundary) => $boundary->whereNull('audience_department_id')
            ->orWhere('audience_department_id', $viewer->department_id))
            ->where(fn (Builder $scope) => $scope->where(fn (Builder $creator) => $creator->where('creator_user_id', $viewer->id)
                ->where(fn (Builder $authority) => $authority->where('creator_role', '<>', 'department_head')->orWhereNotNull('audience_department_id')))
                ->orWhere('audience', 'company')
                ->orWhere(fn (Builder $departments) => $departments->where('audience', 'departments')
                    ->whereExists(fn (Builder $target) => $target->selectRaw('1')->from('calendar_event_departments as d')
                        ->whereColumn('d.event_id', 'calendar_events.id')->where('d.department_id', $viewer->department_id)))
                ->orWhere(fn (Builder $users) => $users->where('audience', 'users')
                    ->whereExists(fn (Builder $target) => $target->selectRaw('1')->from('calendar_event_users as u')
                        ->whereColumn('u.event_id', 'calendar_events.id')->where('u.user_id', $viewer->id))));
    }

    private function viewer(object $user): object
    {
        return $this->eligibleViewer($user) ?? throw new AuthorizationException(__('calendar.forbidden'));
    }

    /** The notification center may retain a generic inbox row after calendar eligibility is lost, never its details. */
    public function eligibleViewer(object $user): ?object
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['key', 'is_system']);
        $department = $user->current_department_id === null ? null : $database->table('departments')
            ->where('id', $user->current_department_id)->sharedLock()->first(['id', 'code', 'status']);
        if ($role === null || (int) $role->is_system !== 1 || ! in_array($role->key, ['owner', 'hr', 'department_head', 'employee'], true)
            || ($role->key !== 'owner' && ($department === null || $department->status !== 'active'))
            || ($role->key === 'hr' && $department->code !== 'HR')) {
            return null;
        }

        return (object) ['id' => (int) $user->id, 'role' => $role->key, 'role_id' => (int) $user->current_role_id,
            'department_id' => $department === null ? null : (int) $department->id];
    }
}
