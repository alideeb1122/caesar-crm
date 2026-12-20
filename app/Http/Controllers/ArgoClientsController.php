<?php

namespace App\Http\Controllers;

use App\ArgoWorkspace\ArgoStaff;
use App\ArgoWorkspace\ClientCommands;
use App\ArgoWorkspace\ClientDirectory;
use App\ArgoWorkspace\ClientFields;
use App\ArgoWorkspace\ClientRules;
use App\ArgoWorkspace\FollowUps;
use App\ArgoWorkspace\Reach;
use App\Http\Controllers\Concerns\ArgoSpacePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * ARGO-SPACE-2: the Argo client and agency directory screens (cards and table, stage board, profile, add and edit) and
 * their writes. Reads go through ClientDirectory and writes through ClientCommands, both scoped by the reader's grants.
 */
final class ArgoClientsController extends Controller
{
    use ArgoSpacePages;

    public function __construct(private readonly ClientDirectory $clients, private readonly ClientCommands $commands, private readonly ArgoStaff $staff,
        private readonly FollowUps $followups) {}

    public function index(Request $request): Response
    {
        $reach = $this->seeing($request);
        $today = ClientRules::today();
        $filters = ['q' => is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 120) : null];
        foreach (ClientFields::FILTERS as $column) {
            $filters[$column] = is_string($request->query($column)) && $request->query($column) !== '' ? $request->query($column) : null;
        }
        $filters['segment'] = in_array($request->query('segment'), ClientRules::ACTIVITY_FILTERS, true) ? $request->query('segment') : null;
        $filters['scope'] = in_array($request->query('scope'), ClientRules::SCOPES, true) && $request->query('scope') !== 'all' ? $request->query('scope') : null;
        $filters['month'] = ClientRules::month($request->query('month')) ?? substr($today, 0, 7);
        foreach (['from', 'to'] as $key) {
            $filters[$key] = is_string($request->query($key)) && ClientFields::date($request->query($key)) ? $request->query($key) : null;
        }
        $filters['sort'] = in_array($request->query('sort'), ['name', 'recent', 'followup'], true) ? $request->query('sort') : 'name';
        $layout = $request->query('view') === 'table' ? 'table' : 'cards';
        $page = is_numeric($request->query('page')) ? (int) $request->query('page') : 1;

        return $this->screen($request, $reach, 'clients.index', ['directory' => $this->clients->directory($reach, $filters, $page), 'filters' => $filters,
            'layout' => $layout, 'today' => $today, 'pageTitle' => __('argo_clients.directory')]);
    }

    public function pipeline(Request $request): Response
    {
        $reach = $this->seeing($request);
        $clients = $this->clients->visible($reach);

        return $this->screen($request, $reach, 'clients.pipeline', ['clients' => $clients, 'stages' => ClientDirectory::stages($clients),
            'canEdit' => fn (object $client): bool => Reach::matches($reach->clients('edit'), ...ClientCommands::place($client)), 'today' => ClientRules::today(),
            'pageTitle' => __('argo_clients.pipeline')]);
    }

    public function show(Request $request, string $client): Response
    {
        $reach = $this->seeing($request);

        return $this->screen($request, $reach, 'clients.show', $this->clients->profile($reach, (int) $client) + ['today' => ClientRules::today(),
            'pageTitle' => __('argo_clients.profile')]);
    }

    public function create(Request $request): Response
    {
        $reach = $this->seeing($request);
        abort_unless($reach->mayClients('add'), 403);

        return $this->form($request, $reach, null);
    }

    public function edit(Request $request, string $client): Response
    {
        $reach = $this->seeing($request);
        $row = $this->clients->find($reach, (int) $client);
        abort_unless(Reach::matches($reach->clients('edit'), ...ClientCommands::place($row)), 403);

        return $this->form($request, $reach, $row);
    }

    /** A new client and, with a follow-up date, its first task are written in one transaction. */
    public function store(Request $request): RedirectResponse
    {
        return $this->write($request, fn (Reach $reach, int $actor, string $name): int => tap($this->commands->save($reach, $actor, $name, $request->all(), null),
            fn (int $id) => $this->followups->first($reach, $actor, $name, $id, $request->input('followup_on'))),
            $this->to($request, 'argo-space.clients.create'), fn (int $id): string => $this->to($request, 'argo-space.clients.show', ['client' => $id]), 'argo_clients.saved');
    }

    public function update(Request $request, string $client): RedirectResponse
    {
        $id = (int) $client;

        return $this->write($request, fn (Reach $reach, int $actor, string $name): int => $this->commands->save($reach, $actor, $name, $request->all(), $id),
            $this->to($request, 'argo-space.clients.edit', ['client' => $id]), $this->to($request, 'argo-space.clients.show', ['client' => $id]), 'argo_clients.saved');
    }

    /** The stage board and the activity control change one field; the reader returns to where they were. */
    public function change(Request $request, string $client): RedirectResponse
    {
        $column = $request->input('field') === 'activity_status' ? 'activity_status' : 'stage';
        $back = $request->input('from') === 'pipeline' ? $this->to($request, 'argo-space.clients.pipeline') : $this->to($request, 'argo-space.clients.show', ['client' => (int) $client]);

        return $this->write($request, fn (Reach $reach, int $actor) => $this->commands->change($reach, $actor, (int) $client, is_numeric($request->input('version')) ? (int) $request->input('version') : null,
            $column, $request->input('value')), $back, $back, 'argo_clients.saved');
    }

    public function note(Request $request, string $client): RedirectResponse
    {
        $back = $this->to($request, 'argo-space.clients.show', ['client' => (int) $client]).'#notes';

        return $this->write($request, fn (Reach $reach, int $actor) => $this->commands->note($reach, $actor, (int) $client, $request->input('note')), $back, $back, 'argo_clients.note_saved');
    }

    public function metric(Request $request, string $client): RedirectResponse
    {
        $back = $this->to($request, 'argo-space.clients.show', ['client' => (int) $client]).'#performance';

        return $this->write($request, fn (Reach $reach, int $actor) => $this->commands->metric($reach, $actor, (int) $client, $request->only(['month', 'tickets', 'gmv', 'revenue', 'cost', 'active_days'])),
            $back, $back, 'argo_clients.metric_saved');
    }

    private function seeing(Request $request): Reach
    {
        $reach = $this->reach($request);
        abort_unless($reach->mayClients('see'), 403);

        return $reach;
    }

    private function form(Request $request, Reach $reach, ?object $client): Response
    {
        $assigns = $client === null ? $reach->mayClients('assign') : Reach::matches($reach->clients('assign'), ...ClientCommands::place($client));
        $this->locale($request);

        return $this->screen($request, $reach, 'clients.form', ['client' => $client, 'assigns' => $assigns, 'tasks' => $client === null && $reach->mayClients('task'),
            'places' => $this->places($reach, $client === null ? 'add' : 'assign', $client), 'today' => ClientRules::today(),
            'assignees' => $assigns ? $this->staff->candidates(fn (Reach $person): bool => $person->mayClients('see')) : [],
            'parents' => $this->clients->choices($reach, $client === null ? null : (int) $client->id),
            'options' => ClientDirectory::options($client === null ? [] : [$client]),
            'pageTitle' => $client === null ? __('argo_clients.create') : __('argo_clients.edit', ['name' => $client->name])]);
    }

    /**
     * Active branches and teams the reader may place a client in; "whole" tells whether the branch without a team is
     * granted, so the form offers it only then. The save checks the place again.
     *
     * @return list<array{id: int, name: string, whole: bool, teams: list<array{id: int, name: string}>}>
     */
    private function places(Reach $reach, string $permission, ?object $client): array
    {
        $conditions = $reach->clients($permission);
        $column = app()->getLocale() === 'en' ? 'name_en' : 'name_ar';
        $database = DB::connection('mariadb');
        $teams = $database->table('argo_teams')->where('status', 'active')->orderBy('id')->get(['id', 'branch_id', $column.' as name'])->groupBy('branch_id');
        $places = [];
        foreach ($database->table('argo_branches')->where('status', 'active')->orderBy('id')->get(['id', $column.' as name']) as $branch) {
            $allowed = $conditions === null ? [null] : array_column(array_filter($conditions, fn (array $condition): bool => $condition['branch'] === (int) $branch->id), 'team');
            if ($allowed === [] && (int) ($client?->branch_id) !== (int) $branch->id) {
                continue;
            }
            $places[] = ['id' => (int) $branch->id, 'name' => (string) $branch->name,
                'whole' => in_array(null, $allowed, true) || ($client !== null && $client->team_id === null && (int) $client->branch_id === (int) $branch->id),
                'teams' => array_values(($teams[$branch->id] ?? collect())
                    ->filter(fn (object $team): bool => in_array(null, $allowed, true) || in_array((int) $team->id, $allowed, true) || (int) ($client?->team_id) === (int) $team->id)
                    ->map(fn (object $team): array => ['id' => (int) $team->id, 'name' => (string) $team->name])->all())];
        }

        return $places;
    }
}
