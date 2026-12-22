<?php

namespace App\Argo;

use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * ARGO-INCIDENT-TICKETS (D-288): who may report and follow Argo incident tickets. Only the current active system
 * department_head of the active RESERVATIONS department, resolved from the locked current account on every read and command,
 * never from a submitted role, department or user ID. Employees, HR, other departments' heads and the Owner have no access
 * and no menu entry; a transfer or a role change ends access at the next request.
 *
 * CRM-V5-22: the department's active system employees may submit internal reports to those heads (asEmployee) and nothing
 * else; asHead is unchanged, so an employee never reaches a ticket, a setting or a mailbox.
 */
final class ArgoAccess
{
    public const DEPARTMENT = 'RESERVATIONS';

    public function __construct(private readonly StaffSessions $staff) {}

    /** Presentation only (menu entry, reminder script); every service call checks again through asHead. */
    public static function eligible(?string $role, ?object $department): bool
    {
        return $role === 'department_head' && ($department->code ?? null) === self::DEPARTMENT && ($department->status ?? null) === 'active';
    }

    /** Presentation only (the employee's report menu entry); ArgoReports checks again through asEmployee. */
    public static function reports(?string $role, ?object $department): bool
    {
        return $role === 'employee' && ($department->code ?? null) === self::DEPARTMENT && ($department->status ?? null) === 'active';
    }

    /**
     * $action($head) inside the staff session transaction, the account row locked. $head carries the account's id, code,
     * names, preferred locale and verified email (or null), the role row and the department (id, code), all read from the
     * locked rows. A write locks the department row for update, so every recipient change of one department is serialized.
     */
    public function asHead(Session $session, callable $action, bool $write = false): mixed
    {
        return $this->as($session, self::eligible(...), 'argo.forbidden', $action, $write);
    }

    /** $action($employee), the same shape as $head, for an active RESERVATIONS employee's own internal reports. */
    public function asEmployee(Session $session, callable $action): mixed
    {
        return $this->as($session, self::reports(...), 'argo_reports.forbidden', $action);
    }

    private function as(Session $session, callable $allowed, string $refusal, callable $action, bool $write = false): mixed
    {
        return $this->staff->transactionAsCurrent($session, function (object $user) use ($allowed, $refusal, $action, $write): mixed {
            $database = DB::connection('mariadb');
            $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['key', 'is_system']);
            $department = $user->current_department_id === null ? null : $database->table('departments')->where('id', $user->current_department_id);
            $department = $department === null ? null : ($write ? $department->lockForUpdate() : $department->sharedLock())->first(['id', 'code', 'status']);
            if ($role === null || (int) $role->is_system !== 1 || ! $allowed($role->key, $department)) {
                throw new AuthorizationException(__($refusal));
            }

            return $action((object) [
                'id' => (int) $user->id, 'account_code' => (string) $user->account_code, 'role_id' => (int) $user->current_role_id,
                'name_ar' => (string) $user->display_name_ar, 'name_en' => (string) $user->display_name_en,
                'locale' => in_array($user->preferred_locale ?? null, ['ar', 'en'], true) ? $user->preferred_locale : 'ar',
                'email' => $user->recovery_email !== null && $user->recovery_email_verified_at !== null ? strtolower((string) $user->recovery_email) : null,
                'department_id' => (int) $department->id,
            ]);
        });
    }
}
