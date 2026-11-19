<?php

namespace App\Finance;

use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * FIN-WORKSPACE: the Finance department's own accounts. Entitlement is the current system role (employee or department
 * head) of the active department whose code is FINANCE, read under lock from the current account on every command or read;
 * never a name, a menu, a submitted field, the HR role or the Owner. Another department's head, HR and the Owner get nothing here.
 */
final class FinanceWorkspaceAccess
{
    public const DEPARTMENT = 'FINANCE';

    public const ROLES = ['employee', 'department_head'];

    public function __construct(private readonly StaffSessions $sessions) {}

    /** Runs $action(viewer) inside the locked staff session transaction after a fresh role/department check. */
    public function asMember(Session $session, callable $action): mixed
    {
        return $this->sessions->transactionAsCurrent($session, fn (object $user): mixed => $action(
            $this->member($user) ?? throw new AuthorizationException(__('finance_inbox.forbidden'))));
    }

    /** The viewer for an eligible current account, or null. Callers must hold the account row lock. */
    public function member(object $user): ?object
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['is_system', 'key']);
        $department = $user->current_department_id === null ? null : $database->table('departments')
            ->where('id', $user->current_department_id)->sharedLock()->first(['id', 'code', 'status']);
        if ($role === null || $department === null || (int) $role->is_system !== 1 || ! in_array($role->key, self::ROLES, true)
            || $department->code !== self::DEPARTMENT || $department->status !== 'active') {
            return null;
        }

        return (object) ['id' => (int) $user->id, 'role' => $role->key, 'role_id' => (int) $user->current_role_id, 'department_id' => (int) $department->id];
    }
}
