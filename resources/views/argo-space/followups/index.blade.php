@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original follow-up centre: open/overdue/today/done/all, search, and complete or reopen with permission. --}}
@section('content')
    <div class="page-heading mb-3">
        <h1 class="h4 mb-1">{{ __('argo_clients.followups.title') }}</h1>
        <p class="text-body-secondary mb-0">{{ __('argo_clients.followups.counts', ['late' => $counts['late'], 'today' => $counts['today']]) }}</p>
    </div>
    <form class="card card-body argo-filters mb-3" method="get" action="{{ $space('followups') }}" role="search">
        <input type="hidden" name="lang" value="{{ $locale }}">
        <label>{{ __('argo_clients.followups.filter') }}<select class="form-select" name="filter">
            @foreach(\App\ArgoWorkspace\FollowUps::FILTERS as $option)<option value="{{ $option }}" @selected($filter === $option)>{{ __('argo_clients.followups.filters.'.$option) }}</option>@endforeach
        </select></label>
        <label class="flex-grow-1"><span class="visually-hidden">{{ __('argo_clients.followups.search') }}</span>
            <input class="form-control" type="search" name="q" value="{{ $q }}" maxlength="120" dir="auto" placeholder="{{ __('argo_clients.followups.search') }}"></label>
        <button class="btn btn-primary" type="submit">{{ __('argo_clients.apply') }}</button>
    </form>
    <section class="card">
        <div class="table-responsive argo-table">
            <table class="table">
                <thead><tr>@foreach(['followup', 'client', 'owner', 'due', 'priority', 'status', 'results', 'actions'] as $head)<th scope="col">{{ __('argo_clients.followups.head.'.$head) }}</th>@endforeach</tr></thead>
                <tbody>
                    @forelse($rows as $row)
                        @php
                            $late = $row->done_at === null && $row->due_on < $today;
                            $manage = $manages[(int) $row->client_id] ?? false;
                        @endphp
                        <tr>
                            <td><bdi>{{ $row->title }}</bdi></td>
                            <td><a href="{{ $space('clients.show', ['client' => $row->client_id]) }}"><bdi>{{ $row->client_name }}</bdi></a></td>
                            <td><bdi>{{ $row->owner_name ?: __('argo_clients.unassigned') }}</bdi>@if($row->assignee)<div class="argo-micro"><bdi>{{ $row->assignee }}</bdi></div>@endif</td>
                            <td dir="ltr">{{ $row->due_on }}</td>
                            <td><span @class(['badge', 'bg-label-danger' => $row->priority === 'عالية', 'bg-label-secondary' => $row->priority !== 'عالية'])>{{ \App\ArgoWorkspace\ClientFields::label('priority', $row->priority ?: 'عادية') }}</span></td>
                            <td>
                                @if($manage)
                                    <form data-busy-form method="post" action="{{ $space('followups.done', ['followup' => $row->id]) }}">
                                        @csrf<input type="hidden" name="version" value="{{ $row->version }}"><input type="hidden" name="done" value="{{ $row->done_at === null ? '1' : '0' }}">
                                        <input type="hidden" name="from" value="centre"><input type="hidden" name="filter" value="{{ $filter }}">
                                        <button class="btn btn-link p-0" type="submit">{{ $row->done_at !== null ? __('argo_clients.followups.reopen') : ($late ? __('argo_clients.followups.late_done') : __('argo_clients.followups.open_done')) }}</button>
                                    </form>
                                @else
                                    {{ $row->done_at !== null ? __('argo_clients.followups.done') : ($late ? __('argo_clients.followups.late') : __('argo_clients.followups.open')) }}
                                @endif
                            </td>
                            <td class="argo-pre argo-results"><bdi>{{ $row->results ?: '—' }}</bdi></td>
                            <td>@if($manage)<a href="{{ $space('followups.edit', ['followup' => $row->id]) }}">{{ __('argo_clients.edit_short') }}</a>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-body-secondary"><x-motion-scene />{{ __('argo_clients.followups.empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    <p class="alert alert-info mt-3 mb-0">{{ __('argo_clients.followups.notice') }}</p>
@endsection
