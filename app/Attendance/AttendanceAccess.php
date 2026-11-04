<?php

namespace App\Attendance;

use App\Attendance\Exports\AttendanceExportClaimLost;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Attendance eligibility is resolved from the locked current account on every command or read, never from submitted roles,
 * departments or user IDs. D-172: an active Employee (also inside HR) or the head of an active department records; the HR
 * role and the Owner never record. Viewing is own rows for an Employee, rows recorded in the current department for a head,
 * and everything for HR and the Owner. D-271: only the HR role corrects, through asHr; the Owner observes and never writes.
 */
final class AttendanceAccess
{
    private const RECORDERS = ['employee', 'department_head'];

    private const HR_LOCK_ATTEMPTS = 40;

    public function __construct(private readonly StaffSessions $staff, private readonly OwnerSessions $owners) {}

    public function asRecorder(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): mixed => $action($this->viewer($user, self::RECORDERS)));
    }

    public function asStaffViewer(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): mixed => $action($this->viewer($user, [...self::RECORDERS, 'hr'])));
    }

    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $user): mixed => $action($this->viewer($user, ['owner'])));
    }

    /**
     * D-271: an HR correction, serialized with every other one on the seeded attendance_hr_locks row. StaffSessions refuses
     * a surrounding transaction, so the row is taken right after the reauthenticated actor lock, without waiting: a busy
     * row ends the attempt, releasing the actor, and it is retried. No HR command ever waits for the row while holding its
     * actor, so HR users correcting each other cannot form a lock cycle; recorders never take the row. The action then
     * locks the target user and session itself.
     */
    public function asHr(Session $session, callable $action): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $waiting = false;
            try {
                return $this->staff->transactionAsCurrent($session, function (object $user) use ($action, &$waiting): mixed {
                    $viewer = $this->viewer($user, ['hr']);
                    $waiting = true;
                    DB::connection('mariadb')->table('attendance_hr_locks')->where('name', 'corrections')->lock('for update nowait')->sole();
                    $waiting = false;

                    return $action($viewer);
                });
            } catch (QueryException $error) {
                if (! $waiting || (int) ($error->errorInfo[1] ?? 0) !== 1205 || $attempt >= self::HR_LOCK_ATTEMPTS) {
                    throw $error;
                }
                usleep(random_int(20000, 100000));
            }
        }
    }

    /** HR reads of its own command outcomes; no correction lock. */
    public function asHrViewer(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): mixed => $action($this->viewer($user, ['hr'])));
    }

    /**
     * ATT6 export work for a persisted request, without any browser session. The requester's eligibility query (StaffSessions
     * staff() or OwnerSessions owners(): the same active-account rules as a login) is built before the transaction. Inside it
     * the actor row is locked first and the viewer derived from it as for every read; only then is the request row locked and
     * rechecked: still processing under this claim token with an unexpired lease, and the same role row, role and department
     * it was requested under. The stored role and department are a ceiling: any change ends the request, never widens it.
     * $action($viewer, $request) runs in that transaction.
     */
    public function asExportRequest(int $requestId, string $token, callable $action): mixed
    {
        $database = DB::connection('mariadb');
        $requester = $database->table('attendance_export_requests')->where('id', $requestId)->first(['requester_user_id', 'requester_role']);
        if ($requester === null) {
            throw new AuthorizationException(__('attendance.forbidden'));
        }
        $owner = $requester->requester_role === 'owner';
        $eligible = ($owner ? $this->owners->owners() : $this->staff->staff())->where('users.id', $requester->requester_user_id);

        return $database->transaction(function () use ($database, $eligible, $owner, $requestId, $token, $action): mixed {
            $user = (clone $eligible)->lockForUpdate()->first();
            if ($user === null) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $viewer = $this->viewer($user, $owner ? ['owner'] : [...self::RECORDERS, 'hr']);
            $request = $database->table('attendance_export_requests')->where('id', $requestId)->lockForUpdate()->first();
            $now = $database->selectOne('SELECT UTC_TIMESTAMP(6) AS now')->now;
            if ($request->state !== 'processing' || ! hash_equals((string) $request->claim_token_hash, hash('sha256', $token)) || $request->lease_expires_at <= $now) {
                throw new AttendanceExportClaimLost('The attendance export claim is no longer held.');
            }
            if ((int) $request->requester_user_id !== $viewer->id || (int) $request->requester_role_id !== $viewer->role_id || $request->requester_role !== $viewer->role
                || ($request->requester_department_id === null ? null : (int) $request->requester_department_id) !== $viewer->department_id) {
                throw new AuthorizationException(__('attendance.forbidden'));
            }
            $viewer->exporter = ['user' => ['id' => (int) $user->id, 'account_code' => $user->account_code,
                'display_name_ar' => $user->display_name_ar, 'display_name_en' => $user->display_name_en], 'department_id' => $viewer->department_id];

            return $action($viewer, $request);
        }, 1);
    }

    /**
     * Restricts attendance_sessions before any detail is read. A head sees rows by their recorded historical department only:
     * neither the head's own rows from a previous department nor rows recorded elsewhere by a transferred employee.
     */
    public function visible(Builder $sessions, object $viewer): Builder
    {
        return match ($viewer->role) {
            'owner', 'hr' => $sessions,
            'department_head' => $sessions->where('attendance_sessions.department_id', $viewer->department_id),
            default => $sessions->where('attendance_sessions.user_id', $viewer->id),
        };
    }

    private function viewer(object $user, array $roles): object
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['key', 'is_system']);
        $department = $user->current_department_id === null ? null : $database->table('departments')
            ->where('id', $user->current_department_id)->sharedLock()->first(['id', 'code', 'status']);
        if ($role === null || (int) $role->is_system !== 1 || ! in_array($role->key, $roles, true)
            || ($role->key !== 'owner' && ($department === null || $department->status !== 'active'))
            || ($role->key === 'hr' && $department->code !== 'HR')) {
            throw new AuthorizationException(__('attendance.forbidden'));
        }

        return (object) ['id' => (int) $user->id, 'role' => $role->key, 'role_id' => (int) $user->current_role_id,
            'department_id' => $department === null ? null : (int) $department->id];
    }
}
