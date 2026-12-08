<?php

namespace App\DepartmentReports;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * DEPARTMENT-DAILY-REPORTS writers and readers, resolved from the locked current account on every read and command, never
 * from a submitted role, department or user ID. A writer is the head of an active department other than HR, or the HR role
 * of the active HR department (D-191: that role is HR's head); employees never write. A writer acts for their own current
 * department only, so a transfer moves their access with them. The Owner reads every sent report and never writes one.
 */
final class DepartmentReportAccess
{
    public function __construct(private readonly StaffSessions $staff, private readonly OwnerSessions $owners) {}

    /** Presentation only (menus and the home entry); every service call checks again through asWriter. */
    public static function writes(?string $role, ?object $department): bool
    {
        return ($department->status ?? null) === 'active'
            && (($role === 'department_head' && ($department->code ?? null) !== 'HR') || ($role === 'hr' && ($department->code ?? null) === 'HR'));
    }

    /**
     * $action($writer) inside the staff session transaction, the account row locked. $writer carries id, role, the current
     * department (id, code, names) and the account's names and code, all read from the locked rows.
     */
    public function asWriter(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($action): mixed {
            $database = DB::connection('mariadb');
            $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['key', 'is_system']);
            $department = $user->current_department_id === null ? null : $database->table('departments')->where('id', $user->current_department_id)
                ->sharedLock()->first(['id', 'code', 'status', 'name_ar', 'name_en']);
            if ($role === null || (int) $role->is_system !== 1 || ! self::writes($role->key, $department)) {
                throw new AuthorizationException(__('department_reports.forbidden'));
            }

            return $action((object) [
                'id' => (int) $user->id, 'role' => $role->key, 'account_code' => (string) $user->account_code,
                'name_ar' => (string) $user->display_name_ar, 'name_en' => (string) $user->display_name_en,
                'department_id' => (int) $department->id, 'department_code' => (string) $department->code,
                'department_ar' => (string) $department->name_ar, 'department_en' => (string) $department->name_en,
            ]);
        });
    }

    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): mixed => $action($owner));
    }
}
