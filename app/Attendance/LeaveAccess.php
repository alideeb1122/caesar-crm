<?php

namespace App\Attendance;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * EMP-LEAVE policy (D-069, D-085, D-020). The viewer comes from the locked current account, never from a form field, with
 * AttendanceAccess's role rules: an Employee or head of an active department, HR only inside the HR department, the Owner
 * in the Owner area. Only an Employee submits, and sees only their own requests. A head sees and decides the requests
 * submitted from their current department (the department recorded on the request, never another one). HR sees every
 * request and decides only those a head approved. The Owner sees every request and may decide finally while it is pending
 * at either stage. Nobody decides their own request, and nobody decides a request that is no longer pending.
 */
final class LeaveAccess
{
    private const STAFF = ['employee', 'department_head', 'hr'];

    public function __construct(private readonly StaffSessions $staff, private readonly OwnerSessions $owners) {}

    public function asStaff(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): mixed => $action($this->viewer($user, self::STAFF)));
    }

    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $user): mixed => $action($this->viewer($user, ['owner'])));
    }

    /** The role and department rule alone, for the presentation-only link on the attendance page. */
    public static function eligible(?string $role, ?object $department): bool
    {
        if ($role === 'owner') {
            return true;
        }

        return ($department->status ?? null) === 'active' && (in_array($role, ['employee', 'department_head'], true)
            || ($role === 'hr' && ($department->code ?? null) === 'HR'));
    }

    public static function submits(object $viewer): bool
    {
        return $viewer->role === 'employee';
    }

    /** The decision the viewer may take on this request now: head, hr, owner, or null. */
    public static function stage(object $viewer, object $request): ?string
    {
        if ((int) $request->user_id === $viewer->id) {
            return null;
        }

        return match (true) {
            $viewer->role === 'department_head' && $request->status === 'pending_head' && (int) $request->department_id === $viewer->department_id => 'head',
            $viewer->role === 'hr' && $request->status === 'pending_hr' => 'hr',
            $viewer->role === 'owner' && in_array($request->status, ['pending_head', 'pending_hr'], true) => 'owner',
            default => null,
        };
    }

    /** Restricts employee_leave_requests (alias l) to what the viewer may see, before any detail is read. */
    public function visible(Builder $requests, object $viewer): Builder
    {
        return match ($viewer->role) {
            'owner', 'hr' => $requests,
            'department_head' => $requests->where('l.department_id', $viewer->department_id),
            default => $requests->where('l.user_id', $viewer->id),
        };
    }

    /** The statuses waiting for this viewer's decision. */
    public static function waiting(object $viewer): array
    {
        return match ($viewer->role) {
            'department_head' => ['pending_head'],
            'hr' => ['pending_hr'],
            'owner' => ['pending_head', 'pending_hr'],
            default => [],
        };
    }

    private function viewer(object $user, array $roles): object
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['key', 'is_system']);
        $department = $user->current_department_id === null ? null : $database->table('departments')
            ->where('id', $user->current_department_id)->sharedLock()->first(['id', 'code', 'status']);
        if ($role === null || (int) $role->is_system !== 1 || ! in_array($role->key, $roles, true) || ! self::eligible($role->key, $department)) {
            throw new AuthorizationException(__('attendance.forbidden'));
        }

        return (object) ['id' => (int) $user->id, 'role' => $role->key, 'role_id' => (int) $user->current_role_id,
            'department_id' => $department === null ? null : (int) $department->id];
    }
}
