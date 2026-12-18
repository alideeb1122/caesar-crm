<?php

namespace App\ArgoWorkspace;

use App\Identity\StaffScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ARGO-SPACE-1: the read contract of the Argo workspace for staff, used by the workspace switcher, landing and navigation.
 * Access is explicit only: an active account in a fixed Caesar staff role, holding at least one active grant of an active
 * role whose branch and team (when the role needs them) are active, with a non-empty effective permission set. Nothing
 * else (a Caesar role, department, the Argo incident tickets) gives access. The Owner is never answered here; the Owner's
 * own trusted guard decides for the Owner.
 *
 * Read on every call, never cached, so revoking a grant or suspending the account ends access at the next request.
 */
final class WorkspaceAccess
{
    public function __construct(private readonly StaffScope $scope) {}

    public function canEnter(int $userId): bool
    {
        return $this->grants($userId)->isNotEmpty();
    }

    /**
     * One entry per active grant, oldest first, never merged across scopes. Names are in the current locale; branch and
     * team are '' when the role's scope is wider (company, or a whole branch). permissions are catalog keys in catalog
     * order (labels: argo_workspace.permissions.<key>). An account without access gets [].
     *
     * @return list<array{role: string, branch: string, team: string, permissions: list<string>}>
     */
    public function summary(int $userId): array
    {
        $locale = app()->getLocale() === 'en' ? 'en' : 'ar';

        return $this->grants($userId)->map(fn (object $grant): array => [
            'role' => (string) $grant->{'role_'.$locale},
            'branch' => (string) ($grant->{'branch_'.$locale} ?? ''),
            'team' => (string) ($grant->{'team_'.$locale} ?? ''),
            'permissions' => $grant->effective,
        ])->values()->all();
    }

    /** Match a single grant to the server-resolved target. A null target means the entire company. */
    public function allows(int $userId, string $permission, ?int $branchId = null, ?int $teamId = null): bool
    {
        if (($teamId !== null && $branchId === null) || ! in_array($permission, ArgoPermissions::all(), true)) {
            return false;
        }

        return $this->grants($userId)->contains(fn (object $grant): bool => ($grant->branch_id === null || (int) $grant->branch_id === $branchId)
            && ($grant->team_id === null || (int) $grant->team_id === $teamId)
            && in_array($permission, $grant->effective, true));
    }

    /** ARGO-SPACE-2: the account's usable grants as client and daily plan scope rules; an account without access reaches nothing. */
    public function reach(int $userId): Reach
    {
        return Reach::staff($userId, $this->grants($userId)->map(fn (object $grant): array => [
            'scope' => (string) $grant->scope, 'branch_id' => $grant->branch_id === null ? null : (int) $grant->branch_id,
            'team_id' => $grant->team_id === null ? null : (int) $grant->team_id, 'template_key' => $grant->template_key, 'permissions' => $grant->effective,
        ])->all());
    }

    /** @return Collection<int, object> the account's usable grants with their effective permissions */
    private function grants(int $userId): Collection
    {
        $database = DB::connection('mariadb');
        $staff = $this->scope->apply($database->table('users')->where('users.id', $userId)->where('users.status', 'active'))->exists();
        if (! $staff) {
            return collect();
        }

        return $database->table('argo_grants as g')->join('argo_roles as r', 'r.id', '=', 'g.role_id')
            ->leftJoin('argo_branches as b', 'b.id', '=', 'g.branch_id')->leftJoin('argo_teams as t', 't.id', '=', 'g.team_id')
            ->where('g.user_id', $userId)->where('g.status', 'active')->where('r.status', 'active')
            ->where(fn ($q) => $q->whereNull('g.branch_id')->orWhere('b.status', 'active'))
            ->where(fn ($q) => $q->whereNull('g.team_id')->orWhere('t.status', 'active'))
            ->where(function ($scope) {
                $scope->where(fn ($q) => $q->where('r.scope', 'company')->whereNull('g.branch_id')->whereNull('g.team_id'))
                    ->orWhere(fn ($q) => $q->where('r.scope', 'branch')->whereNotNull('g.branch_id')->whereNull('g.team_id'))
                    ->orWhere(fn ($q) => $q->where('r.scope', 'team')->whereColumn('t.branch_id', 'g.branch_id'));
            })
            ->orderBy('g.id')
            ->get(['g.branch_id', 'g.team_id', 'g.allow_permissions', 'g.deny_permissions', 'r.permissions', 'r.scope', 'r.template_key', 'r.name_ar as role_ar', 'r.name_en as role_en',
                'b.name_ar as branch_ar', 'b.name_en as branch_en', 't.name_ar as team_ar', 't.name_en as team_en'])
            ->map(function (object $grant): object {
                $grant->effective = ArgoPermissions::effective(AccessRows::decode($grant->permissions), AccessRows::decode($grant->allow_permissions),
                    AccessRows::decode($grant->deny_permissions));

                return $grant;
            })->filter(fn (object $grant): bool => $grant->effective !== [] && ArgoPermissions::problems($grant->effective) === [])->values();
    }
}
