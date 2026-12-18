<?php

namespace App\ArgoWorkspace;

use App\Identity\OwnerSessions;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ARGO-SPACE-1: the Owner's Argo roles. A role starts from a template or a copy, keeps one scope (company, branch or team)
 * and a permission list from the catalog only. A save must follow a preview of exactly the same state, and a role change
 * is refused when it would leave any active grant with an invalid or mixed permission set. A role with active grants is
 * not archived; its grants are revoked first, one by one, with their reasons.
 */
final class AccessRoles
{
    public function __construct(private readonly OwnerSessions $owners, private readonly AccessLog $log) {}

    /** @return list<object> roles, active first, each with its active grant count and decoded permissions */
    public function all(): array
    {
        $database = DB::connection('mariadb');
        $counts = $database->table('argo_grants')->where('status', 'active')->groupBy('role_id')->selectRaw('role_id, COUNT(*) AS total')->pluck('total', 'role_id');

        return $database->table('argo_roles')->orderBy('status')->orderBy('id')->get()->map(function (object $role) use ($counts): object {
            $role->permission_list = AccessRows::decode($role->permissions);
            $role->grant_count = (int) ($counts[$role->id] ?? 0);

            return $role;
        })->all();
    }

    public function find(int $id): object
    {
        $role = DB::connection('mariadb')->table('argo_roles')->where('id', $id)->first() ?? abort(404);
        $role->permission_list = AccessRows::decode($role->permissions);

        return $role;
    }

    /** The unsaved state a new role form starts from: a template, or nothing. */
    public function blank(?string $template): array
    {
        $source = ArgoPermissions::TEMPLATES[$template] ?? null;

        return ['template_key' => $source === null ? null : $template,
            'name_ar' => $source === null ? '' : __('argo_workspace.templates.'.$template, [], 'ar'),
            'name_en' => $source === null ? '' : __('argo_workspace.templates.'.$template, [], 'en'),
            'scope' => $source['scope'] ?? 'team', 'permissions' => $source['base'] ?? [], 'status' => 'active'];
    }

    /**
     * The submitted role, its problems, the active grants it would change, and the token its save must echo.
     *
     * @return array{state: array<string, mixed>, problems: list<string>, affected: list<object>, token: string, version: ?int}
     */
    public function preview(Session $session, array $input, ?int $id): array
    {
        return $this->owners->transactionAsCurrent($session, function () use ($input, $id): array {
            $row = $id === null ? null : AccessRows::lock('argo_roles', $id);
            $state = $this->submitted($input, $row);
            $problems = array_map([AccessRows::class, 'message'], ArgoPermissions::problems($state['permissions']));
            try {
                $affected = $row === null ? [] : $this->affected($id, $state, $row);
            } catch (ValidationException $error) {
                $problems = [...$problems, ...collect($error->errors())->flatten()->all()];
                $affected = [];
            }
            $version = $row === null ? null : (int) $row->version;

            return ['state' => $state, 'problems' => $problems, 'affected' => $affected, 'version' => $version,
                'token' => AccessRows::token('role', $id, $version, $state)];
        });
    }

    /** Saves a previewed role; any difference from the preview, or a newer version, is refused. */
    public function save(Session $session, array $input, ?int $id): int
    {
        return $this->owners->transactionAsCurrent($session, function (object $owner) use ($input, $id): int {
            $row = $id === null ? null : AccessRows::lock('argo_roles', $id, AccessRows::id($input['version'] ?? null) ?? -1);
            $state = $this->submitted($input, $row);
            if (! hash_equals(AccessRows::token('role', $id, $row === null ? null : (int) $row->version, $state), (string) ($input['preview_token'] ?? ''))) {
                throw ValidationException::withMessages(['preview_token' => __('argo_workspace.preview_required')]);
            }

            return $this->apply((int) $owner->id, $id, $state, $id === null ? 'created' : 'updated', AccessRows::reason($input['reason'] ?? null, false));
        });
    }

    /** A new active role with the same scope and permissions, named as a copy; the Owner renames it afterwards. */
    public function copy(Session $session, int $id): int
    {
        return $this->owners->transactionAsCurrent($session, function (object $owner) use ($id): int {
            $source = AccessRows::lock('argo_roles', $id);
            $state = array_merge($this->state($source), ['name_ar' => mb_substr(__('argo_workspace.roles.copy_name', ['name' => $source->name_ar], 'ar'), 0, 120),
                'name_en' => mb_substr(__('argo_workspace.roles.copy_name', ['name' => $source->name_en], 'en'), 0, 120), 'status' => 'active']);

            return $this->apply((int) $owner->id, null, $state, 'created', null);
        });
    }

    public function setStatus(Session $session, int $id, ?int $version, bool $active, mixed $reason): void
    {
        $this->owners->transactionAsCurrent($session, function (object $owner) use ($id, $version, $active, $reason): void {
            $row = AccessRows::lock('argo_roles', $id, $version ?? -1);
            $this->apply((int) $owner->id, $id, array_merge($this->state($row), ['status' => $active ? 'active' : 'archived']), $active ? 'restored' : 'archived',
                AccessRows::reason($reason, false));
        });
    }

    /** @return array<string, mixed> */
    public function state(object $row): array
    {
        return ['template_key' => $row->template_key, 'name_ar' => $row->name_ar, 'name_en' => $row->name_en, 'scope' => $row->scope,
            'permissions' => AccessRows::decode($row->permissions), 'status' => $row->status];
    }

    /**
     * Writes $target as the role's new state ($id null creates one) after every rule, and records it. Used by the Owner's
     * commands and by AccessUndo; the caller holds the Owner transaction.
     */
    public function apply(int $actorId, ?int $id, array $target, string $action, ?string $reason, ?int $undoes = null): int
    {
        $database = DB::connection('mariadb');
        $row = $id === null ? null : AccessRows::lock('argo_roles', $id);
        $before = $row === null ? null : $this->state($row);
        if ($before === $target) {
            throw ValidationException::withMessages(['version' => __('argo_workspace.no_change')]);
        }
        if (($problems = ArgoPermissions::problems($target['permissions'])) !== []) {
            AccessRows::refuse($problems);
        }
        if (! in_array($target['scope'], ArgoPermissions::SCOPES, true) || $target['permissions'] === []) {
            throw ValidationException::withMessages(['permissions' => __('argo_workspace.roles.invalid')]);
        }
        if ($target['status'] === 'active' && $database->table('argo_roles')->where('status', 'active')->when($id !== null, fn ($q) => $q->where('id', '!=', $id))
            ->where(fn ($q) => $q->where('name_ar', $target['name_ar'])->orWhere('name_en', $target['name_en']))->exists()) {
            throw ValidationException::withMessages(['name_ar' => __('argo_workspace.roles.duplicate')]);
        }
        if ($row !== null) {
            $this->affected($id, $target, $row);
        }
        $now = AccessLog::now();
        $values = ['template_key' => $target['template_key'], 'name_ar' => $target['name_ar'], 'name_en' => $target['name_en'], 'scope' => $target['scope'],
            'permissions' => json_encode($target['permissions'], JSON_THROW_ON_ERROR), 'status' => $target['status']];
        if ($row === null) {
            $id = (int) $database->table('argo_roles')->insertGetId($values + ['version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            $database->table('argo_roles')->where('id', $id)->update($values + ['version' => (int) $row->version + 1, 'updated_at' => $now]);
        }
        $this->log->record($actorId, 'role', $id, $action, $before, $target, $reason, $undoes);

        return $id;
    }

    /** The submitted state: names, the scope (fixed once the role exists) and the catalog-ordered permissions. */
    private function submitted(array $input, ?object $row): array
    {
        $template = $row?->template_key ?? (is_string($input['template_key'] ?? null) && isset(ArgoPermissions::TEMPLATES[$input['template_key']]) ? $input['template_key'] : null);
        $scope = $row?->scope ?? ($input['scope'] ?? null);
        if (! in_array($scope, ArgoPermissions::SCOPES, true)) {
            throw ValidationException::withMessages(['scope' => __('argo_workspace.roles.scope_required')]);
        }
        $keys = AccessRows::keys($input['permissions'] ?? []);
        $unknown = array_values(array_diff($keys, ArgoPermissions::all()));

        return ['template_key' => $template, 'name_ar' => AccessRows::name($input['name_ar'] ?? null, 'name_ar'), 'name_en' => AccessRows::name($input['name_en'] ?? null, 'name_en'),
            'scope' => $scope, 'permissions' => [...ArgoPermissions::ordered($keys), ...$unknown], 'status' => $row?->status ?? 'active'];
    }

    /**
     * The active grants of role $id and their effective permissions under $target. Refuses archiving a role in use, and a
     * change that would leave any grant invalid or mixed with its holder's other grants.
     *
     * @return list<object>
     */
    private function affected(int $id, array $target, object $row): array
    {
        $database = DB::connection('mariadb');
        $grants = $database->table('argo_grants as g')->join('users as u', 'u.id', '=', 'g.user_id')->where('g.role_id', $id)->where('g.status', 'active')
            ->orderBy('g.id')->lockForUpdate()->get(['g.*', 'u.display_name_ar', 'u.display_name_en', 'u.account_code']);
        if ($grants->isNotEmpty() && $target['status'] === 'archived') {
            throw ValidationException::withMessages(['version' => __('argo_workspace.roles.in_use', ['count' => $grants->count()])]);
        }
        if ($target['scope'] !== $row->scope && $grants->isNotEmpty()) {
            throw ValidationException::withMessages(['scope' => __('argo_workspace.roles.scope_locked')]);
        }
        $problems = [];
        foreach ($grants as $grant) {
            $grant->before = ArgoPermissions::effective(AccessRows::decode($row->permissions), AccessRows::decode($grant->allow_permissions), AccessRows::decode($grant->deny_permissions));
            $grant->after = ArgoPermissions::effective($target['permissions'], AccessRows::decode($grant->allow_permissions), AccessRows::decode($grant->deny_permissions));
            $others = AccessGrants::otherEffective((int) $grant->user_id, (int) $grant->id);
            foreach ([...ArgoPermissions::problems($grant->after), ...array_map(fn (array $pair): array => ['argo_workspace.rules.mixing', ['permission' => $pair[0], 'other' => $pair[1]]],
                ArgoPermissions::conflicts(array_merge($grant->after, $others)))] as $problem) {
                $problems[] = __('argo_workspace.roles.breaks_grant', ['code' => $grant->account_code, 'problem' => AccessRows::message($problem)]);
            }
            if ($target['status'] === 'active' && $grant->after === []) {
                $problems[] = __('argo_workspace.roles.breaks_grant', ['code' => $grant->account_code, 'problem' => __('argo_workspace.grants.empty')]);
            }
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['permissions' => array_values(array_unique($problems))]);
        }

        return $grants->all();
    }
}
