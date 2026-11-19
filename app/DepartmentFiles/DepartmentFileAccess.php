<?php

namespace App\DepartmentFiles;

use App\Finance\FinanceWorkspaceAccess;
use App\Identity\OwnerSessions;
use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * FIN-WORKSPACE administrative file policy, narrow and separate from the HR/Owner administrative space of D-058/D-204..D-209.
 * Staff access exists only for the active FINANCE department: an employee reads and changes only the files they created there;
 * the head also reads every file recorded in Finance, never changing another member's file. The Owner reads every department's
 * files and history and changes nothing. A transferred or demoted account loses access at once; its files stay in Finance.
 * Every rule is applied to the root query before any detail is read, and again by each command under the file row lock.
 */
final class DepartmentFileAccess
{
    public function __construct(
        private readonly FinanceWorkspaceAccess $finance,
        private readonly StaffSessions $staff,
        private readonly OwnerSessions $owners,
    ) {}

    /** Runs $action(viewer) for a current Finance employee or head, in the locked staff session transaction. */
    public function asStaff(Session $session, callable $action): mixed
    {
        return $this->finance->asMember($session, $action);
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
     * eligible, active Finance member, rechecked under its row lock with the same active-account rules as a login.
     */
    public function asAccount(int $userId, callable $action): mixed
    {
        $eligible = $this->staff->staff()->where('users.id', $userId);

        return DB::connection('mariadb')->transaction(function () use ($eligible, $action): mixed {
            $user = (clone $eligible)->lockForUpdate()->first();
            $viewer = $user === null ? null : $this->finance->member($user);

            return $action($viewer ?? throw new AuthorizationException(__('department_files.forbidden')));
        }, 1);
    }

    /** Restricts department_files (alias f) to what a staff viewer may read. */
    public function visibleFiles(Builder $files, object $viewer): Builder
    {
        $files->where('f.department_id', $viewer->department_id);

        return $viewer->role === 'department_head' ? $files : $files->where('f.owner_user_id', $viewer->id);
    }

    /** Restricts department_file_folders (alias d) the same way: a head sees the team's folders, an employee their own. */
    public function visibleFolders(Builder $folders, object $viewer): Builder
    {
        $folders->where('d.department_id', $viewer->department_id);

        return $viewer->role === 'department_head' ? $folders : $folders->where('d.owner_user_id', $viewer->id);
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
