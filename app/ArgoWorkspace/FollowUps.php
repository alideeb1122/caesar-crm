<?php

namespace App\ArgoWorkspace;

use App\Identity\AccountName;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * ARGO-SPACE-2: the original follow-ups ("every follow-up has an owner and a due date"), each tied to one client. A
 * follow-up is visible with its client; managing it needs "task" at the client and giving it to someone else "tasks",
 * checked against the receiver's own grants. Without "tasks" the assignee and the owner text stay as they were (or the
 * reader), as in the original.
 *
 * ARGO-CLOSE-20: open follow-ups are the one source of a client's next date (ClientDirectory's next_due). A legacy profile
 * date stays as stored until a reader turns it into a task (input "legacy"), never deleted or converted in bulk.
 */
final class FollowUps
{
    public const FILTERS = ['open', 'late', 'today', 'done', 'all'];

    public function __construct(private readonly ClientCommands $clients, private readonly ArgoStaff $staff) {}

    /** @return list<object> visible follow-ups of the original filter and search, by due date */
    public function list(Reach $reach, string $filter, string $q): array
    {
        $today = ClientRules::today();
        $locale = app()->getLocale();
        $query = DB::connection('mariadb')->table('argo_client_followups as f')->join('argo_clients as c', 'c.id', '=', 'f.client_id')
            ->leftJoin('users as u', 'u.id', '=', 'f.assigned_user_id')
            ->select(['f.*', 'c.name as client_name', 'u.display_name_ar', 'u.display_name_en']);
        ClientDirectory::scope($query, $reach->clients('see'));
        match ($filter) {
            'done' => $query->whereNotNull('f.done_at'),
            'late' => $query->whereNull('f.done_at')->where('f.due_on', '<', $today),
            'today' => $query->whereNull('f.done_at')->where('f.due_on', $today),
            'all' => $query,
            default => $query->whereNull('f.done_at'),
        };
        $q = mb_strtolower(trim($q));

        return $query->orderBy('f.due_on')->orderBy('f.id')->get()
            ->map(function (object $row) use ($locale): object {
                $row->assignee = $row->display_name_ar === null ? '' : AccountName::display($row->display_name_ar, $row->display_name_en, $locale);

                return $row;
            })
            ->filter(fn (object $row): bool => $q === '' || str_contains(mb_strtolower(implode(' ', [$row->title, $row->owner_name, $row->results, $row->client_name])), $q))
            ->values()->all();
    }

    /** @return array{open: int, late: int, today: int} the original heading counts */
    public function counts(Reach $reach): array
    {
        $today = ClientRules::today();
        $query = ClientDirectory::scope(DB::connection('mariadb')->table('argo_client_followups as f')->join('argo_clients as c', 'c.id', '=', 'f.client_id')
            ->whereNull('f.done_at'), $reach->clients('see'));

        return ['open' => (clone $query)->count(), 'late' => (clone $query)->where('f.due_on', '<', $today)->count(), 'today' => (clone $query)->where('f.due_on', $today)->count()];
    }

    /** The user's own open follow-ups due today or late, for the menu; null when the user reaches no clients. */
    public function due(Reach $reach, int $userId): ?int
    {
        return ! $reach->mayClients('see') ? null : ClientDirectory::scope(DB::connection('mariadb')->table('argo_client_followups as f')->join('argo_clients as c', 'c.id', '=', 'f.client_id')
            ->whereNull('f.done_at')->where('f.assigned_user_id', $userId)->where('f.due_on', '<=', ClientRules::today()), $reach->clients('see'))->count();
    }

    /** The visible follow-up, or 404. */
    public function find(Reach $reach, int $id): object
    {
        $row = ClientDirectory::scope(DB::connection('mariadb')->table('argo_client_followups as f')->join('argo_clients as c', 'c.id', '=', 'f.client_id')
            ->where('f.id', $id), $reach->clients('see'))->first(['f.*', 'c.name as client_name']);

        return $row ?? throw new NotFoundHttpException;
    }

    /** Creates ($id null, for $clientId) or updates a follow-up and returns its client id. */
    public function save(Reach $reach, int $actorId, string $actorName, array $input, ?int $id, ?int $clientId): int
    {
        $database = DB::connection('mariadb');
        $old = $id === null ? null : $this->lock($id);
        $clientId = $old === null ? ($clientId ?? throw new NotFoundHttpException) : (int) $old->client_id;
        $client = $this->clients->lock($reach, $clientId, 'task');
        $this->current($old, AccessRows::id($input['version'] ?? null));
        $place = ClientCommands::place($client);
        $errors = [];
        $title = ClientFields::text($input['title'] ?? null, false, 'title');
        if ($title === null || mb_strlen($title) > 250) {
            $errors['title'] = __('argo_clients.errors.title');
        }
        $due = ClientFields::text($input['due_on'] ?? null, false, 'due_on');
        if ($due === null || ! ClientFields::date($due)) {
            $errors['due_on'] = __('argo_clients.errors.due');
        }
        $priority = ClientFields::text($input['priority'] ?? null, false, 'priority');
        if ($priority !== null && ! in_array($priority, ClientFields::OPTIONS['priority'], true) && $priority !== $old?->priority) {
            $errors['priority'] = __('argo_clients.errors.option');
        }
        $text = [];
        foreach (['notes', 'results'] as $column) {
            $text[$column] = ClientFields::text($input[$column] ?? null, true, $column);
            if ($text[$column] !== null && mb_strlen($text[$column]) > 4000) {
                $errors[$column] = __('argo_clients.errors.too_long', ['max' => 4000]);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if (Reach::matches($reach->clients('tasks'), ...$place)) {
            $assignee = AccessRows::id($input['assigned_user_id'] ?? null);
            $owner = ClientFields::text($input['owner_name'] ?? null, false, 'owner_name');
            if ($owner !== null && mb_strlen($owner) > 150) {
                throw ValidationException::withMessages(['owner_name' => __('argo_clients.errors.too_long', ['max' => 150])]);
            }
            $receiving = $assignee !== null && $assignee !== ($old === null ? null : (int) $old->assigned_user_id);
            if ($receiving && ! Reach::matches(($assignee === $reach->userId && ! $reach->owner ? $reach : $this->staff->reach($assignee))->clients('see'), ...$place)) {
                throw ValidationException::withMessages(['assigned_user_id' => __('argo_clients.errors.receiver')]);
            }
        } else {
            $assignee = $old === null ? ($reach->owner ? null : $reach->userId) : ($old->assigned_user_id === null ? null : (int) $old->assigned_user_id);
            $owner = $old?->owner_name ?? $actorName;
        }
        $now = AccessLog::now();
        $row = ['title' => $title, 'owner_name' => $owner, 'assigned_user_id' => $assignee, 'due_on' => $due, 'priority' => $priority] + $text
            + ['updated_by_user_id' => $actorId, 'updated_at' => $now];
        if ($old === null) {
            $database->table('argo_client_followups')->insert($row + ['client_id' => $clientId, 'created_by_user_id' => $actorId, 'version' => 1, 'created_at' => $now]);
        } else {
            $database->table('argo_client_followups')->where('id', $id)->update($row + ['version' => (int) $old->version + 1]);
        }
        $this->clients->event($clientId, $actorId, 'followup', $title);
        if ($old === null && ($input['legacy'] ?? null) === '1' && $client->followup_on !== null) {
            // The reader turned the client's legacy profile date into this task: the date now lives only in the task.
            $database->table('argo_clients')->where('id', $clientId)->update(['followup_on' => null, 'version' => (int) $client->version + 1,
                'updated_by_user_id' => $actorId, 'updated_at' => $now]);
            $this->clients->event($clientId, $actorId, 'updated', __('argo_clients.events.legacy_date', ['detail' => substr((string) $client->followup_on, 0, 10)]));
        }

        return $clientId;
    }

    /**
     * ARGO-CLOSE-20: the first task of a client just created with a follow-up date, in the same transaction, so the client
     * and its task are saved together or not at all. It follows save(): "task" at the client, and the client's assignee
     * and account owner only with "tasks". Without "task" the date is refused on the form field.
     */
    public function first(Reach $reach, int $actorId, string $actorName, int $clientId, mixed $due): void
    {
        $due = ClientFields::text($due, false, 'followup_on');
        if ($due === null) {
            return;
        }
        $client = $this->clients->lock($reach, $clientId, 'see');
        $place = ClientCommands::place($client);
        if (! Reach::matches($reach->clients('task'), ...$place)) {
            throw ValidationException::withMessages(['followup_on' => __('argo_clients.errors.followup_task')]);
        }
        $this->save($reach, $actorId, $actorName, ['title' => mb_substr(__('argo_clients.followups.first_title', ['name' => $client->name]), 0, 250), 'due_on' => $due,
            'priority' => in_array($client->priority, ClientFields::OPTIONS['priority'], true) ? $client->priority : null,
            'assigned_user_id' => $place[2], 'owner_name' => $client->owner_name ?? $actorName], null, $clientId);
    }

    /** Marks a follow-up done or opens it again; returns its client id. */
    public function setDone(Reach $reach, int $actorId, int $id, ?int $version, bool $done): int
    {
        $old = $this->lock($id);
        $this->clients->lock($reach, (int) $old->client_id, 'task');
        $this->current($old, $version);
        if (($old->done_at !== null) !== $done) {
            DB::connection('mariadb')->table('argo_client_followups')->where('id', $id)->update(['done_at' => $done ? AccessLog::now() : null,
                'version' => (int) $old->version + 1, 'updated_by_user_id' => $actorId, 'updated_at' => AccessLog::now()]);
            $this->clients->event((int) $old->client_id, $actorId, $done ? 'followup_done' : 'followup_open', $old->title);
        }

        return (int) $old->client_id;
    }

    /** Locked first, then its client's scope is checked, then its version, so an out-of-scope follow-up is only ever 404. */
    private function lock(int $id): object
    {
        return DB::connection('mariadb')->table('argo_client_followups')->where('id', $id)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
    }

    private function current(?object $row, ?int $version): void
    {
        if ($row !== null && (int) $row->version !== $version) {
            throw AccessRows::stale();
        }
    }
}
