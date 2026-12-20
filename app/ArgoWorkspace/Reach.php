<?php

namespace App\ArgoWorkspace;

/**
 * ARGO-SPACE-2: what one reader may reach in the Argo client directory and daily plan, evaluated grant by grant and never
 * merged across grants. Pure rules: the grants come from WorkspaceAccess::grants(); queries apply the conditions below.
 *
 * - Department: the original Argo took the department from the workflow role's name (departmentIdentity); a grant takes it
 *   from its role's template the same way. A role made without a template has none.
 * - Clients: only grants outside operations and reservations carry client permissions (the original removed them for
 *   those departments), and only together with "see". A company grant reaches every client, a branch grant its branch.
 *   A team grant reaches the team's clients when it may assign customers, otherwise only the clients assigned to the reader
 *   within that team (the original "assigned" scope). Proposed mapping, see ARGO-SPACE-2 open questions.
 * - Daily plan: grants with "ops" and a department reach that department in their branch; without "dispatch" only the
 *   reader's own tasks, with it a team grant reaches its team members' tasks and a wider grant the whole branch or company.
 */
final class Reach
{
    public const DEPARTMENTS = ['sales', 'operations', 'reservations'];

    private const NON_CLIENT_DEPARTMENTS = ['operations', 'reservations'];

    /** @param list<array{scope: string, branch_id: ?int, team_id: ?int, template_key: ?string, permissions: list<string>}> $grants */
    private function __construct(public readonly int $userId, public readonly bool $owner, private readonly array $grants) {}

    public static function owner(int $userId): self
    {
        return new self($userId, true, []);
    }

    /** @param list<array{scope: string, branch_id: ?int, team_id: ?int, template_key: ?string, permissions: list<string>}> $grants */
    public static function staff(int $userId, array $grants): self
    {
        return new self($userId, false, array_values($grants));
    }

    public function entered(): bool
    {
        return $this->owner || $this->grants !== [];
    }

    /** The original department of a role template, from its name. */
    public static function department(?string $template): ?string
    {
        foreach (self::DEPARTMENTS as $department) {
            if ($template !== null && str_starts_with($template, $department.'_')) {
                return $department;
            }
        }

        return null;
    }

    /**
     * Where a client permission applies: null means every client; [] means none. Each condition is one grant's place
     * (branch, team: null for any) and, for an assigned-only grant, the reader as the required assignee.
     *
     * @return list<array{branch: ?int, team: ?int, assignee: ?int}>|null
     */
    public function clients(string $permission): ?array
    {
        if ($this->owner) {
            return null;
        }
        $conditions = [];
        foreach ($this->grants as $grant) {
            $permissions = $grant['permissions'];
            if (in_array(self::department($grant['template_key']), self::NON_CLIENT_DEPARTMENTS, true)
                || ! in_array('see', $permissions, true) || ! in_array($permission, $permissions, true)) {
                continue;
            }
            if ($grant['scope'] === 'company') {
                return null;
            }
            $team = $grant['scope'] === 'team' ? $grant['team_id'] : null;
            $conditions[] = ['branch' => $grant['branch_id'], 'team' => $team,
                'assignee' => $team !== null && ! in_array('assign', $permissions, true) ? $this->userId : null];
        }

        return array_values(array_unique($conditions, SORT_REGULAR));
    }

    /** Whether a client placed at $branch/$team and assigned to $assignee meets one of the conditions. */
    public static function matches(?array $conditions, ?int $branch, ?int $team, ?int $assignee): bool
    {
        if ($conditions === null) {
            return true;
        }
        foreach ($conditions as $condition) {
            if ($branch !== null && $condition['branch'] === $branch && ($condition['team'] === null || $condition['team'] === $team)
                && ($condition['assignee'] === null || $condition['assignee'] === $assignee)) {
                return true;
            }
        }

        return false;
    }

    public function mayClients(string $permission): bool
    {
        return $this->clients($permission) !== [];
    }

    /** Whether every client the reader sees is assigned to them, so the screens speak of "my" clients rather than the team's. */
    public function assignedOnly(): bool
    {
        $conditions = $this->clients('see');

        return $conditions !== null && $conditions !== [] && ! in_array(null, array_column($conditions, 'assignee'), true);
    }

    /**
     * Where a daily plan permission applies: null means everything; [] nothing. "own" limits to the reader's tasks and a
     * team narrows to tasks of that team's members.
     *
     * @return list<array{department: string, branch: ?int, team: ?int, own: bool}>|null
     */
    public function daily(string $permission): ?array
    {
        if ($this->owner) {
            return null;
        }
        $conditions = [];
        foreach ($this->grants as $grant) {
            $department = self::department($grant['template_key']);
            $permissions = $grant['permissions'];
            if ($department === null || ! in_array('ops', $permissions, true) || ! in_array($permission, $permissions, true)) {
                continue;
            }
            $own = ! in_array('dispatch', $permissions, true);
            $conditions[] = ['department' => $department, 'branch' => $grant['branch_id'],
                'team' => ! $own && $grant['scope'] === 'team' ? $grant['team_id'] : null, 'own' => $own];
        }

        return array_values(array_unique($conditions, SORT_REGULAR));
    }

    /** @return list<string> departments the reader may open in the daily plan, in the original order */
    public function departments(): array
    {
        $conditions = $this->daily('ops');

        return $conditions === null ? self::DEPARTMENTS : array_values(array_intersect(self::DEPARTMENTS, array_column($conditions, 'department')));
    }

    /** @return list<int>|null branch ids of a department in the daily plan; null means every branch */
    public function branches(string $department, string $permission = 'ops'): ?array
    {
        $conditions = $this->daily($permission);
        if ($conditions === null) {
            return null;
        }
        $branches = [];
        foreach ($conditions as $condition) {
            if ($condition['department'] === $department) {
                if ($condition['branch'] === null) {
                    return null;
                }
                $branches[] = $condition['branch'];
            }
        }

        return array_values(array_unique($branches));
    }

    /** Whether the reader may give daily plan work in a department and branch to someone else. */
    public function dispatches(string $department, int $branch): bool
    {
        $conditions = $this->daily('ops');

        return $conditions === null || collect($conditions)->contains(fn (array $condition): bool => ! $condition['own']
            && $condition['department'] === $department && ($condition['branch'] === null || $condition['branch'] === $branch));
    }

    /** The team performance table: the original showed it to the Owner and to team-scope readers with operations indicators. */
    public function seesTeamProgress(): bool
    {
        $conditions = $this->daily('okpi');

        return $conditions === null || collect($conditions)->contains(fn (array $condition): bool => ! $condition['own']);
    }

    /**
     * The first screen: the original opened "My day" for any non-sales department and the sales workspace otherwise. Readers
     * with neither see their access summary.
     */
    public function landing(): string
    {
        $operations = collect($this->daily('ops') ?? [])->contains(fn (array $condition): bool => $condition['department'] !== 'sales');

        return match (true) {
            $this->owner => 'sales',
            $operations => 'daily',
            $this->mayClients('see') => 'sales',
            $this->departments() !== [] => 'daily',
            default => 'access',
        };
    }
}
