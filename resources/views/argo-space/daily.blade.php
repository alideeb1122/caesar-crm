@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original "My day": day, department and branch within the reader's grants, five figures, the tasks with their
     outcomes, reservation production and, for team supervisors, today's team progress. --}}
@php
    $filters = array_filter(['day' => $day, 'department' => $department, 'branch' => $branch === null ? null : (string) $branch]);
@endphp
@section('content')
    <div class="page-heading d-flex justify-content-between align-items-center gap-3 mb-3">
        <div><h1 class="h4 mb-1">{{ __('argo_home.daily.title') }}</h1><p class="text-body-secondary mb-0">{{ __('argo_home.daily.intro') }}</p></div>
    </div>
    @if($creates && $planDepartments !== [])
        <details class="card card-body mb-3" @if($errors->hasAny(['day', 'cutoff', 'assignee_user_id'])) open @endif>
            <summary class="btn btn-primary align-self-start">{{ __('argo_home.daily.create') }}</summary>
            <h2 class="h5 mt-3">{{ __('argo_home.daily.plan_title') }}</h2>
            <form class="argo-form-grid" method="post" action="{{ $space('daily.store') }}" data-busy-form>
                @csrf
                <label>{{ __('argo_home.daily.plan_date') }}<input class="form-control" type="date" name="day" value="{{ old('day', $day) }}" required dir="ltr"></label>
                <label>{{ __('argo_home.daily.cutoff') }}<input class="form-control" type="time" name="cutoff" value="{{ old('cutoff', '13:00') }}" dir="ltr"></label>
                <label>{{ __('argo_home.daily.department') }}<select class="form-select" name="department">
                    @foreach($planDepartments as $name)<option value="{{ $name }}" @selected(old('department', $planDepartment) === $name)>{{ __('argo_home.daily.departments.'.$name) }}</option>@endforeach
                </select></label>
                <label>{{ __('argo_home.daily.branch') }}<select class="form-select" name="branch_id" required>
                    @foreach($planBranches as $id => $name)<option value="{{ $id }}" @selected((string) old('branch_id', $branch) === (string) $id)>{{ $name }}</option>@endforeach
                </select></label>
                <label>{{ __('argo_home.daily.assignee') }}<select class="form-select" name="assignee_user_id">
                    @foreach($assignees as $userId => $name)<option value="{{ $userId }}" @selected((string) old('assignee_user_id', $reach->owner ? '' : $reach->userId) === (string) $userId)>{{ $name }}</option>@endforeach
                </select></label>
                <p class="alert alert-info argo-field-wide mb-0">{{ __('argo_home.daily.plan_notice') }}</p>
                <div><button class="btn btn-primary" type="submit">{{ __('argo_home.daily.submit') }}</button></div>
            </form>
        </details>
    @endif
    <form class="card card-body argo-filters mb-3" method="get" action="{{ $space('daily') }}">
        <input type="hidden" name="lang" value="{{ $locale }}">
        <label>{{ __('argo_home.daily.date') }}<input class="form-control" type="date" name="day" value="{{ $day }}" dir="ltr"></label>
        <label>{{ __('argo_home.daily.department') }}<select class="form-select" name="department"><option value="">{{ __('argo_home.daily.all_departments') }}</option>
            @foreach($departments as $name)<option value="{{ $name }}" @selected($department === $name)>{{ __('argo_home.daily.departments.'.$name) }}</option>@endforeach
        </select></label>
        <label>{{ __('argo_home.daily.branch') }}<select class="form-select" name="branch"><option value="">{{ __('argo_home.daily.all_branches') }}</option>
            @foreach($branches as $id => $name)<option value="{{ $id }}" @selected($branch === $id)>{{ $name }}</option>@endforeach
        </select></label>
        <button class="btn btn-primary" type="submit">{{ __('argo_home.daily.show') }}</button>
    </form>
    <div class="argo-kpis" data-argo-daily-kpis>
        @foreach(['tasks' => $plan['total'], 'done' => $plan['done'], 'blocked' => $plan['blocked'], 'completion' => $plan['completion'] === null ? null : $plan['completion'].'%', 'tickets' => $plan['tickets']] as $key => $figure)
            <div class="card card-body"><strong dir="ltr">{{ $figure ?? '—' }}</strong><span>{{ __('argo_home.daily.kpis.'.$key) }}</span></div>
        @endforeach
    </div>
    <section class="argo-daily-list mt-3">
        @forelse($plan['tasks'] as $task)
            <article class="card card-body argo-daily-row">
                <span @class(['argo-daily-result', 'is-'.$task->status]) aria-label="{{ __('argo_home.daily.status.'.$task->status) }}">{{ $task->status === 'resolved' ? '✓' : ($task->status === 'blocked' ? '✕' : '○') }}</span>
                <div>
                    <small>{{ __('argo_home.daily.departments.'.$task->department) }} · <bdi>{{ $task->branch }}</bdi> · <bdi>{{ $task->assignee }}</bdi></small>
                    <strong class="d-block"><bdi>{{ $task->label }}</bdi></strong>
                    @if($task->notes)<p class="argo-pre mb-0"><bdi>{{ $task->notes }}</bdi></p>@endif
                </div>
                @if($task->can_update)
                    <div class="argo-daily-actions">
                        @foreach(['resolved' => 'complete', 'blocked' => 'block'] as $status => $label)
                            <details>
                                <summary class="btn btn-sm btn-label-{{ $status === 'resolved' ? 'success' : 'danger' }}" aria-label="{{ __('argo_home.daily.'.$label) }}">{{ $status === 'resolved' ? '✓' : '✕' }}</summary>
                                <form data-busy-form method="post" action="{{ $space('daily.outcome', ['task' => $task->id]) }}">
                                    @csrf<input type="hidden" name="status" value="{{ $status }}"><input type="hidden" name="version" value="{{ $task->version }}">
                                    @foreach($filters as $name => $kept)<input type="hidden" name="{{ $name }}" value="{{ $kept }}">@endforeach
                                    <label class="form-label" for="argo-outcome-{{ $task->id }}-{{ $status }}">{{ __('argo_home.daily.outcome_notes') }}</label>
                                    <textarea class="form-control" id="argo-outcome-{{ $task->id }}-{{ $status }}" name="notes" rows="2" maxlength="4000" dir="auto" @if($status === 'blocked') required @endif>{{ $task->notes }}</textarea>
                                    <button class="btn btn-sm btn-primary mt-2" type="submit">{{ __('argo_home.daily.save_outcome') }}</button>
                                </form>
                            </details>
                        @endforeach
                    </div>
                @endif
            </article>
        @empty
            <div class="card card-body argo-quiet">{{ __('argo_home.daily.empty') }}</div>
        @endforelse
    </section>
    <h2 class="h5 mt-4">{{ __('argo_home.daily.production') }}</h2>
    <div class="card card-body argo-quiet">{{ __('argo_home.daily.production_missing') }}</div>
    @if($plan['team'] !== null)
        <section class="card mt-4">
            <h2 class="h5 card-header">{{ __('argo_home.daily.team') }}</h2>
            <div class="table-responsive argo-table">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('argo_home.daily.employee') }}</th><th scope="col">{{ __('argo_home.daily.tasks') }}</th><th scope="col">✓</th><th scope="col">✕</th><th scope="col">{{ __('argo_home.daily.tickets') }}</th></tr></thead>
                    <tbody>
                        @foreach($plan['team'] as $row)
                            <tr><td><bdi>{{ $row['name'] }}</bdi></td><td>{{ $row['tasks'] }}</td><td>{{ $row['resolved'] }}</td><td>{{ $row['blocked'] }}</td><td>—</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@endsection
