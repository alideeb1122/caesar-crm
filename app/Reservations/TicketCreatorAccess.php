<?php

namespace App\Reservations;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * The current active RESERVATIONS employee or department head. D-091 lets the reservations head create records,
 * unlike the visa head; HR, the Owner and other departments never create tickets.
 */
final class TicketCreatorAccess
{
    public const ROLES = ['employee', 'department_head'];

    public function __construct(private readonly StaffSessions $sessions, private readonly OwnerSessions $owners) {}

    /** Runs $action(user) inside the locked staff session transaction after a fresh role/department check. */
    public function asCreator(Session $session, callable $action): mixed
    {
        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($action): mixed {
            $this->authorize($user, self::ROLES);

            return $action($user);
        });
    }

    /** The same fresh locked check limited to the RESERVATIONS department head, who alone corrects saved tickets (S-06-C1). */
    public function asHead(Session $session, callable $action): mixed
    {
        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($action): mixed {
            $this->authorize($user, ['department_head']);

            return $action($user);
        });
    }

    /**
     * The Owner's exceptional ticket reads and corrections (S-06-O1) through the Owner's own locked session, never a staff
     * role. Callers scope nothing by the Owner's department; the Owner never creates tickets or manages suppliers.
     */
    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): mixed => $action($owner));
    }

    private function authorize(object $user, array $roles): void
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['is_system', 'key']);
        $department = $database->table('departments')->where('id', $user->current_department_id)->sharedLock()->first(['code', 'status']);
        if ($role === null || $department === null || (int) $role->is_system !== 1 || ! in_array($role->key, $roles, true)
            || $department->code !== 'RESERVATIONS' || $department->status !== 'active') {
            throw new AuthorizationException(__('reservation_ticket.forbidden'));
        }
    }
}
