<?php

namespace App\Announcements;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ADMIN-ANNOUNCEMENTS policy (D-057, D-089). The viewer comes from the locked current session, never from a form field. The
 * Owner publishes to the company or one active department and manages every announcement; HR publishes to the company only;
 * a department head publishes to their own department only. Like calendar events (D-265/D-266), anyone other than the Owner
 * manages only what they published while they still hold that role, and a head only while still in that department. Every
 * staff role reads its own received, active announcements; reading never grants management, and management never shows a
 * withdrawn announcement to its recipients.
 */
final class AnnouncementAccess
{
    public const PUBLISHERS = ['owner', 'hr', 'department_head'];

    public function __construct(
        private readonly StaffSessions $staff,
        private readonly OwnerSessions $owners,
    ) {}

    public function asStaff(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): mixed => $action(
            $this->viewer($user) ?? throw new AuthorizationException(__('announcements.forbidden'))));
    }

    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $user): mixed => $action(
            $this->viewer($user) ?? throw new AuthorizationException(__('announcements.forbidden'))));
    }

    /** The viewer for an eligible account, or null. Callers hold the account row lock. */
    public function viewer(object $user): ?object
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['key', 'is_system']);
        $department = $user->current_department_id === null ? null : $database->table('departments')
            ->where('id', $user->current_department_id)->sharedLock()->first(['id', 'code', 'status']);
        if ($role === null || (int) $role->is_system !== 1 || ! self::eligible($role->key, $department)) {
            return null;
        }

        return (object) ['id' => (int) $user->id, 'role' => $role->key, 'role_id' => (int) $user->current_role_id,
            'department_id' => $department === null ? null : (int) $department->id];
    }

    /** The role and department rule alone, shared by viewer() and the staff menu's presentation-only link. */
    public static function eligible(?string $role, ?object $department): bool
    {
        if ($role === 'owner') {
            return true;
        }

        return ($department->status ?? null) === 'active' && (in_array($role, ['employee', 'department_head'], true)
            || ($role === 'hr' && ($department->code ?? null) === 'HR'));
    }

    public static function publishes(object $viewer): bool
    {
        return in_array($viewer->role, self::PUBLISHERS, true);
    }

    /**
     * The audience the viewer may publish to, from the submitted choice: [audience, department id or null]. A head's own
     * department is forced, never read from the request; an Owner's department must be active now.
     */
    public function audience(object $viewer, ?string $audience, ?int $departmentId): array
    {
        if ($viewer->role === 'department_head') {
            return ['department', $viewer->department_id];
        }
        if ($viewer->role === 'hr') {
            return ['company', null];
        }
        if ($viewer->role !== 'owner') {
            throw new AuthorizationException(__('announcements.forbidden'));
        }
        if ($audience === 'company') {
            return ['company', null];
        }
        $active = $departmentId !== null && DB::connection('mariadb')->table('departments')->where('id', $departmentId)
            ->where('status', 'active')->sharedLock()->exists();
        if ($audience !== 'department' || ! $active) {
            throw ValidationException::withMessages(['department_id' => __('announcements.department_invalid')]);
        }

        return ['department', $departmentId];
    }

    public function canManage(object $viewer, object $announcement): bool
    {
        return $viewer->role === 'owner' || ((int) $announcement->creator_user_id === $viewer->id && $announcement->creator_role === $viewer->role
            && in_array($viewer->role, ['hr', 'department_head'], true)
            && ($viewer->role !== 'department_head' || (int) $announcement->creator_department_id === $viewer->department_id));
    }

    /** Restricts announcements (alias a) to those the viewer manages, before any detail is read. */
    public function managed(Builder $announcements, object $viewer): Builder
    {
        if ($viewer->role === 'owner') {
            return $announcements;
        }
        if (! in_array($viewer->role, ['hr', 'department_head'], true)) {
            return $announcements->whereRaw('1 = 0');
        }

        return $announcements->where('a.creator_user_id', $viewer->id)->where('a.creator_role', $viewer->role)
            ->when($viewer->role === 'department_head', fn (Builder $query) => $query->where('a.creator_department_id', $viewer->department_id));
    }

    /** Restricts announcements (alias a) to the viewer's own received, active ones; a withdrawn one is gone for its recipients. */
    public function received(Builder $announcements, object $viewer): Builder
    {
        return $announcements->join('announcement_recipients as r', 'r.announcement_id', '=', 'a.id')
            ->where('r.recipient_user_id', $viewer->id)->where('a.status', 'active');
    }
}
