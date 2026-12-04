<?php

namespace App\Complaints;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * EMP-COMPLAINTS policy. The viewer comes from the locked current staff session, never from a form field. Every staff role in
 * an active department (an HR account only in the HR department) may submit and follow its own complaints; only that HR
 * account handles them. HR-WORKSPACE (D-283): the Owner reads every complaint from its own session through asOwner and has
 * no command at all; a department head has no view beyond their own submissions.
 */
final class ComplaintAccess
{
    public function __construct(private readonly StaffSessions $staff, private readonly OwnerSessions $owners) {}

    /** The Owner's read-only view; OwnerSessions proves the active Owner account inside the same transaction. */
    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): mixed => $action((object) ['id' => (int) $owner->id, 'role' => 'owner']));
    }

    public function asSubmitter(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($action): mixed {
            $viewer = $this->viewer($user);

            return $action($viewer !== null && self::submits($viewer->role, $viewer->department)
                ? $viewer : throw new AuthorizationException(__('complaints.forbidden')));
        });
    }

    public function asHandler(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($action): mixed {
            $viewer = $this->viewer($user);

            return $action($viewer !== null && self::handles($viewer->role, $viewer->department)
                ? $viewer : throw new AuthorizationException(__('complaints.forbidden')));
        });
    }

    /** The current HR handler, or null for everyone else; for a count that is simply absent outside HR. */
    public function handler(object $user): ?object
    {
        $viewer = $this->viewer($user);

        return $viewer !== null && self::handles($viewer->role, $viewer->department) ? $viewer : null;
    }

    /** The submit rule alone, shared with the staff menu's presentation-only link. */
    public static function submits(?string $role, ?object $department): bool
    {
        return ($department->status ?? null) === 'active' && (in_array($role, ['employee', 'department_head'], true)
            || ($role === 'hr' && ($department->code ?? null) === 'HR'));
    }

    /** The handling rule alone, shared with the staff menu's presentation-only link. */
    public static function handles(?string $role, ?object $department): bool
    {
        return $role === 'hr' && ($department->status ?? null) === 'active' && ($department->code ?? null) === 'HR';
    }

    /** Callers hold the account row lock. */
    private function viewer(object $user): ?object
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['key', 'is_system']);
        $department = $user->current_department_id === null ? null : $database->table('departments')
            ->where('id', $user->current_department_id)->sharedLock()->first(['id', 'code', 'status']);
        if ($role === null || (int) $role->is_system !== 1) {
            return null;
        }

        return (object) ['id' => (int) $user->id, 'role' => $role->key, 'department' => $department];
    }
}
