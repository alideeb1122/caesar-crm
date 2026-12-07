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
 * each command under the file row lock. FIN-DAILY-REPORT adds one group grant: a Finance comprehensive report workbook (a row
 * of finance_daily_reports, or a year's shared workbook in finance_annual_workbooks) is changed by every current Finance
 * employee or head and is kept off the administrative screens.
 */
final class DepartmentFileAccess
{
    public const DEPARTMENTS = ['FINANCE', 'VISA', 'RESERVATIONS', 'HR'];

    /** The Finance roles that share the comprehensive report (FinanceWorkspaceAccess::ROLES; HR and the Owner never). */
    public const FINANCE_DAILY_ROLES = ['employee', 'department_head'];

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

    /** Restricts department_files (alias f) to what a staff viewer may read on the administrative file screens. */
    public function visibleFiles(Builder $files, object $viewer): Builder
    {
        self::withoutFinanceDaily($files->where('f.department_id', $viewer->department_id), 'f');

        return self::readsTeam($viewer->role) ? $files : $files->where('f.owner_user_id', $viewer->id);
    }

    /** Restricts department_file_folders (alias d) the same way: a head sees the team's folders, an employee their own. */
    public function visibleFolders(Builder $folders, object $viewer): Builder
    {
        self::withoutFinanceDailyFolders($folders->where('d.department_id', $viewer->department_id), 'd');

        return self::readsTeam($viewer->role) ? $folders : $folders->where('d.owner_user_id', $viewer->id);
    }

    /**
     * FIN-DAILY-REPORT: the comprehensive report workbooks of the Finance group, for a current Finance employee or head only
     * (department_files alias f). They are reached from the Finance report screens, never from the administrative ones.
     */
    public function financeDailyFiles(Builder $files, object $viewer): Builder
    {
        if (! in_array($viewer->role, self::FINANCE_DAILY_ROLES, true)) {
            return $files->whereRaw('1 = 0');
        }

        // FIN-ANNUAL-WORKBOOK: a year's shared workbook is granted to the same group in the same way as a daily report.
        return $files->where('f.department_id', $viewer->department_id)
            ->where(fn (Builder $held) => $held
                ->whereExists(fn (Builder $report) => $report->from('finance_daily_reports as fdr')->whereColumn('fdr.department_file_id', 'f.id')
                    ->whereColumn('fdr.department_id', 'f.department_id'))
                ->orWhereExists(fn (Builder $workbook) => $workbook->from('finance_annual_workbooks as faw')->whereColumn('faw.department_file_id', 'f.id')
                    ->whereColumn('faw.department_id', 'f.department_id')))
            ->whereExists(fn (Builder $department) => $department->from('departments as fdd')->whereColumn('fdd.id', 'f.department_id')->where('fdd.code', 'FINANCE'));
    }

    /** Leaves the Finance comprehensive report workbooks (daily and annual) out of an administrative file query (department_files alias $alias). */
    public static function withoutFinanceDaily(Builder $files, string $alias): Builder
    {
        return $files->whereNotExists(fn (Builder $report) => $report->from('finance_daily_reports as fdr')->whereColumn('fdr.department_file_id', $alias.'.id'))
            ->whereNotExists(fn (Builder $workbook) => $workbook->from('finance_annual_workbooks as faw')->whereColumn('faw.department_file_id', $alias.'.id'));
    }

    /** Leaves the folders that hold those workbooks out of an administrative folder query (department_file_folders alias $alias). */
    public static function withoutFinanceDailyFolders(Builder $folders, string $alias): Builder
    {
        return $folders->whereNotExists(fn (Builder $held) => $held->from('department_files as fdf')->join('finance_daily_reports as fdr', 'fdr.department_file_id', '=', 'fdf.id')
            ->whereColumn('fdf.folder_id', $alias.'.id'))
            ->whereNotExists(fn (Builder $held) => $held->from('department_files as faf')->join('finance_annual_workbooks as faw', 'faw.department_file_id', '=', 'faf.id')
                ->whereColumn('faf.folder_id', $alias.'.id'));
    }

    /**
     * Only the creator, still in the file's department, changes an administrative file; a head reads team files but never
     * edits them. A Finance comprehensive report is the Finance group's: any current Finance employee or head changes it.
     */
    public function canChange(object $viewer, object $file): bool
    {
        if ($viewer->role === 'owner' || (int) $file->department_id !== $viewer->department_id) {
            return false;
        }

        return (int) $file->owner_user_id === $viewer->id
            || $this->financeDailyFiles(DB::connection('mariadb')->table('department_files as f'), $viewer)->where('f.id', $file->id)->exists();
    }

    public function change(object $viewer, object $file): void
    {
        if (! $this->canChange($viewer, $file)) {
            throw new AuthorizationException(__('department_files.change_forbidden'));
        }
    }
}
