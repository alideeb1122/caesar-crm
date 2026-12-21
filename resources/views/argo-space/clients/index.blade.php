@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original client directory: search, primary and extra filters, activity level, sort, cards or table, 40 per page.
     ARGO-CLOSE-20: the filters fold under one count, and an empty directory reads differently from a search without results. --}}
@php
    $options = $directory['options'];
    $primary = ['type', 'stage', 'country'];
    $extra = ['owner_name', 'branch_id', 'source', 'priority'];
    $editable = $reach->clients('edit');
    $kept = array_filter(['scope' => $filters['scope'], 'month' => $filters['scope'] ? $filters['month'] : null, 'from' => $filters['from'], 'to' => $filters['to']]);
    $page = fn (int $number): string => request()->fullUrlWithQuery(['page' => $number]);
    $filterCount = count(array_filter([...$primary, ...$extra, 'segment'], fn (string $column): bool => $filters[$column] !== null));
    $empty = $directory['all'] === 0;
@endphp
@section('content')
    <div class="page-heading d-flex justify-content-between align-items-center gap-3 mb-3">
        <h1 class="h4 mb-0">{{ __('argo_clients.directory') }}</h1>
        @if($reach->mayClients('add'))<a class="btn btn-primary" href="{{ $space('clients.create') }}"><i class="ti tabler-plus me-1" aria-hidden="true"></i>{{ __('argo_clients.add') }}</a>@endif
    </div>
    <form class="card card-body argo-directory-tools mb-3" method="get" action="{{ $space('clients') }}" role="search">
        <input type="hidden" name="lang" value="{{ $locale }}"><input type="hidden" name="view" value="{{ $layout }}">
        @foreach($kept as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
        <label class="argo-search"><i class="ti tabler-search" aria-hidden="true"></i><span class="visually-hidden">{{ __('argo_clients.search_label') }}</span>
            <input class="form-control" type="search" name="q" value="{{ $filters['q'] }}" maxlength="120" dir="auto" placeholder="{{ __('argo_clients.search') }}"></label>
        <details class="argo-more" @if($filterCount > 0) open @endif>
            <summary>{{ __('argo_clients.filters') }}@if($filterCount > 0) <span class="badge bg-label-primary">{{ $filterCount }}</span>@endif</summary>
            <div class="argo-filter-grid">
                @foreach($primary as $column)
                    <label>{{ __('argo_clients.fields.'.$column) }}<select class="form-select" name="{{ $column }}"><option value="">{{ __('argo_clients.all') }}</option>
                        @foreach($options[$column] as $value)<option value="{{ $value }}" @selected($filters[$column] === $value)>{{ \App\ArgoWorkspace\ClientFields::label($column, $value) }}</option>@endforeach
                    </select></label>
                @endforeach
                <label>{{ __('argo_clients.activity_level') }}<select class="form-select" name="segment"><option value="">{{ __('argo_clients.all') }}</option>
                    @foreach(\App\ArgoWorkspace\ClientRules::ACTIVITY_FILTERS as $value)<option value="{{ $value }}" @selected($filters['segment'] === $value)>{{ __('argo_clients.activity_filters.'.$value) }}</option>@endforeach
                </select></label>
                @foreach($extra as $column)
                    <label>{{ __('argo_clients.fields.'.$column) }}<select class="form-select" name="{{ $column }}"><option value="">{{ __('argo_clients.all') }}</option>
                        @if($column === 'branch_id')
                            @foreach($directory['branches'] as $id => $name)<option value="{{ $id }}" @selected($filters[$column] === (string) $id)>{{ $name }}</option>@endforeach
                        @else
                            @foreach($options[$column] as $value)<option value="{{ $value }}" @selected($filters[$column] === $value)>{{ \App\ArgoWorkspace\ClientFields::label($column, $value) }}</option>@endforeach
                        @endif
                    </select></label>
                @endforeach
            </div>
        </details>
        <div class="argo-results-head">
            <span>{{ __('argo_clients.showing', ['shown' => $directory['total'], 'total' => $directory['all']]) }}</span>
            <label class="visually-hidden" for="argo-sort">{{ __('argo_clients.sort') }}</label>
            <select class="form-select w-auto" id="argo-sort" name="sort">@foreach(['name', 'recent', 'followup'] as $sort)<option value="{{ $sort }}" @selected($filters['sort'] === $sort)>{{ __('argo_clients.sorts.'.$sort) }}</option>@endforeach</select>
            <button class="btn btn-primary" type="submit">{{ __('argo_clients.apply') }}</button>
            <a class="btn btn-label-secondary" href="{{ $space('clients', ['view' => $layout]) }}">{{ __('argo_clients.clear') }}</a>
            <span class="argo-segmented" role="group" aria-label="{{ __('argo_clients.view_mode') }}">
                <a href="{{ request()->fullUrlWithQuery(['view' => 'cards']) }}" aria-pressed="{{ $layout === 'cards' ? 'true' : 'false' }}">{{ __('argo_clients.cards') }}</a>
                <a href="{{ request()->fullUrlWithQuery(['view' => 'table']) }}" aria-pressed="{{ $layout === 'table' ? 'true' : 'false' }}">{{ __('argo_clients.table') }}</a>
            </span>
        </div>
        @if($filters['scope'])
            <p class="mb-0"><span class="badge bg-label-primary">{{ __('argo_clients.scope_filter', ['name' => __('argo_clients.scopes.'.$filters['scope'])]) }}</span>
                <a href="{{ request()->fullUrlWithQuery(['scope' => null, 'month' => null, 'from' => null, 'to' => null, 'page' => null]) }}">{{ __('argo_clients.clear') }}</a></p>
        @endif
    </form>
    @if($empty)
        {{-- CRM-MOTION-21: the V5 travel agent (empty directory) and map search (no results) illustrate the existing wording. --}}
        <div class="card card-body argo-quiet text-center" data-argo-empty="base"><div class="motion-scene motion-empty-scene" data-motion-scene="empty" aria-hidden="true"></div><h2 class="h5">{{ __('argo_clients.empty_base') }}</h2><p class="mb-0">{{ __('argo_clients.empty_base_text') }}</p>
            @if($reach->mayClients('add'))<p class="mt-3 mb-0"><a class="btn btn-primary" href="{{ $space('clients.create') }}">{{ __('argo_clients.add') }}</a></p>@endif</div>
    @elseif($layout === 'table')
        <section class="card">@include('argo-space.clients.table', ['list' => $directory['clients']])</section>
    @elseif($directory['clients'] === [])
        <div class="card card-body argo-quiet text-center"><div class="motion-scene motion-empty-scene" data-motion-scene="search" aria-hidden="true"></div><h2 class="h5">{{ __('argo_clients.no_results') }}</h2><p class="mb-0">{{ __('argo_clients.no_results_text') }}</p></div>
    @else
        <div class="argo-client-grid">
            @foreach($directory['clients'] as $client)
                @include('argo-space.clients.card', ['canEdit' => \App\ArgoWorkspace\Reach::matches($editable, ...\App\ArgoWorkspace\ClientCommands::place($client))])
            @endforeach
        </div>
    @endif
    <nav class="argo-pager" aria-label="{{ __('argo_clients.directory') }}">
        @if($directory['page'] > 1)<a class="btn btn-label-secondary" href="{{ $page($directory['page'] - 1) }}">{{ __('argo_clients.previous') }}</a>@else<span class="btn btn-label-secondary disabled" aria-disabled="true">{{ __('argo_clients.previous') }}</span>@endif
        <span dir="ltr">{{ $directory['page'] }} / {{ $directory['pages'] }}</span>
        @if($directory['page'] < $directory['pages'])<a class="btn btn-label-secondary" href="{{ $page($directory['page'] + 1) }}">{{ __('argo_clients.next') }}</a>@else<span class="btn btn-label-secondary disabled" aria-disabled="true">{{ __('argo_clients.next') }}</span>@endif
    </nav>
@endsection
