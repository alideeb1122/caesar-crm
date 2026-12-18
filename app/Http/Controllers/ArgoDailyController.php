<?php

namespace App\Http\Controllers;

use App\ArgoWorkspace\ClientFields;
use App\ArgoWorkspace\ClientRules;
use App\ArgoWorkspace\DailyPlan;
use App\ArgoWorkspace\Reach;
use App\Http\Controllers\Concerns\ArgoSpacePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** ARGO-SPACE-2: the original "My day" screen: day, department and branch inside the reader's grants, the plan and outcomes. */
final class ArgoDailyController extends Controller
{
    use ArgoSpacePages;

    public function __construct(private readonly DailyPlan $plan) {}

    public function index(Request $request): Response
    {
        $reach = $this->reach($request);
        $departments = $reach->departments();
        abort_if($departments === [], 403);
        $this->locale($request);
        $day = is_string($request->query('day')) && ClientFields::date($request->query('day')) ? $request->query('day') : ClientRules::today();
        $department = in_array($request->query('department'), $departments, true) ? $request->query('department') : null;
        $branches = $this->branches($reach, $department === null ? $departments : [$department], 'ops');
        $branch = is_numeric($request->query('branch')) && isset($branches[(int) $request->query('branch')]) ? (int) $request->query('branch') : null;
        $creates = $reach->owner || collect($departments)->contains(fn (string $name): bool => $reach->branches($name, 'new') !== []);
        $planDepartment = $department ?? $departments[0];

        return $this->screen($request, $reach, 'daily', ['plan' => $this->plan->day($reach, $day, $department, $branch), 'day' => $day,
            'department' => $department, 'branch' => $branch, 'departments' => $departments, 'branches' => $branches, 'creates' => $creates,
            'planDepartments' => array_values(array_filter($departments, fn (string $name): bool => $reach->branches($name, 'new') !== [])),
            'planBranches' => $this->branches($reach, [$planDepartment], 'new'), 'planDepartment' => $planDepartment,
            'assignees' => $creates ? $this->plan->assignees($reach, $planDepartment, $branch) : [], 'pageTitle' => __('argo_home.daily.title')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $back = $this->to($request, 'argo-space.daily', array_filter(['day' => $request->input('day'), 'department' => $request->input('department'),
            'branch' => $request->input('branch_id')], 'is_string'));

        return $this->write($request, fn (Reach $reach, int $actor): int => $this->plan->create($reach, $actor, $request->only(['day', 'cutoff', 'department', 'branch_id', 'assignee_user_id'])),
            $back, $back, 'argo_home.daily.created');
    }

    public function outcome(Request $request, string $task): RedirectResponse
    {
        $back = $this->to($request, 'argo-space.daily', array_filter(['day' => $request->input('day'), 'department' => $request->input('department'),
            'branch' => $request->input('branch')], 'is_string'));

        return $this->write($request, fn (Reach $reach, int $actor) => $this->plan->outcome($reach, $actor, (int) $task,
            is_numeric($request->input('version')) ? (int) $request->input('version') : null, $request->input('status'), $request->input('notes')), $back, $back, 'argo_home.daily.saved');
    }

    /** @return array<int, string> active branches of the departments where the reader holds $permission */
    private function branches(Reach $reach, array $departments, string $permission): array
    {
        $ids = [];
        foreach ($departments as $department) {
            $branches = $reach->branches($department, $permission);
            if ($branches === null) {
                $ids = null;
                break;
            }
            $ids = [...$ids, ...$branches];
        }
        $column = app()->getLocale() === 'en' ? 'name_en' : 'name_ar';

        return DB::connection('mariadb')->table('argo_branches')->where('status', 'active')->when($ids !== null, fn ($query) => $query->whereIn('id', $ids ?: [0]))
            ->orderBy('id')->pluck($column, 'id')->all();
    }
}
