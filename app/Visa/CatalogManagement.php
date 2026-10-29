<?php

namespace App\Visa;

use App\Identity\StaffSessions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * D-149 global visa catalog for the active VISA department head. Kinds are fixed: country, supplier, type, service.
 * Unknown input keys are rejected. Country reassignment is not offered; only an unused supplier may be deleted (S-08-B).
 */
final class CatalogManagement
{
    private const TABLES = ['country' => 'visa_countries', 'supplier' => 'visa_suppliers', 'type' => 'visa_types', 'service' => 'visa_services'];

    private const CHILDREN = ['type', 'service'];

    private const SIMILAR_LIMIT = 10;

    /** Business fields a change history may show; normalized keys and any other payload data are never returned. */
    private const HISTORY_FIELDS = ['name_ar', 'name_en', 'status', 'display_order', 'requires_transport_route', 'country_id'];

    public function __construct(private readonly StaffSessions $sessions, private readonly CatalogNames $names) {}

    public function create(Session $session, string $kind, array $input): int
    {
        $table = $this->table($kind);
        $this->sessions->transactionAsCurrent($session, fn (object $user) => $this->authorize($user));
        $values = $this->validated($kind, $input, true);

        return $this->unique($kind, fn (): int => $this->sessions->transactionAsCurrent($session, function (object $user) use ($kind, $table, $values): int {
            $this->authorize($user);
            if (in_array($kind, self::CHILDREN, true)) {
                $this->assertParent($this->lockedCountry($values['country_id']), $values['status']);
            }
            $database = DB::connection('mariadb');
            $id = $database->table($table)->insertGetId([
                ...$values, 'created_at' => DB::raw('UTC_TIMESTAMP(6)'), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ]);
            $this->audit($user, $kind, 'created', $id, null, $values);

            return $id;
        }));
    }

    /** Returns false for a no-op update, which writes neither the row nor an audit event. */
    public function update(Session $session, string $kind, int $id, array $input): bool
    {
        $table = $this->table($kind);
        $this->sessions->transactionAsCurrent($session, fn (object $user) => $this->authorize($user));
        $values = $this->validated($kind, $input, false);

        return $this->unique($kind, fn (): bool => $this->sessions->transactionAsCurrent($session, function (object $user) use ($kind, $table, $id, $values): bool {
            $this->authorize($user);
            $database = DB::connection('mariadb');
            if (in_array($kind, self::CHILDREN, true)) {
                // Parent before child, matching create and country deactivation; the relationship is rechecked under both locks.
                $countryId = $database->table($table)->where('id', $id)->value('country_id');
                $country = $countryId === null ? null : $this->lockedCountry((int) $countryId);
                $row = $database->table($table)->where('id', $id)->lockForUpdate()->first();
                if ($row === null || $country === null || (int) $row->country_id !== (int) $country->id) {
                    $this->notFound();
                }
                $this->assertParent($country, $values['status']);
            } else {
                $row = $database->table($table)->where('id', $id)->lockForUpdate()->first() ?? $this->notFound();
            }
            $before = array_intersect_key((array) $row, $values);
            foreach (array_intersect_key($before, array_flip(['display_order', 'requires_transport_route'])) as $field => $value) {
                $before[$field] = (int) $value;
            }
            $changed = array_diff_assoc($values, $before);
            if ($changed === []) {
                return false;
            }
            if ($kind === 'country' && ($changed['status'] ?? null) === 'inactive' && $this->hasActiveChildren($id)) {
                throw ValidationException::withMessages(['status' => __('visa_catalog.country_has_active_children')]);
            }
            $database->table($table)->where('id', $id)->update([...$changed, 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            $this->audit($user, $kind, 'updated', $id, array_intersect_key($before, $changed), $changed);

            return true;
        }));
    }

    /**
     * S-08-B: the VISA head's explicitly confirmed delete of an unused supplier; other kinds keep no delete. A supplier named
     * by any request, approved version, change proposal or review field is refused with the disable alternative, and
     * history is never cascaded or rewritten. The row lock waits for a request that share-locked the supplier while
     * choosing it, the locking reads see uses committed since, and the RESTRICT key refuses the rest.
     */
    public function deleteSupplier(Session $session, int $id, mixed $confirmed): void
    {
        $this->sessions->transactionAsCurrent($session, function (object $user) use ($id, $confirmed): void {
            $this->authorize($user);
            if ($confirmed !== '1') {
                throw ValidationException::withMessages(['confirm' => __('supplier_feedback.delete_confirm_required')]);
            }
            $database = DB::connection('mariadb');
            $row = $database->table('visa_suppliers')->where('id', $id)->lockForUpdate()->first($this->columns('supplier')) ?? $this->notFound();
            if ($this->supplierUsed($id)) {
                throw ValidationException::withMessages(['supplier' => __('supplier_feedback.delete_used')]);
            }
            try {
                $database->table('visa_suppliers')->where('id', $id)->delete();
            } catch (QueryException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 1451) {
                    throw ValidationException::withMessages(['supplier' => __('supplier_feedback.delete_used')]);
                }
                throw $error;
            }
            // Earlier created/updated events stay; this one keeps the last business values beside the deletion.
            $before = array_intersect_key((array) $row, array_flip(self::HISTORY_FIELDS));
            $before['display_order'] = (int) $before['display_order'];
            $this->audit($user, 'supplier', 'deleted', $id, $before, ['deleted' => true]);
        });
    }

    /** Filters: search (AR/EN/normalized), status, country_id for types/services. Ordered display_order, id. */
    public function list(Session $session, string $kind, array $filters = []): LengthAwarePaginator
    {
        $table = $this->table($kind);
        $this->sessions->transactionAsCurrent($session, fn (object $user) => $this->authorize($user));
        $filters = $this->validatedFilters($kind, $filters, [
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'in:active,inactive'],
        ]);

        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($kind, $table, $filters): LengthAwarePaginator {
            $this->authorize($user);
            $query = DB::connection('mariadb')->table($table)->select($this->columns($kind));
            if (($filters['search'] ?? null) !== null) {
                $query->where(fn (Builder $group) => $this->matches($group, $filters['search'], $this->names->key($filters['search'])));
            }
            foreach (['status', 'country_id'] as $field) {
                if (($filters[$field] ?? null) !== null) {
                    $query->where($field, $filters[$field]);
                }
            }

            return $query->orderBy('display_order')->orderBy('id')->paginate(25)->withQueryString();
        });
    }

    /** Advisory duplicate candidates for a name, inactive included, exact key first; never a uniqueness rule. */
    public function similar(Session $session, string $kind, array $input): array
    {
        $table = $this->table($kind);
        $this->sessions->transactionAsCurrent($session, fn (object $user) => $this->authorize($user));
        $input = $this->validatedFilters($kind, $input, ['name' => ['required', 'string', 'max:120']]);
        if (($input['name'] ?? null) === null) {
            throw ValidationException::withMessages(['name' => __('validation.required', ['attribute' => __('visa_catalog.name')])]);
        }

        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($kind, $table, $input): array {
            $this->authorize($user);
            $key = $this->names->key($input['name']);
            $query = DB::connection('mariadb')->table($table)->select($this->columns($kind))
                ->where(fn (Builder $group) => $this->matches($group->where('normalized_name', $key), $input['name'], $key));
            if (($input['country_id'] ?? null) !== null) {
                $query->where('country_id', $input['country_id']);
            }

            return $query->orderByRaw('normalized_name = ? DESC', [$key])->orderBy('display_order')->orderBy('id')
                ->limit(self::SIMILAR_LIMIT)->get()->map(fn (object $row): array => (array) $row)->all();
        });
    }

    /** One entry by id under the same current-session authorization; missing ids are a validation error, never SQL detail. */
    public function item(Session $session, string $kind, int $id): object
    {
        $table = $this->table($kind);

        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($kind, $table, $id): object {
            $this->authorize($user);

            return DB::connection('mariadb')->table($table)->where('id', $id)->first($this->columns($kind)) ?? $this->notFound();
        });
    }

    /**
     * Change history of one existing entry: only its own successful visa_{kind}.created/updated events, oldest first, 25 per page.
     * Payloads are reduced to allowlisted scalar business fields; actors are joined for display names only.
     */
    public function activity(Session $session, string $kind, int $id): LengthAwarePaginator
    {
        $table = $this->table($kind);

        return $this->sessions->transactionAsCurrent($session, function (object $user) use ($kind, $table, $id): LengthAwarePaginator {
            $this->authorize($user);
            $database = DB::connection('mariadb');
            if ($id < 1 || ! $database->table($table)->where('id', $id)->exists()) {
                $this->notFound();
            }

            return $database->table('audit_events')->leftJoin('users', 'users.id', '=', 'audit_events.actor_user_id')
                ->where('audit_events.subject_type', 'visa_'.$kind)->where('audit_events.subject_id', $id)
                ->whereIn('audit_events.event_type', ['visa_'.$kind.'.created', 'visa_'.$kind.'.updated'])
                ->where('audit_events.result', 'success')
                ->orderBy('audit_events.occurred_at')->orderBy('audit_events.id')
                ->select(['audit_events.id', 'audit_events.event_type', 'audit_events.occurred_at', 'audit_events.before_json', 'audit_events.after_json',
                    'users.display_name_ar as actor_name_ar', 'users.display_name_en as actor_name_en'])
                ->paginate(25)->withQueryString()
                ->through(fn (object $event): object => $this->historyEntry($event));
        });
    }

    private function historyEntry(object $event): object
    {
        $before = $event->before_json === null ? [] : json_decode($event->before_json, true, 512, JSON_THROW_ON_ERROR);
        $after = $event->after_json === null ? [] : json_decode($event->after_json, true, 512, JSON_THROW_ON_ERROR);
        $changes = [];
        foreach (self::HISTORY_FIELDS as $field) {
            $value = $after[$field] ?? null;
            $previous = $before[$field] ?? null;
            if (is_array($after) && array_key_exists($field, $after) && (is_scalar($value) || $value === null) && (is_scalar($previous) || $previous === null)) {
                $changes[$field] = ['before' => $previous, 'after' => $value];
            }
        }

        return (object) [
            'id' => (int) $event->id, 'action' => str_ends_with($event->event_type, '.created') ? 'created' : 'updated',
            'occurred_at' => $event->occurred_at, 'actor_name_ar' => $event->actor_name_ar, 'actor_name_en' => $event->actor_name_en,
            'changes' => $changes,
        ];
    }

    private function table(string $kind): string
    {
        return self::TABLES[$kind] ?? throw new InvalidArgumentException('Unknown visa catalog kind.');
    }

    /** Current-read role and department under lock; session snapshots are never trusted for authority. */
    private function authorize(object $user): void
    {
        $database = DB::connection('mariadb');
        $role = $database->table('roles')->where('id', $user->current_role_id)->sharedLock()->first(['is_system', 'key']);
        $department = $database->table('departments')->where('id', $user->current_department_id)->sharedLock()->first(['code', 'status']);
        if ($role === null || $department === null || (int) $role->is_system !== 1 || $role->key !== 'department_head'
            || $department->code !== 'VISA' || $department->status !== 'active') {
            throw new AuthorizationException(__('visa_catalog.forbidden'));
        }
    }

    private function validated(string $kind, array $input, bool $creating): array
    {
        $fields = ['name_ar', 'name_en', 'status', 'display_order'];
        if ($kind === 'service') {
            $fields[] = 'requires_transport_route';
        }
        if ($creating && in_array($kind, self::CHILDREN, true)) {
            $fields[] = 'country_id';
        }
        if (! $creating && array_key_exists('country_id', $input) && in_array($kind, self::CHILDREN, true)) {
            throw ValidationException::withMessages(['country_id' => __('visa_catalog.country_fixed')]);
        }
        $this->rejectUnexpected($input, $fields);
        $rules = [
            'name_ar' => ['required', 'string', 'max:120'],
            'name_en' => ['present', 'nullable', 'string', 'max:120'],
            'status' => ['required', 'string', 'in:active,inactive'],
            'display_order' => ['required', 'integer', 'between:0,65535'],
            'requires_transport_route' => ['required', 'boolean'],
            'country_id' => ['required', 'integer', 'min:1'],
        ];
        $values = Validator::make($input, array_intersect_key($rules, array_flip($fields)), [], $this->attributes())->validate();

        $values['name_ar'] = $this->cleanName('name_ar', $values['name_ar']);
        $values['normalized_name'] = $this->names->key($values['name_ar']);
        if ($values['normalized_name'] === '') {
            throw ValidationException::withMessages(['name_ar' => __('visa_catalog.name_letters')]);
        }
        if (mb_strlen($values['normalized_name']) > 120) {
            throw ValidationException::withMessages(['name_ar' => __('visa_catalog.name_too_long')]);
        }
        $values['name_en'] = $values['name_en'] === null ? null : $this->cleanName('name_en', $values['name_en'], true);
        $values['display_order'] = (int) $values['display_order'];
        if ($kind === 'service') {
            $values['requires_transport_route'] = filter_var($values['requires_transport_route'], FILTER_VALIDATE_BOOL) ? 1 : 0;
        }
        if (isset($values['country_id'])) {
            $values['country_id'] = (int) $values['country_id'];
        }

        return $values;
    }

    private function validatedFilters(string $kind, array $input, array $rules): array
    {
        if (in_array($kind, self::CHILDREN, true)) {
            $rules['country_id'] = ['nullable', 'integer', 'min:1'];
        }
        $this->rejectUnexpected($input, array_keys($rules));
        $values = Validator::make($input, $rules, [], $this->attributes() + ['search' => __('visa_catalog.search'), 'name' => __('visa_catalog.name')])->validate();
        foreach (['search', 'name'] as $field) {
            if (isset($values[$field])) {
                $values[$field] = $this->cleanName($field, $values[$field], true);
            }
        }
        if (isset($values['country_id'])) {
            $values['country_id'] = (int) $values['country_id'];
        }

        return $values;
    }

    private function rejectUnexpected(array $input, array $fields): void
    {
        if (array_diff_key($input, array_flip($fields)) !== []) {
            throw ValidationException::withMessages(['input' => __('visa_catalog.unexpected')]);
        }
    }

    private function cleanName(string $field, string $value, bool $optional = false): ?string
    {
        if (! $this->names->isSafe($value)) {
            throw ValidationException::withMessages([$field => __('visa_catalog.unsafe_name')]);
        }
        $value = $this->names->display($value);
        if ($value === '') {
            return $optional ? null : throw ValidationException::withMessages([$field => __('validation.required', ['attribute' => __('visa_catalog.'.$field)])]);
        }
        if (mb_strlen($value) > 120) {
            throw ValidationException::withMessages([$field => __('visa_catalog.name_too_long')]);
        }

        return $value;
    }

    private function attributes(): array
    {
        $attributes = [];
        foreach (['name_ar', 'name_en', 'status', 'display_order', 'requires_transport_route', 'country_id'] as $field) {
            $attributes[$field] = __('visa_catalog.'.$field);
        }

        return $attributes;
    }

    private function columns(string $kind): array
    {
        return [
            'id', ...(in_array($kind, self::CHILDREN, true) ? ['country_id'] : []), 'name_ar', 'name_en', 'status', 'display_order',
            ...($kind === 'service' ? ['requires_transport_route'] : []), 'created_at', 'updated_at',
        ];
    }

    /** Literal substring match: %, _ and the escape character itself are escaped under an explicit ESCAPE. */
    private function matches(Builder $group, string $term, string $key): void
    {
        $like = fn (string $value): string => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value).'%';
        $group->orWhereRaw("name_ar LIKE ? ESCAPE '!'", [$like($term)])->orWhereRaw("name_en LIKE ? ESCAPE '!'", [$like($term)]);
        if ($key !== '') {
            $group->orWhereRaw("normalized_name LIKE ? ESCAPE '!'", [$like($key)]);
        }
    }

    private function lockedCountry(int $id): ?object
    {
        return DB::connection('mariadb')->table('visa_countries')->where('id', $id)->lockForUpdate()->first(['id', 'status']);
    }

    private function assertParent(?object $country, string $status): void
    {
        if ($country === null) {
            throw ValidationException::withMessages(['country_id' => __('visa_catalog.country_missing')]);
        }
        if ($status === 'active' && $country->status !== 'active') {
            throw ValidationException::withMessages(['status' => __('visa_catalog.country_inactive')]);
        }
    }

    /** Locking current reads, so a child committed after this transaction's snapshot is still seen. */
    private function hasActiveChildren(int $countryId): bool
    {
        $database = DB::connection('mariadb');
        foreach (['visa_types', 'visa_services'] as $table) {
            if ($database->table($table)->where('country_id', $countryId)->where('status', 'active')->lockForUpdate()->first(['id']) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Locking (current) reads over the request row and every frozen snapshot that can name a visa supplier. */
    private function supplierUsed(int $id): bool
    {
        $database = DB::connection('mariadb');
        if ($database->table('visa_requests')->where('supplier_id', $id)->sharedLock()->exists()) {
            return true;
        }
        // Any depth, so a nested snapshot shape is matched too; the IDs are stored as JSON integers.
        foreach (['visa_request_versions' => 'approved_snapshot', 'visa_change_proposals' => 'proposed_snapshot'] as $table => $column) {
            if ($database->table($table)->whereRaw("JSON_CONTAINS(JSON_EXTRACT({$column}, '$**.supplier_id'), ?)", [(string) $id])->sharedLock()->exists()) {
                return true;
            }
        }

        return $database->table('visa_review_fields')->where('field_key', 'supplier_id')
            ->where(fn (Builder $group) => $group->whereRaw('JSON_CONTAINS(before_value, ?)', [(string) $id])->orWhereRaw('JSON_CONTAINS(proposed_value, ?)', [(string) $id]))
            ->sharedLock()->exists();
    }

    private function audit(object $user, string $kind, string $action, int $id, ?array $before, array $after): void
    {
        // Global catalog: department_id stays NULL; the actor's department is kept as a snapshot only.
        DB::connection('mariadb')->table('audit_events')->insert([
            'event_type' => 'visa_'.$kind.'.'.$action, 'actor_user_id' => $user->id,
            'actor_role_id' => $user->current_role_id, 'actor_department_id' => $user->current_department_id,
            'subject_type' => 'visa_'.$kind, 'subject_id' => $id, 'department_id' => null,
            'before_json' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_json' => json_encode($after, JSON_THROW_ON_ERROR),
            'result' => 'success', 'occurred_at' => DB::raw('UTC_TIMESTAMP(6)'),
        ]);
    }

    private function unique(string $kind, callable $action): mixed
    {
        try {
            return $action();
        } catch (QueryException $error) {
            $index = in_array($kind, self::CHILDREN, true) ? self::TABLES[$kind].'_country_normalized_name_unique' : self::TABLES[$kind].'_normalized_name_unique';
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062 || ! str_contains($error->getMessage(), $index)) {
                throw $error;
            }
            throw ValidationException::withMessages(['name_ar' => __('visa_catalog.duplicate')]);
        }
    }

    private function notFound(): never
    {
        throw ValidationException::withMessages(['catalog' => __('visa_catalog.not_found')]);
    }
}
