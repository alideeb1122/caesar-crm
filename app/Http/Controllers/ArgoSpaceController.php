<?php

namespace App\Http\Controllers;

use App\ArgoWorkspace\ClientDirectory;
use App\ArgoWorkspace\ClientFields;
use App\ArgoWorkspace\ClientRules;
use App\ArgoWorkspace\SalesHome;
use App\ArgoWorkspace\WorkspaceAccess;
use App\Http\Controllers\Concerns\ArgoSpacePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ARGO-SPACE-2: the Argo workspace home. As in the original, the Owner and sales readers open the sales workspace,
 * operations and reservations readers open "My day", and a reader with neither sees their access summary.
 */
final class ArgoSpaceController extends Controller
{
    use ArgoSpacePages;

    public function home(Request $request, ClientDirectory $clients, WorkspaceAccess $access): Response|RedirectResponse
    {
        $reach = $this->reach($request);
        $landing = $reach->landing();
        if ($landing === 'daily') {
            return redirect()->to($this->to($request, 'argo-space.daily'));
        }
        if ($landing === 'access') {
            return $this->access($request, $access);
        }

        return $this->sales($request, $clients, $access);
    }

    /** The original sales workspace, for any reader who may see clients. */
    public function sales(Request $request, ClientDirectory $clients, WorkspaceAccess $access): Response
    {
        $reach = $this->reach($request);
        abort_unless($reach->mayClients('see'), 403);
        $this->locale($request);
        $today = ClientRules::today();
        $month = ClientRules::month($request->query('month')) ?? substr($today, 0, 7);
        $from = is_string($request->query('from')) && ClientFields::date($request->query('from')) ? $request->query('from') : null;
        $to = is_string($request->query('to')) && ClientFields::date($request->query('to')) ? $request->query('to') : null;
        $reversed = $from !== null && $to !== null && $from > $to;
        if ($reversed) {
            $from = $to = null;
        }
        $pulse = in_array($request->query('pulse'), SalesHome::PULSE, true) ? $request->query('pulse') : 'all';
        $metric = in_array($request->query('metric'), SalesHome::METRICS, true) ? $request->query('metric') : 'tickets';

        return $this->screen($request, $reach, 'home', ['home' => $clients->home($reach, $month, $from, $to, $pulse, $metric),
            'month' => $month, 'from' => $from, 'to' => $to, 'reversed' => $reversed,
            'grants' => $reach->owner ? [] : $access->summary($reach->userId), 'pageTitle' => __('argo_home.sales.title')]);
    }

    /** The staff reader's grants, one card per grant; the Owner manages access instead. */
    public function access(Request $request, WorkspaceAccess $access): Response|RedirectResponse
    {
        $reach = $this->reach($request);
        $this->locale($request);
        if ($reach->owner) {
            return redirect()->route('owner.argo-access.index', ['lang' => $this->locale($request)]);
        }

        return $this->screen($request, $reach, 'access', ['grants' => $access->summary($reach->userId), 'pageTitle' => __('argo_space.my_access')]);
    }
}
