<?php

namespace App\DepartmentFiles;

use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Administrative file policy (FIN-WORKSPACE, DEPARTMENT-FILES-EXPANSION), narrow and separate from the HR/Owner administrative
 * space of D-058/D-204..D-209 and from the Finance inbox and reports. Employees and HR officers manage only their own files in their
 * current department. Department heads, including HR under D-191, also read their team's files. The Owner
 * reads every department's files and history and changes nothing. A transferred or demoted account loses access at once; its
 * files stay in their original department. Every rule is applied to the root query before any detail is read, and again by
 * each command under the file row lock.
 */
final class DepartmentFileAccess
{
    public const DEPARTMENTS = ['FINANCE', 'VISA', 'RESERVATIONS', 'HR'];

    public function __construct(
        private readonly StaffSessions $staff,
        private readonly OwnerSessions $owners,
    ) {}

    /** Runs $action(viewer) for a current eligible staff member, in the locked staff session transaction. */
    public function asStaff(Session $session, callable $action): mixed
    {
        return $this->staff->transactionAsCurrent($session, fn (object $user): mixed => $action(
            $this->member($user) ?? throw new AuthorizationException(__('department_files.forbidden'))));
    }

    /** Runs $action(owner) in the current Owner session transaction; reads only. */
    public function asOwner(Session $session, callable $action): mixed
    {
        return $this->owners->transactionAsCurrent($session, fn (object $owner): mixed => $action((object) [
            'id' => (int) $owner->id, 'role' => 'owner', 'role_id' => (int) $owner->current_role_id,
            'department_id' => $owner->current_department_id === null ? null : (int) $owner->current_department_id,
        ]));
    }

    /**
     * An editor integration call without a browser session (ONLYOFFICE): the account that opened the editor must still be an
     * eligible, active member, rechecked under its row lock with the same active-account rules as a login.
     */
    public function asAccount(int $userId, callable $action): mixed
    {
        $eligible = $this->staff->staff()->where('users.id', $userId);

        return DB::connection('mariadb')->transaction(function () use ($eligible, $action): mixed {
            $user = (clone $eligible)->lockForUpdate()->first();
            $viewer = $user === null ? null : $this->member($user);

            return $action($viewer ?? throw new AuthorizationException(__('department_files.forbidden')));
        }, 1);
    }

    /** The viewer for an eligible current account, or null; never a name, a menu or a submitted field. Callers hold the account row lock. */
    public function member(object $user): ?object
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['is_system', 'key']);
        $department = $user->current_department_id === null ? null : $database->table('departments')
            ->where('id', $user->current_department_id)->sharedLock()->first(['id', 'code', 'status']);
        if ($role === null || $department === null || (int) $role->is_system !== 1 || ! self::eligible($role->key, $department)) {
            return null;
        }

        return (object) ['id' => (int) $user->id, 'role' => $role->key, 'role_id' => (int) $user->current_role_id, 'department_id' => (int) $department->id];
    }

    /** The role and department rule alone, shared by member() and the menu's presentation-only link. */
    public static function eligible(?string $role, ?object $department): bool
    {
        $code = $department->code ?? null;

        return ($department->status ?? null) === 'active' && in_array($code, self::DEPARTMENTS, true)
            && (in_array($role, ['employee', 'department_head'], true) || ($role === 'hr' && $code === 'HR'));
    }

    public static function readsTeam(string $role): bool
    {
        return in_array($role, ['department_head', 'hr'], true);
    }

    /** Restricts department_files (alias f) to what a staff viewer may read. */
    public function visibleFiles(Builder $files, object $viewer): Builder
    {
        $files->where('f.department_id', $viewer->department_id);

        return self::readsTeam($viewer->role) ? $files : $files->where('f.owner_user_id', $viewer->id);
    }

    /** Restricts department_file_folders (alias d) the same way: a head sees the team's folders, an employee their own. */
    public function visibleFolders(Builder $folders, object $viewer): Builder
    {
        $folders->where('d.department_id', $viewer->department_id);

        return self::readsTeam($viewer->role) ? $folders : $folders->where('d.owner_user_id', $viewer->id);
    }

    /** Only the creator, still in the file's department, changes a file; a head reads team files but never edits them. */
    public function canChange(object $viewer, object $file): bool
    {
        return $viewer->role !== 'owner' && (int) $file->owner_user_id === $viewer->id && (int) $file->department_id === $viewer->department_id;
    }

    public function change(object $viewer, object $file): void
    {
        if (! $this->canChange($viewer, $file)) {
            throw new AuthorizationException(__('department_files.change_forbidden'));
        }
    }
}
