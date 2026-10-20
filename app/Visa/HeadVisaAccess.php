<?php

namespace App\Visa;

use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/** The current active VISA department head only; HR, the Owner and employees never review visa entries. */
final class HeadVisaAccess
{
    public function __construct(private readonly StaffSessions $sessions) {}

    /** Runs $action(user) inside the locked staff session transaction after a fresh role/department check. */
    public function asHead(Session $session, callable $action): mixed
    {
        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($action): mixed {
            $this->authorize($user);

            return $action($user);
        });
    }

    private function authorize(object $user): void
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['is_system', 'key']);
        $department = $database->table('departments')->where('id', $user->current_department_id)->sharedLock()->first(['code', 'status']);
        if ($role === null || $department === null || (int) $role->is_system !== 1 || $role->key !== 'department_head'
            || $department->code !== 'VISA' || $department->status !== 'active') {
            throw new AuthorizationException(__('visa_entry.forbidden'));
        }
    }
}
