<?php

namespace App\ArgoWorkspace;

use App\Identity\OwnerSessions;
use App\Identity\StaffScope;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * ARGO-SPACE-1: one staff account's Argo grants. A grant joins one active role with exactly the scope that role needs (the
 * company, one branch, or one team of that branch) and may allow extra catalog permissions or deny some of the role's own.
 * Grants never merge: each scope keeps its own permissions, and one person may not hold conflicting permissions (such as
 * raising and approving finance requests) across their grants. Only active staff receive grants; the Owner revokes any.
 * Saving requires a preview of exactly the same grant and the version it was based on.
 */
final class AccessGrants
{
    public function __construct(private readonly OwnerSessions $owners, private readonly AccessLog $log, private readonly StaffScope $scope) {}

    /** Active staff plus inactive holders whose outstanding grants can still be revoked, for the Owner's list. */
    public function staff(): array
    {
        $database = DB::connection('mariadb');
        $counts = $database->table('argo_grants')->where('status', 'active')->groupBy('user_id')->selectRaw('user_id, COUNT(*) AS total')->pluck('total', 'user_id');

        $eligible = $this->activeStaff()->select('users.id');

        return $database->table('users')->where(fn ($query) => $query->whereIn('users.id', $eligible)->orWhereIn('users.id', $counts->keys()))
            ->leftJoin('departments as d', 'd.id', '=', 'users.current_department_id')->orderBy('users.account_code')
            ->get(['users.id', 'users.status', 'users.account_code', 'users.display_name_ar', 'users.display_name_en', 'd.name_ar as department_ar', 'd.name_en as department_en'])
            ->map(function (object $user) use ($counts): object {
                $user->grant_count = (int) ($counts[$user->id] ?? 0);

                return $user;
            })->all();
    }

    /** One account for the grants page: active staff, or anyone who still holds a grant (so it can be revoked). */
    public function person(int $userId): object
    {
        $user = DB::connection('mariadb')->table('users')->where('id', $userId)->first(['id', 'account_code', 'display_name_ar', 'display_name_en', 'status']);
        $active = $user !== null && $this->activeStaff()->where('users.id', $userId)->exists();
        if (! $active && ($user === null || ! DB::connection('mariadb')->table('argo_grants')->where('user_id', $userId)->exists())) {
            throw new NotFoundHttpException;
        }
        $user->active_staff = $active;

        return $user;
    }

    /** @return list<object> the account's grants, active first, with names and effective permissions */
    public function of(int $userId): array
    {
        return DB::connection('mariadb')->table('argo_grants as g')->join('argo_roles as r', 'r.id', '=', 'g.role_id')
            ->leftJoin('argo_branches as b', 'b.id', '=', 'g.branch_id')->leftJoin('argo_teams as t', 't.id', '=', 'g.team_id')
            ->where('g.user_id', $userId)->orderBy('g.status')->orderBy('g.id')
            ->get(['g.*', 'r.name_ar as role_ar', 'r.name_en as role_en', 'r.scope', 'r.status as role_status', 'r.permissions as role_permissions',
                'b.name_ar as branch_ar', 'b.name_en as branch_en', 't.name_ar as team_ar', 't.name_en as team_en'])
            ->map(function (object $grant): object {
                $grant->allow = AccessRows::decode($grant->allow_permissions);
                $grant->deny = AccessRows::decode($grant->deny_permissions);
                $grant->effective = ArgoPermissions::effective(AccessRows::decode($grant->role_permissions), $grant->allow, $grant->deny);

                return $grant;
            })->all();
    }

    /**
     * The submitted grant, its effective permissions, problems and the token its save must echo. A grant edit keeps its
     * role and scope; changing those is a revoke and a new grant.
     *
     * @return array{state: array<string, mixed>, role: ?object, effective: list<string>, problems: list<string>, token: string, version: ?int}
     */
    public function preview(Session $session, int $userId, array $input, ?int $grantId): array
    {
        return $this->owners->transactionAsCurrent($session, function () use ($userId, $input, $grantId): array {
            $row = $grantId === null ? null : $this->grantOf($userId, $grantId);
            $state = $this->submitted($userId, $input, $row);
            [$role, $effective, $problems] = $this->check($state, $grantId);
            $version = $row === null ? null : (int) $row->version;

            return ['state' => $state, 'role' => $role, 'effective' => $effective, 'problems' => array_map([AccessRows::class, 'message'], $problems),
                'version' => $version, 'token' => AccessRows::token('grant', $grantId, $version, $state)];
        });
    }

    public function save(Session $session, int $userId, array $input, ?int $grantId): int
    {
        return $this->owners->transactionAsCurrent($session, function (object $owner) use ($userId, $input, $grantId): int {
            $row = $grantId === null ? null : $this->grantOf($userId, $grantId, AccessRows::id($input['version'] ?? null) ?? -1);
            $state = $this->submitted($userId, $input, $row);
            if (! hash_equals(AccessRows::token('grant', $grantId, $row === null ? null : (int) $row->version, $state), (string) ($input['preview_token'] ?? ''))) {
                throw ValidationException::withMessages(['preview_token' => __('argo_workspace.preview_required')]);
            }

            return $this->apply((int) $owner->id, $grantId, $state, $grantId === null ? 'created' : 'updated', AccessRows::reason($input['reason'] ?? null, true));
        });
    }

    public function revoke(Session $session, int $userId, int $grantId, ?int $version, mixed $reason): void
    {
        $this->owners->transactionAsCurrent($session, function (object $owner) use ($userId, $grantId, $version, $reason): void {
            $row = $this->grantOf($userId, $grantId, $version ?? -1);
            $this->apply((int) $owner->id, $grantId, array_merge($this->state($row), ['status' => 'revoked']), 'revoked', AccessRows::reason($reason, true));
        });
    }

    /** @return array<string, mixed> */
    public function state(object $row): array
    {
        return ['user_id' => (int) $row->user_id, 'role_id' => (int) $row->role_id, 'branch_id' => $row->branch_id === null ? null : (int) $row->branch_id,
            'team_id' => $row->team_id === null ? null : (int) $row->team_id, 'allow' => AccessRows::decode($row->allow_permissions),
            'deny' => AccessRows::decode($row->deny_permissions), 'status' => $row->status];
    }

    /**
     * Writes $target as the grant's new state ($id null creates one) after every rule, and records it. Used by the Owner's
     * commands and by AccessUndo; the caller holds the Owner transaction. Revoking is always allowed.
     */
    public function apply(int $actorId, ?int $id, array $target, string $action, ?string $reason, ?int $undoes = null): int
    {
        $database = DB::connection('mariadb');
        $row = $id === null ? null : AccessRows::lock('argo_grants', $id);
        $before = $row === null ? null : $this->state($row);
        if ($before === $target) {
            throw ValidationException::withMessages(['version' => __('argo_workspace.no_change')]);
        }
        if ($target['status'] === 'active') {
            // The account row is locked so two grants of one person are checked against each other, never side by side.
            $database->table('users')->where('id', $target['user_id'])->lockForUpdate()->first(['id']);
            [, , $problems] = $this->check($target, $id);
            if ($problems !== []) {
                AccessRows::refuse($problems);
            }
        }
        $now = AccessLog::now();
        $values = ['user_id' => $target['user_id'], 'role_id' => $target['role_id'], 'branch_id' => $target['branch_id'], 'team_id' => $target['team_id'],
            'allow_permissions' => json_encode($target['allow'], JSON_THROW_ON_ERROR), 'deny_permissions' => json_encode($target['deny'], JSON_THROW_ON_ERROR),
            'status' => $target['status'], 'revoked_at' => $target['status'] === 'revoked' ? $now : null];
        if ($row === null) {
            $id = (int) $database->table('argo_grants')->insertGetId($values + ['version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            $database->table('argo_grants')->where('id', $id)->update($values + ['version' => (int) $row->version + 1, 'updated_at' => $now]);
        }
        $this->log->record($actorId, 'grant', $id, $action, $before, $target, $reason, $undoes);

        return $id;
    }

    /** @return list<string> the union of the account's other active grants' permissions, for the mixing rule */
    public static function otherEffective(int $userId, ?int $exceptGrantId): array
    {
        $keys = [];
        foreach (DB::connection('mariadb')->table('argo_grants as g')->join('argo_roles as r', 'r.id', '=', 'g.role_id')->where('g.user_id', $userId)
            ->where('g.status', 'active')->where('r.status', 'active')->when($exceptGrantId !== null, fn ($q) => $q->where('g.id', '!=', $exceptGrantId))
            ->get(['r.permissions', 'g.allow_permissions', 'g.deny_permissions']) as $grant) {
            $keys = [...$keys, ...ArgoPermissions::effective(AccessRows::decode($grant->permissions), AccessRows::decode($grant->allow_permissions), AccessRows::decode($grant->deny_permissions))];
        }

        return ArgoPermissions::ordered($keys);
    }

    /**
     * Every rule of an active grant: active staff, an active role, the scope the role needs with active places, catalog-only
     * allows and denies, a valid non-empty effective set, no duplicate grant and no conflict with the person's other grants.
     *
     * @return array{0: ?object, 1: list<string>, 2: list<array{0: string, 1: array<string, string>}>}
     */
    private function check(array $state, ?int $grantId): array
    {
        $database = DB::connection('mariadb');
        $problems = [];
        if (! $this->activeStaff()->where('users.id', $state['user_id'])->exists()) {
            $problems[] = ['argo_workspace.grants.not_staff', []];
        }
        $role = $database->table('argo_roles')->where('id', $state['role_id'])->sharedLock()->first();
        if ($role === null || $role->status !== 'active') {
            return [null, [], [...$problems, ['argo_workspace.grants.role_inactive', []]]];
        }
        $branch = $state['branch_id'] === null ? null : $database->table('argo_branches')->where('id', $state['branch_id'])->sharedLock()->first();
        $team = $state['team_id'] === null ? null : $database->table('argo_teams')->where('id', $state['team_id'])->sharedLock()->first();
        $needsBranch = $role->scope !== 'company';
        $needsTeam = $role->scope === 'team';
        if ($needsBranch !== ($state['branch_id'] !== null) || $needsTeam !== ($state['team_id'] !== null)) {
            $problems[] = ['argo_workspace.grants.scope_'.$role->scope, []];
        } elseif (($branch !== null && $branch->status !== 'active') || ($team !== null && ($team->status !== 'active' || (int) $team->branch_id !== (int) $branch?->id))
            || ($needsBranch && $branch === null) || ($needsTeam && $team === null)) {
            $problems[] = ['argo_workspace.grants.place_inactive', []];
        }
        foreach ([...$state['allow'], ...$state['deny']] as $key) {
            if (! in_array($key, ArgoPermissions::all(), true)) {
                $problems[] = [in_array($key, ArgoPermissions::OWNER_ONLY, true) ? 'argo_workspace.rules.owner_only' : 'argo_workspace.rules.unknown', []];
            }
        }
        $effective = ArgoPermissions::effective(AccessRows::decode($role->permissions), $state['allow'], $state['deny']);
        $problems = [...$problems, ...ArgoPermissions::problems($effective)];
        if ($effective === []) {
            $problems[] = ['argo_workspace.grants.empty', []];
        }
        foreach (ArgoPermissions::conflicts(array_merge($effective, self::otherEffective($state['user_id'], $grantId))) as [$first, $second]) {
            if (! (in_array($first, $effective, true) && in_array($second, $effective, true))) {
                $problems[] = ['argo_workspace.rules.mixing', ['permission' => $first, 'other' => $second]];
            }
        }
        if ($database->table('argo_grants')->where('user_id', $state['user_id'])->where('role_id', $state['role_id'])->where('status', 'active')
            ->where(fn ($q) => $state['branch_id'] === null ? $q->whereNull('branch_id') : $q->where('branch_id', $state['branch_id']))
            ->where(fn ($q) => $state['team_id'] === null ? $q->whereNull('team_id') : $q->where('team_id', $state['team_id']))
            ->when($grantId !== null, fn ($q) => $q->where('id', '!=', $grantId))->exists()) {
            $problems[] = ['argo_workspace.grants.duplicate', []];
        }

        return [$role, $effective, array_values(array_unique($problems, SORT_REGULAR))];
    }

    /** The submitted grant. Allows already in the role and denies outside it are dropped, so the stored lists stay minimal. */
    private function submitted(int $userId, array $input, ?object $row): array
    {
        if ($row !== null) {
            $roleId = (int) $row->role_id;
            [$branch, $team] = [$row->branch_id === null ? null : (int) $row->branch_id, $row->team_id === null ? null : (int) $row->team_id];
        } else {
            $roleId = AccessRows::id($input['role_id'] ?? null) ?? throw ValidationException::withMessages(['role_id' => __('argo_workspace.grants.role_required')]);
            [$branch, $team] = [AccessRows::id($input['branch_id'] ?? null), AccessRows::id($input['team_id'] ?? null)];
            $scope = DB::connection('mariadb')->table('argo_roles')->where('id', $roleId)->value('scope');
            // Fields the role's scope does not use are ignored, not stored: a company role has no place, a branch role no team.
            $branch = $scope === 'company' ? null : $branch;
            $team = $scope === 'team' ? $team : null;
            // A chosen team names its branch; a different submitted branch is kept so the scope rule refuses the mismatch.
            $branch ??= $team === null ? null : AccessRows::id(DB::connection('mariadb')->table('argo_teams')->where('id', $team)->value('branch_id'));
        }
        $rolePermissions = AccessRows::decode(DB::connection('mariadb')->table('argo_roles')->where('id', $roleId)->value('permissions'));
        $allow = AccessRows::keys($input['allow'] ?? []);
        $deny = AccessRows::keys($input['deny'] ?? []);

        return ['user_id' => $userId, 'role_id' => $roleId, 'branch_id' => $branch, 'team_id' => $team,
            'allow' => $this->listOrdered(array_diff($allow, $rolePermissions)), 'deny' => $this->listOrdered(array_intersect($deny, $rolePermissions)),
            'status' => $row?->status ?? 'active'];
    }

    /** Catalog keys in catalog order, then any unknown key so the rules can refuse it by name. */
    private function listOrdered(array $keys): array
    {
        return [...ArgoPermissions::ordered($keys), ...array_values(array_diff($keys, ArgoPermissions::all()))];
    }

    private function grantOf(int $userId, int $grantId, ?int $version = null): object
    {
        $row = AccessRows::lock('argo_grants', $grantId, $version);
        if ((int) $row->user_id !== $userId) {
            throw new NotFoundHttpException;
        }

        return $row;
    }

    /** Active accounts in the fixed Caesar staff roles; never the Owner. */
    private function activeStaff(): Builder
    {
        return $this->scope->apply(DB::connection('mariadb')->table('users')->where('users.status', 'active'));
    }
}
