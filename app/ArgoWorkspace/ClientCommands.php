<?php

namespace App\ArgoWorkspace;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * ARGO-SPACE-2: every write of the Argo client directory, following the original save rules. The caller holds the
 * reader's session transaction and passes a Reach read inside it. Each command checks one permission at the client's
 * actual place:
 *
 * - add a client: "add" at the new place; without "assign" the reader becomes the assignee and the account owner text is
 *   the reader's name, as in the original.
 * - edit: "edit" at the current and the new place. Changing branch, team or assignee also needs "assign" at both.
 * - the receiving assignee must reach the client with their own grants ("see" at that place).
 * - a parent account must be visible to the reader, never the client itself or one of its sub-accounts.
 * - external id and agency code are separate and each unique when entered.
 * - monthly performance needs "metrics" and "money" at the client.
 * - ARGO-CLOSE-20: a place refused inside a granted branch is a team error (missing or outside the grant), otherwise a
 *   branch error. A new client's follow-up date is not stored; the caller turns it into the first task.
 */
final class ClientCommands
{
    public function __construct(private readonly ArgoStaff $staff) {}

    /** Creates ($id null) or updates a client from the form and returns its id. */
    public function save(Reach $reach, int $actorId, string $actorName, array $input, ?int $id): int
    {
        $database = DB::connection('mariadb');
        $old = $id === null ? null : $this->lock($reach, $id, 'edit', AccessRows::id($input['version'] ?? null) ?? -1);
        if ($old === null && ! $reach->mayClients('add')) {
            throw new AccessDeniedHttpException;
        }
        $values = ClientFields::values($input, $old);
        $before = $old === null ? null : self::place($old);
        $assigns = $before === null ? $reach->mayClients('assign') : Reach::matches($reach->clients('assign'), ...$before);
        if ($assigns) {
            $place = [AccessRows::id($input['branch_id'] ?? null), AccessRows::id($input['team_id'] ?? null), AccessRows::id($input['assigned_user_id'] ?? null)];
        } else {
            $place = $before ?? [AccessRows::id($input['branch_id'] ?? null), AccessRows::id($input['team_id'] ?? null), $reach->owner ? null : $reach->userId];
            $values['owner_name'] = $old?->owner_name ?? $actorName;
        }
        $this->checkPlace($place, $before);
        $permission = $old === null ? 'add' : 'edit';
        if (! Reach::matches($reach->clients($permission), ...$place)) {
            // Inside a granted branch only the team is wrong: name the team field, and say when the whole branch is not granted.
            $inBranch = $place[0] !== null && in_array($place[0], array_column($reach->clients($permission) ?? [], 'branch'), true);
            throw ValidationException::withMessages($inBranch ? ['team_id' => __('argo_clients.errors.'.($place[1] === null ? 'team_required' : 'team_outside'))]
                : ['branch_id' => __('argo_clients.errors.outside')]);
        }
        if ($old === null) {
            // A new client's next follow-up date becomes its first task (FollowUps::first), not a separate profile date.
            $values['followup_on'] = null;
        }
        $moved = $before !== null && $before !== $place;
        $handedOver = $place[2] !== null && $place[2] !== $reach->userId;
        if (($moved && ! Reach::matches($reach->clients('assign'), ...$before))
            || (($moved || ($before === null && $handedOver)) && ! Reach::matches($reach->clients('assign'), $place[0], $place[1], null))) {
            throw ValidationException::withMessages(['assigned_user_id' => __('argo_clients.errors.assign')]);
        }
        if ($place[2] !== null && ($before === null || $moved)) {
            $receiver = $place[2] === $reach->userId && ! $reach->owner ? $reach : $this->staff->reach($place[2]);
            if (! Reach::matches($receiver->clients('see'), ...$place)) {
                throw ValidationException::withMessages(['assigned_user_id' => __('argo_clients.errors.receiver')]);
            }
        }
        $values['parent_id'] = $this->parent($reach, $old, AccessRows::id($input['parent_id'] ?? null));
        foreach (['external_id' => 'external_taken', 'agency_code' => 'agency_taken'] as $column => $message) {
            if ($values[$column] !== null && $database->table('argo_clients')->where($column, $values[$column])->when($id !== null, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                throw ValidationException::withMessages([$column => __('argo_clients.errors.'.$message)]);
            }
        }
        $now = AccessLog::now();
        $row = $values + ['branch_id' => $place[0], 'team_id' => $place[1], 'assigned_user_id' => $place[2], 'updated_by_user_id' => $actorId, 'updated_at' => $now];
        try {
            if ($old === null) {
                $id = (int) $database->table('argo_clients')->insertGetId($row + ['created_by_user_id' => $actorId, 'version' => 1, 'created_at' => $now]);
                $this->event($id, $actorId, 'created', $values['name']);
            } else {
                $database->table('argo_clients')->where('id', $id)->update($row + ['version' => (int) $old->version + 1]);
                $this->event($id, $actorId, 'updated', $values['name']);
            }
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['external_id' => __('argo_clients.errors.external_taken')]);
        }
        if ($old !== null && $old->stage !== $values['stage']) {
            $this->event($id, $actorId, 'stage', $values['stage']);
        }
        if ($old !== null && (int) $old->assigned_user_id !== (int) $place[2]) {
            $this->event($id, $actorId, 'assigned', null);
        }
        if ($old !== null && $old->activity_status !== $values['activity_status']) {
            $this->event($id, $actorId, 'activity', $values['activity_status']);
        }

        return $id;
    }

    /** One field from the stage board or the activity control: stage or activity_status. */
    public function change(Reach $reach, int $actorId, int $id, ?int $version, string $column, mixed $value): void
    {
        if (! in_array($column, ['stage', 'activity_status'], true)) {
            throw new NotFoundHttpException;
        }
        $old = $this->lock($reach, $id, 'edit', $version ?? -1);
        $value = ClientFields::option($column, $value, $old);
        if ($value === $old->{$column}) {
            return;
        }
        DB::connection('mariadb')->table('argo_clients')->where('id', $id)
            ->update([$column => $value, 'version' => (int) $old->version + 1, 'updated_by_user_id' => $actorId, 'updated_at' => AccessLog::now()]);
        $this->event($id, $actorId, $column === 'stage' ? 'stage' : 'activity', $value);
    }

    /** A dated status update with its author, kept apart from the profile notes. */
    public function note(Reach $reach, int $actorId, int $id, mixed $body): void
    {
        $this->lock($reach, $id, 'edit');
        $text = ClientFields::text($body, true, 'note');
        if ($text === null || mb_strlen($text) > 4000) {
            throw ValidationException::withMessages(['note' => __('argo_clients.errors.note')]);
        }
        $now = AccessLog::now();
        $database = DB::connection('mariadb');
        $database->table('argo_client_notes')->insert(['client_id' => $id, 'body' => $text, 'author_user_id' => $actorId, 'created_at' => $now]);
        $database->table('argo_clients')->where('id', $id)->update(['last_note_at' => $now]);
        $this->event($id, $actorId, 'note', mb_substr($text, 0, 250));
    }

    /** The month's recorded totals of one client; a second save for the same month replaces them. */
    public function metric(Reach $reach, int $actorId, int $id, array $input): void
    {
        $client = $this->lock($reach, $id, 'metrics');
        if (! Reach::matches($reach->clients('money'), ...self::place($client))) {
            throw new AccessDeniedHttpException;
        }
        $month = ClientRules::month($input['month'] ?? null);
        $values = ['tickets' => self::integer($input['tickets'] ?? '0', 4294967295), 'active_days' => self::integer($input['active_days'] ?? '0', 31)];
        foreach (['gmv', 'revenue', 'cost'] as $column) {
            $value = is_scalar($input[$column] ?? null) ? trim((string) $input[$column]) : '';
            $values[$column] = $value === '' ? '0' : (preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $value) === 1 ? $value : null);
        }
        $errors = array_map(fn () => __('argo_clients.errors.number'), array_filter($values, fn ($value): bool => $value === null));
        if ($month === null) {
            $errors['month'] = __('argo_clients.errors.month');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $database = DB::connection('mariadb');
        $now = AccessLog::now();
        $row = $database->table('argo_client_metrics')->where('client_id', $id)->where('month', $month)->lockForUpdate()->first();
        if ($row === null) {
            $database->table('argo_client_metrics')->insert($values + ['client_id' => $id, 'month' => $month, 'updated_by_user_id' => $actorId, 'version' => 1,
                'created_at' => $now, 'updated_at' => $now]);
        } else {
            $database->table('argo_client_metrics')->where('id', $row->id)->update($values + ['updated_by_user_id' => $actorId, 'version' => (int) $row->version + 1, 'updated_at' => $now]);
        }
        $this->event($id, $actorId, 'metric', $month);
    }

    /** The client locked for update: unknown or out of scope is 404, visible without $permission 403, a stale version refused. */
    public function lock(Reach $reach, int $id, string $permission, ?int $version = null): object
    {
        $client = DB::connection('mariadb')->table('argo_clients')->where('id', $id)->lockForUpdate()->first();
        if ($client === null || ! Reach::matches($reach->clients('see'), ...self::place($client))) {
            throw new NotFoundHttpException;
        }
        if (! Reach::matches($reach->clients($permission), ...self::place($client))) {
            throw new AccessDeniedHttpException;
        }
        if ($version !== null && (int) $client->version !== $version) {
            throw AccessRows::stale();
        }

        return $client;
    }

    public function event(int $clientId, int $actorId, string $action, ?string $detail): void
    {
        DB::connection('mariadb')->table('argo_client_events')->insert(['client_id' => $clientId, 'actor_user_id' => $actorId, 'action' => $action,
            'detail' => $detail === null ? null : mb_substr($detail, 0, 250), 'created_at' => AccessLog::now()]);
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int} branch, team and assignee of a client row */
    public static function place(object $client): array
    {
        return [$client->branch_id === null ? null : (int) $client->branch_id, $client->team_id === null ? null : (int) $client->team_id,
            $client->assigned_user_id === null ? null : (int) $client->assigned_user_id];
    }

    /** A new or changed place must be an active branch, and an active team of that branch. */
    private function checkPlace(array $place, ?array $before): void
    {
        [$branch, $team] = $place;
        if ($team !== null && $branch === null) {
            throw ValidationException::withMessages(['team_id' => __('argo_clients.errors.team')]);
        }
        if ($before !== null && $before[0] === $branch && $before[1] === $team) {
            return;
        }
        $database = DB::connection('mariadb');
        if ($branch !== null && ! $database->table('argo_branches')->where('id', $branch)->where('status', 'active')->sharedLock()->exists()) {
            throw ValidationException::withMessages(['branch_id' => __('argo_clients.errors.branch')]);
        }
        if ($team !== null && ! $database->table('argo_teams')->where('id', $team)->where('branch_id', $branch)->where('status', 'active')->sharedLock()->exists()) {
            throw ValidationException::withMessages(['team_id' => __('argo_clients.errors.team')]);
        }
    }

    /** The parent to store: a parent the reader cannot see stays as it was; a new one must be visible and not circular. */
    private function parent(Reach $reach, ?object $old, ?int $parent): ?int
    {
        $database = DB::connection('mariadb');
        $visible = fn (int $id): bool => ClientDirectory::scope($database->table('argo_clients as c')->where('c.id', $id), $reach->clients('see'))->exists();
        if ($old?->parent_id !== null && ! $visible((int) $old->parent_id)) {
            return (int) $old->parent_id;
        }
        if ($parent === null) {
            return null;
        }
        if (($old !== null && $parent === (int) $old->id) || ! $visible($parent)) {
            throw ValidationException::withMessages(['parent_id' => __('argo_clients.errors.parent')]);
        }
        for ($seen = [], $next = $parent; $old !== null && $next !== null; $next = $database->table('argo_clients')->where('id', $next)->value('parent_id')) {
            $next = (int) $next;
            if ($next === (int) $old->id || isset($seen[$next])) {
                throw ValidationException::withMessages(['parent_id' => __('argo_clients.errors.circular')]);
            }
            $seen[$next] = true;
        }

        return $parent;
    }

    private static function integer(mixed $value, int $max): ?int
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^\d{1,10}$/', $value) === 1 && (int) $value <= $max ? (int) $value : null;
    }
}
