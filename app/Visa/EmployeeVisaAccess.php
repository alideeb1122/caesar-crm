<?php

namespace App\Visa;

use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * The current active VISA employee only. D-091 lets the reservations head create records,
 * but explicitly not the visa head; HR and the Owner never create visa requests.
 */
final class EmployeeVisaAccess
{
    public function __construct(private readonly StaffSessions $sessions) {}

    /** Runs $action(user) inside the locked staff session transaction after a fresh role/department check. */
    public function asEmployee(Session $session, callable $action): mixed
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
        if ($role === null || $department === null || (int) $role->is_system !== 1 || $role->key !== 'employee'
            || $department->code !== 'VISA' || $department->status !== 'active') {
            throw new AuthorizationException(__('visa_request.forbidden'));
        }
    }
}
