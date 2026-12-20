<?php

namespace App\Http\Controllers;

use App\ArgoWorkspace\ArgoStaff;
use App\ArgoWorkspace\ClientCommands;
use App\ArgoWorkspace\ClientDirectory;
use App\ArgoWorkspace\ClientRules;
use App\ArgoWorkspace\FollowUps;
use App\ArgoWorkspace\Reach;
use App\Http\Controllers\Concerns\ArgoSpacePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** ARGO-SPACE-2: the original follow-up centre and the follow-up form of one client. */
final class ArgoFollowUpsController extends Controller
{
    use ArgoSpacePages;

    public function __construct(private readonly FollowUps $followups, private readonly ClientDirectory $clients, private readonly ArgoStaff $staff) {}

    public function index(Request $request): Response
    {
        $reach = $this->seeing($request);
        $filter = in_array($request->query('filter'), FollowUps::FILTERS, true) ? $request->query('filter') : 'open';
        $q = is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 120) : '';
        $rows = $this->followups->list($reach, $filter, $q);
        $places = [];
        foreach ($this->clients->visible($reach) as $client) {
            $places[(int) $client->id] = Reach::matches($reach->clients('task'), ...ClientCommands::place($client));
        }

        return $this->screen($request, $reach, 'followups.index', ['rows' => $rows, 'filter' => $filter, 'q' => $q, 'counts' => $this->followups->counts($reach),
            'manages' => $places, 'today' => ClientRules::today(), 'pageTitle' => __('argo_clients.followups.title')]);
    }

    public function create(Request $request, string $client): Response
    {
        $reach = $this->seeing($request);
        $row = $this->clients->find($reach, (int) $client);
        abort_unless(Reach::matches($reach->clients('task'), ...ClientCommands::place($row)), 403);

        return $this->form($request, $reach, $row, null);
    }

    public function edit(Request $request, string $followup): Response
    {
        $reach = $this->seeing($request);
        $row = $this->followups->find($reach, (int) $followup);
        $client = $this->clients->find($reach, (int) $row->client_id);
        abort_unless(Reach::matches($reach->clients('task'), ...ClientCommands::place($client)), 403);

        return $this->form($request, $reach, $client, $row);
    }

    public function store(Request $request, string $client): RedirectResponse
    {
        $id = (int) $client;

        return $this->write($request, fn (Reach $reach, int $actor, string $name): int => $this->followups->save($reach, $actor, $name, $request->all(), null, $id),
            $this->to($request, 'argo-space.followups.create', ['client' => $id]), fn (int $clientId): string => $this->to($request, 'argo-space.clients.show', ['client' => $clientId]).'#followups',
            'argo_clients.followups.saved');
    }

    public function update(Request $request, string $followup): RedirectResponse
    {
        $id = (int) $followup;

        return $this->write($request, fn (Reach $reach, int $actor, string $name): int => $this->followups->save($reach, $actor, $name, $request->all(), $id, null),
            $this->to($request, 'argo-space.followups.edit', ['followup' => $id]), fn (int $clientId): string => $this->to($request, 'argo-space.clients.show', ['client' => $clientId]).'#followups',
            'argo_clients.followups.saved');
    }

    public function done(Request $request, string $followup): RedirectResponse
    {
        $back = $request->input('from') === 'centre' ? $this->to($request, 'argo-space.followups', ['filter' => $request->input('filter', 'open')]) : null;

        return $this->write($request, fn (Reach $reach, int $actor): int => $this->followups->setDone($reach, $actor, (int) $followup,
            is_numeric($request->input('version')) ? (int) $request->input('version') : null, $request->input('done') === '1'),
            $back ?? $this->to($request, 'argo-space.followups'),
            fn (int $clientId): string => $back ?? $this->to($request, 'argo-space.clients.show', ['client' => $clientId]).'#followups', 'argo_clients.followups.saved');
    }

    private function seeing(Request $request): Reach
    {
        $reach = $this->reach($request);
        abort_unless($reach->mayClients('see'), 403);

        return $reach;
    }

    private function form(Request $request, Reach $reach, object $client, ?object $followup): Response
    {
        $assigns = Reach::matches($reach->clients('tasks'), ...ClientCommands::place($client));
        $this->locale($request);

        // A legacy profile date opens the new task with that date; saving it moves the date into the task (FollowUps::save).
        $legacy = $followup === null && $request->query('legacy') === '1' && $client->followup_on !== null;

        return $this->screen($request, $reach, 'followups.form', ['client' => $client, 'followup' => $followup, 'assigns' => $assigns, 'legacy' => $legacy,
            'assignees' => $assigns ? $this->staff->candidates(fn (Reach $person): bool => Reach::matches($person->clients('see'), ...ClientCommands::place($client))) : [],
            'due' => $legacy ? substr((string) $client->followup_on, 0, 10) : ClientRules::today(), 'today' => ClientRules::today(),
            'pageTitle' => $followup === null ? __('argo_clients.followups.new') : __('argo_clients.followups.edit')]);
    }
}
