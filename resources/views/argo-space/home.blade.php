@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original sales workspace, in its order: period filters, six insights, growth and priorities, client pulse. --}}
@php
    $cards = $home['cards'];
    $chart = $home['chart'];
    $here = fn (array $change): string => request()->fullUrlWithQuery($change);
    $insights = [
        'completed' => $space('clients', ['scope' => 'completed']),
        'completedActive' => $space('clients', ['scope' => 'completedActive']),
        'all' => $space('clients'),
        'new' => $space('clients', array_filter(['scope' => 'new', 'month' => $month, 'from' => $from, 'to' => $to])),
        'issued' => $space('clients', ['scope' => 'issued', 'month' => $month]),
        'performance' => '#argo-growth',
    ];
@endphp
@section('content')
    @if(request()->routeIs('*.argo-space'))<div class="space-intro" aria-hidden="true"></div>@endif
    @if($workspaceRole === 'owner')
        <section class="card argo-owner-bar mb-4">
            <p class="mb-0">{{ __('argo_space.intro') }}</p>
            <a class="btn btn-primary" href="{{ route('owner.argo-access.index', ['lang' => $locale]) }}"><i class="ti tabler-users me-2" aria-hidden="true"></i>{{ __('argo_space.manage') }}</a>
        </section>
    @elseif($grants !== [])
        <p class="argo-scope mb-3"><span>{{ __('argo_home.scope') }}:</span>
            @foreach($grants as $grant)<bdi class="badge bg-label-primary">{{ implode(' · ', array_filter([$grant['role'], $grant['branch'] ?: __('argo_space.company'), $grant['team']])) }}</bdi>@endforeach
        </p>
    @endif
    <div class="argo-intro">
        <div><span class="argo-eyebrow">{{ __('argo_home.sales.eyebrow') }}</span><h1 class="h3 mb-0">{{ __('argo_home.sales.headline') }}</h1></div>
        <span class="argo-period" dir="ltr">{{ $month }}<small>{{ __('argo_home.sales.period') }}</small></span>
    </div>
    <form class="argo-filters" method="get" action="{{ url()->current() }}">
        <input type="hidden" name="lang" value="{{ $locale }}">
        <input type="hidden" name="pulse" value="{{ $home['pulse']['selected'] }}"><input type="hidden" name="metric" value="{{ $chart['metric'] }}">
        <label>{{ __('argo_home.sales.month') }}<input class="form-control" type="month" name="month" value="{{ $month }}"></label>
        <label>{{ __('argo_home.sales.joined_from') }}<input class="form-control" type="date" name="from" value="{{ $from }}"></label>
        <label>{{ __('argo_home.sales.joined_to') }}<input class="form-control" type="date" name="to" value="{{ $to }}"></label>
        <button class="btn btn-primary" type="submit">{{ __('argo_home.sales.apply') }}</button>
        <a class="btn btn-label-secondary" href="{{ $here(['from' => null, 'to' => null]) }}">{{ __('argo_home.sales.selected_month') }}</a>
    </form>
    @if($reversed)<div class="alert alert-warning" role="alert">{{ __('argo_home.sales.reversed') }}</div>@endif
    <div class="argo-insights" data-argo-insights>
        @foreach($cards as $key => $value)
            <a class="card argo-insight" href="{{ $insights[$key] }}" data-insight="{{ $key }}">
                <span class="argo-insight-label" @if(in_array($key, ['completed', 'completedActive'], true)) dir="ltr" @endif>{{ __('argo_home.cards.'.$key)[0] }}</span>
                <strong>{{ $number($value) }}</strong>
                <span class="argo-insight-foot">{{ __('argo_home.cards.'.$key)[1] }}<span aria-hidden="true">↗</span></span>
            </a>
        @endforeach
    </div>
    <div class="argo-grid">
        <section class="card argo-panel" id="argo-growth">
            <div class="argo-panel-head">
                <div><span class="argo-eyebrow">{{ __('argo_home.chart.eyebrow') }}</span><h2 class="h5 mb-0">{{ __('argo_home.chart.title') }}</h2></div>
                <div class="argo-segmented" role="group" aria-label="{{ __('argo_home.chart.metric') }}">
                    <a href="{{ $here(['metric' => 'tickets']) }}#argo-growth" aria-pressed="{{ $chart['metric'] === 'tickets' ? 'true' : 'false' }}">{{ __('argo_home.chart.tickets') }}</a>
                    @if($home['revenue'])<a href="{{ $here(['metric' => 'revenue']) }}#argo-growth" aria-pressed="{{ $chart['metric'] === 'revenue' ? 'true' : 'false' }}">{{ __('argo_home.chart.revenue') }}</a>@endif
                </div>
            </div>
            <p class="argo-chart-summary"><strong>{{ $number($chart['current']) }}</strong> {{ __('argo_home.chart.'.$chart['metric'].'_unit') }}</p>
            <div class="argo-chart">
                @foreach($chart['series'] as $row)
                    <a class="argo-column" href="{{ $here(['month' => $row['month']]) }}#argo-growth" aria-label="{{ $row['month'] }} · {{ __('argo_home.chart.view_month') }}"
                        title="{{ $row['month'] }} · {{ $row['value'] === null ? __('argo_home.chart.no_data') : $number($row['value']) }}" @if($row['month'] === $month) aria-current="true" @endif>
                        <span class="argo-column-value">{{ $number($row['value']) }}</span>
                        <span class="argo-column-track"><span class="argo-column-fill" style="height: {{ $row['height'] }}%"></span></span>
                        <span class="argo-column-month" dir="ltr">{{ substr($row['month'], 5) }}</span>
                    </a>
                @endforeach
            </div>
            <p class="argo-caption mb-0">{{ __('argo_home.chart.caption') }}</p>
            @if($chart['metric'] === 'revenue' && $home['partialRevenue'])<p class="argo-caption mb-0">{{ __('argo_home.chart.partial') }}</p>@endif
        </section>
        <section class="card argo-panel">
            <div class="argo-panel-head">
                <div><span class="argo-eyebrow">{{ __('argo_home.priorities.eyebrow') }}</span><h2 class="h5 mb-0">{{ __('argo_home.priorities.title') }}</h2></div>
                <span class="badge rounded-pill bg-label-primary">{{ $home['priorities']['open'] }}</span>
            </div>
            <div class="argo-priority-tabs">
                <a href="{{ $space('followups', ['filter' => 'late']) }}">{{ __('argo_home.priorities.late') }}<strong>{{ $home['priorities']['late'] }}</strong></a>
                <a href="{{ $space('followups', ['filter' => 'today']) }}">{{ __('argo_home.priorities.today') }}<strong>{{ $home['priorities']['today'] }}</strong></a>
            </div>
            @forelse($home['priorities']['first'] as $followup)
                <a class="argo-priority" href="{{ $space('clients.show', ['client' => $followup->client_id]) }}#followups">
                    <span class="argo-dot" aria-hidden="true"></span>
                    <span><strong><bdi>{{ $followup->title }}</bdi></strong><small><bdi>{{ $followup->client_name }}</bdi> · <span dir="ltr">{{ $followup->due_on }}</span></small></span>
                    <span aria-hidden="true">↗</span>
                </a>
            @empty
                <div class="argo-quiet"><strong>{{ __('argo_home.priorities.empty_title') }}</strong><p class="mb-0">{{ __('argo_home.priorities.empty_text') }}</p></div>
            @endforelse
            <a class="argo-subtle" href="{{ $space('followups') }}">{{ __('argo_home.priorities.open_centre') }} ↗</a>
        </section>
    </div>
    <section class="card argo-panel mt-4" id="argo-pulse">
        <div class="argo-panel-head">
            <div><span class="argo-eyebrow">{{ __('argo_home.pulse.eyebrow') }}</span><h2 class="h5 mb-0">{{ __('argo_home.pulse.title') }}</h2></div>
            <a href="{{ $space('clients') }}">{{ __('argo_home.pulse.directory') }} ↗</a>
        </div>
        <div class="argo-segmented argo-pulse-tabs" role="group" aria-label="{{ __('argo_home.pulse.filter') }}">
            @foreach($home['pulse']['counts'] as $segment => $count)
                <a href="{{ $here(['pulse' => $segment]) }}#argo-pulse" aria-pressed="{{ $segment === $home['pulse']['selected'] ? 'true' : 'false' }}">{{ __('argo_home.pulse.segments.'.$segment) }}<span>{{ $count }}</span></a>
            @endforeach
        </div>
        @if($home['pulse']['clients'] === [])
            <p class="argo-quiet mb-0">{{ __('argo_home.pulse.empty') }}</p>
        @else
            @include('argo-space.clients.table', ['list' => $home['pulse']['clients'], 'today' => $home['today']])
        @endif
    </section>
    <div class="argo-bottom"><span>{{ __('argo_home.sales.bottom') }}</span><span dir="ltr">WORKSPACE / 02</span></div>
@endsection
