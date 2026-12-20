<?php

namespace App\ArgoWorkspace;

/**
 * ARGO-SPACE-1: the fixed catalog of Argo workspace permissions and role templates, taken from the proposed role
 * preview. Keys name future Argo business actions only; nothing in the CRM performs them yet. Granting and revoking access
 * ("access") is an Owner power and is deliberately absent from the catalog, so no role or individual allow can carry it.
 *
 * Pure rules: no database, session or locale. Labels live in lang/{ar,en}/argo_workspace.php under permissions.* and
 * templates.*.
 */
final class ArgoPermissions
{
    /** Owner powers that no role, template or individual allow may ever contain. */
    public const OWNER_ONLY = ['access'];

    /** Grantable permissions by display group, in display order. */
    public const GROUPS = [
        'administration' => ['schema', 'tech'],
        'sales' => ['see', 'add', 'edit', 'assign', 'task', 'tasks', 'import', 'export', 'kpi', 'money', 'metrics', 'goal'],
        'operations' => ['ops', 'new', 'update', 'dispatch', 'escalate', 'hold', 'after', 'issue', 'supplier', 'okpi', 'template'],
        'incidents' => ['incident', 'comment', 'solve', 'manage', 'close', 'ask', 'report', 'review'],
        'finance' => ['request', 'finance', 'approve', 'balance'],
    ];

    /** ARGO-CLOSE-20: keys the Owner screens mark as sensitive: money, finance and moving client data in or out. */
    public const SENSITIVE = ['import', 'export', 'money', 'metrics', 'request', 'finance', 'approve', 'balance'];

    /** A permission that is meaningless, or unsafe, without another one. */
    public const REQUIRES = [
        'metrics' => 'money',
        'approve' => 'finance',
        'balance' => 'finance',
        'tasks' => 'task',
        'assign' => 'see',
        'edit' => 'see',
        'export' => 'see',
        'import' => 'see',
        'new' => 'ops',
        'update' => 'ops',
        'dispatch' => 'ops',
        'close' => 'solve',
    ];

    /** Technical diagnostics hide business data, so they never travel with any business permission. */
    public const EXCLUSIVE = ['tech'];

    /** Pairs one person may not hold together in any of their grants: nobody approves the finance requests they raise. */
    public const CONFLICTS = [['request', 'approve'], ['request', 'balance']];

    public const SCOPES = ['company', 'branch', 'team'];

    /** Role templates: scope, base permissions and the optional ones the Owner may add when copying. */
    public const TEMPLATES = [
        'sales_employee' => ['scope' => 'team', 'base' => ['see', 'add', 'edit', 'task', 'report', 'ask'], 'optional' => []],
        'sales_supervisor' => ['scope' => 'team', 'base' => ['see', 'add', 'edit', 'task', 'assign', 'tasks', 'kpi', 'report', 'review', 'ask'], 'optional' => ['import']],
        'sales_manager' => ['scope' => 'branch', 'base' => ['see', 'add', 'edit', 'task', 'assign', 'tasks', 'kpi', 'report', 'review', 'ask'],
            'optional' => ['import', 'export', 'money', 'metrics', 'goal']],
        'operations_employee' => ['scope' => 'team', 'base' => ['ops', 'new', 'update', 'incident', 'comment', 'solve', 'report', 'ask'], 'optional' => []],
        'operations_supervisor' => ['scope' => 'team', 'base' => ['ops', 'new', 'update', 'dispatch', 'escalate', 'okpi', 'incident', 'comment', 'solve', 'report', 'review', 'ask'],
            'optional' => ['template']],
        'operations_manager' => ['scope' => 'branch', 'base' => ['ops', 'new', 'update', 'dispatch', 'escalate', 'okpi', 'template', 'incident', 'comment', 'solve', 'manage', 'close', 'report', 'review', 'ask'],
            'optional' => ['supplier']],
        'reservations_employee' => ['scope' => 'team', 'base' => ['ops', 'new', 'update', 'hold', 'after', 'incident', 'comment', 'report', 'ask', 'request'], 'optional' => ['issue']],
        'reservations_supervisor' => ['scope' => 'team', 'base' => ['ops', 'new', 'update', 'hold', 'after', 'dispatch', 'escalate', 'okpi', 'incident', 'comment', 'solve', 'report', 'review', 'ask', 'request'],
            'optional' => ['issue']],
        'reservations_head' => ['scope' => 'branch', 'base' => ['ops', 'new', 'update', 'hold', 'after', 'dispatch', 'escalate', 'okpi', 'incident', 'comment', 'solve', 'manage', 'close', 'report', 'review', 'ask', 'request'],
            'optional' => ['issue', 'supplier']],
        'branch_manager' => ['scope' => 'branch', 'base' => ['see', 'kpi', 'ops', 'okpi', 'comment', 'escalate', 'review', 'ask'], 'optional' => ['assign', 'dispatch', 'money', 'export', 'goal']],
        // The prototype's executive also grants access; that stays with the Owner, so the template keeps the rest.
        'executive_director' => ['scope' => 'company', 'base' => ['schema', 'see', 'kpi', 'money', 'goal', 'ops', 'okpi', 'review', 'manage', 'ask'], 'optional' => ['export']],
        'finance_officer' => ['scope' => 'branch', 'base' => ['finance'], 'optional' => ['approve', 'balance']],
        'it_engineer' => ['scope' => 'company', 'base' => ['tech'], 'optional' => []],
    ];

    /** @return list<string> every grantable key in display order */
    public static function all(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    /** @param list<string> $keys the given keys, known only, unique, in catalog order */
    public static function ordered(array $keys): array
    {
        return array_values(array_intersect(self::all(), $keys));
    }

    /**
     * Problems of one permission set, as translation keys with replacements; an empty list means it may be saved.
     *
     * @param  list<mixed>  $keys
     * @return list<array{0: string, 1: array<string, string>}>
     */
    public static function problems(array $keys): array
    {
        $problems = [];
        foreach ($keys as $key) {
            if (! is_string($key) || ! in_array($key, self::all(), true)) {
                $problems[] = in_array($key, self::OWNER_ONLY, true) ? ['argo_workspace.rules.owner_only', []] : ['argo_workspace.rules.unknown', []];
            }
        }
        $known = self::ordered(array_filter($keys, 'is_string'));
        foreach (self::REQUIRES as $key => $needed) {
            if (in_array($key, $known, true) && ! in_array($needed, $known, true)) {
                $problems[] = ['argo_workspace.rules.requires', ['permission' => $key, 'needed' => $needed]];
            }
        }
        foreach (self::EXCLUSIVE as $key) {
            if (in_array($key, $known, true) && count($known) > 1) {
                $problems[] = ['argo_workspace.rules.exclusive', ['permission' => $key]];
            }
        }
        foreach (self::conflicts($known) as [$first, $second]) {
            if (in_array($first, self::EXCLUSIVE, true)) {
                continue;
            }
            $problems[] = ['argo_workspace.rules.conflict', ['permission' => $first, 'other' => $second]];
        }

        return array_values(array_unique($problems, SORT_REGULAR));
    }

    /** @return list<array{0: string, 1: string}> conflicting pairs that are both present in $keys */
    public static function conflicts(array $keys): array
    {
        $pairs = self::CONFLICTS;
        foreach (self::EXCLUSIVE as $exclusive) {
            if (in_array($exclusive, $keys, true)) {
                foreach (array_diff(array_unique($keys), [$exclusive]) as $other) {
                    $pairs[] = [$exclusive, $other];
                }
            }
        }

        return array_values(array_filter($pairs, fn (array $pair): bool => in_array($pair[0], $keys, true) && in_array($pair[1], $keys, true)));
    }

    /**
     * A grant's effective permissions: the role's plus the individual allows, minus the individual denies. A role-level
     * change never adds an owner power, because neither list can hold one.
     *
     * @return list<string>
     */
    public static function effective(array $role, array $allow, array $deny): array
    {
        return self::ordered(array_diff(array_merge($role, $allow), $deny));
    }
}
