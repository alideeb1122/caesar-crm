<?php

namespace App\Finance;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * Who may read or change finance recipients (D-087). Writers and daily readers are the current active system department
 * head of an active department in the reviewed recipient-settings scope (VISA and, for air ticket creation notices,
 * RESERVATIONS; other modules are added with their reviewed integration). Employees and HR never read addresses. The Owner reads every department, never writes.
 */
final class FinanceRouteAccess
{
    /** Department codes whose finance recipients can be managed now. */
    public const DEPARTMENTS = ['VISA', 'RESERVATIONS'];

    public function __construct(private readonly StaffSessions $staff, private readonly OwnerSessions $owners) {}

    /**
     * Runs $action(user, department) in the locked staff session transaction after a fresh role/department check.
     * A write locks the department row for update directly (user -> session -> role -> department), so every change of
     * one department is serialized without upgrading a shared lock.
     */
    public function asHead(Session $session, bool $write, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($write, $action): mixed {
            $database = DB::connection('mariadb');
            $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['is_system', 'key']);
            $department = $database->table('departments')->where('id', $user->current_department_id);
            $department = ($write ? $department->lockForUpdate() : $department->sharedLock())->first(['id', 'code', 'status']);
            if ($role === null || $department === null || (int) $role->is_system !== 1 || $role->key !== 'department_head'
                || ! in_array($department->code, self::DEPARTMENTS, true) || $department->status !== 'active') {
                throw new AuthorizationException(__('finance_recipients.forbidden'));
            }

            return $action($user, $department);
        });
    }

    /** Runs $action(owner) in the current Owner session transaction; read-only use only. */
    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): mixed => $action($owner));
    }
}
