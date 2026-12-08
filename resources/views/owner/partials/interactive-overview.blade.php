{{--
    The approved Owner overview composition over a ready summary only: the greeting with the period form, the department
    cards with today's entries and the Finance headline (overview panels), the full-width daily chart with one button per
    service, then the full-width "needs attention" list.
    Every figure is read from the summary as is: services and currencies are never added together, and an unavailable
    source shows a word, never a zero. Cards open existing full pages; the exact figures stay in the folded module cards
    below this composition. owner-overview.js draws the chart and counters; without it nothing is hidden.
--}}
@php
    $summary = $dashboard['summary'];
    $filters = $dashboard['filters'];
    $period = $summary['period'];
    $attendanceConnected = ($summary['attendance']['status'] ?? null) === 'connected';
    $version = fn (string $path): string => asset($path).'?v='.substr(hash_file('sha256', public_path($path)), 0, 12);
    $extra = array_filter(['from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? '', 'department' => $filters['department'] ?? ''], fn ($value): bool => $value !== null && $value !== '');

    $chartModules = array_values(array_filter(['visa', 'tickets', 'ground'], fn (string $module): bool => $summary[$module] !== null));
    $chartIcons = ['visa' => 'e-passport', 'tickets' => 'plane', 'ground' => 'bus'];
    $charts = $summary['charts'] ?? null;

    // [icon, tone, what needs attention, its section, count, Owner page, key]
    $attention = [];
    if ($summary['finance'] !== null) {
        foreach (['visa', 'tickets', 'ground'] as $module) {
            if ($summary[$module] !== null) {
                $attention[] = ['alert-triangle', 'orange', __('owner_overview.attention_finance'), __('executive_dashboard.modules.'.$module), $summary['finance'][$module]['attention'], $links['finance'] ?? null, 'finance.'.$module];
            }
        }
        if (($summary['finance']['held']['status'] ?? null) === 'connected') {
            $attention[] = ['mail', 'gold', __('executive_dashboard.held_title'), __('executive_dashboard.finance'), $summary['finance']['held']['count'], $links['finance'] ?? null, 'finance.held'];
        }
    }
    if ($attendanceConnected) {
        $attention[] = ['clock', 'blue', __('owner_overview.attention_review'), __('executive_dashboard.attendance'), $summary['attendance']['now']['pending_review_sessions'], $links['attendance'] ?? null, 'attendance.review'];
    }
    $attentionOpen = count(array_filter($attention, fn (array $item): bool => $item[4] > 0));
@endphp
<link rel="stylesheet" href="{{ $version('ui/vuexy/charts/apex-charts.css') }}">
<link rel="stylesheet" href="{{ $version('css/owner-overview.css') }}">
<script defer src="{{ $version('ui/vuexy/charts/apexcharts.js') }}"></script>
<script defer src="{{ $version('js/owner-overview.js') }}"></script>
<div class="owner-overview" data-owner-overview data-owner-current="{{ __('executive_dashboard.current') }}" data-owner-comparison="{{ __('executive_dashboard.comparison') }}"
    data-owner-chart-unavailable="{{ __('executive_dashboard.chart_unavailable') }}">
    <div class="owner-overview-heading">
        <h1>{{ $greeting }}</h1>
        <form method="get" action="{{ $action }}" class="owner-overview-filters" aria-label="{{ __('executive_dashboard.filters') }}">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="owner-period-control">
                <i class="ti tabler-calendar" aria-hidden="true"></i>
                <select id="owner-overview-period" name="period" aria-label="{{ __('executive_dashboard.period') }}">
                    @foreach(\App\Dashboards\DashboardPeriod::PERIODS as $key)
                        <option value="{{ $key }}" @selected(($filters['period'] ?? 'today') === $key)>{{ __('executive_dashboard.periods.'.$key) }}</option>
                    @endforeach
                </select>
                <i class="ti tabler-chevron-down" aria-hidden="true"></i>
            </div>
            <button type="submit" class="btn btn-primary owner-period-apply">{{ __('executive_dashboard.apply') }}</button>
            <details class="owner-overview-more" @if($extra !== [] || ($filters['period'] ?? null) === 'custom') open @endif>
                <summary aria-label="{{ __('executive_dashboard.more_filters') }}" title="{{ __('executive_dashboard.more_filters') }}"><i class="ti tabler-adjustments-horizontal" aria-hidden="true"></i>@if($extra !== [])<span class="owner-overview-active">{{ count($extra) }}</span>@endif</summary>
                <div class="owner-overview-more-panel">
                    @foreach(['from', 'to'] as $field)
                        <label class="form-label" for="owner-overview-{{ $field }}">{{ __('executive_dashboard.'.$field) }}</label>
                        <input class="form-control" type="date" id="owner-overview-{{ $field }}" name="{{ $field }}" value="{{ $filters[$field] ?? '' }}" dir="ltr">
                    @endforeach
                    <p class="form-text">{{ __('executive_dashboard.custom_help') }}</p>
                    <label class="form-label" for="owner-overview-department">{{ __('executive_dashboard.department') }}</label>
                    <input class="form-control" type="text" id="owner-overview-department" name="department" value="{{ $filters['department'] ?? '' }}" dir="ltr" maxlength="32" autocomplete="off" spellcheck="false">
                    <p class="form-text">{{ __('executive_dashboard.department_help') }}</p>
                    <a class="owner-text-action" href="{{ $action.'?'.http_build_query(['lang' => $locale]) }}">{{ __('executive_dashboard.reset') }}</a>
                </div>
            </details>
        </form>
    </div>

    @isset($panels)
        @include('owner.partials.overview-panels')
    @endisset

    <section class="card owner-activity-card" aria-labelledby="owner-activity-title">
        <div class="owner-section-heading"><h2 id="owner-activity-title">{{ __('owner_overview.activity_title') }}</h2><i class="ti tabler-chart-bar" aria-hidden="true"></i></div>
        <div class="owner-chart-overview">
            @if($chartModules !== [])
                {{-- One pressed service at a time; owner-overview.js redraws from the series already on the page, never reloading. --}}
                <div class="owner-chart-filters" role="group" aria-label="{{ __('owner_overview.chart_filter') }}">
                    @foreach($chartModules as $module)
                        <button type="button" class="owner-chart-filter" data-owner-module="{{ $module }}" @isset($links[$module]) data-owner-module-href="{{ $links[$module] }}" @endisset aria-pressed="{{ $loop->first ? 'true' : 'false' }}">
                            <i class="ti tabler-{{ $chartIcons[$module] }}" aria-hidden="true"></i><span>{{ __('owner_overview.chart_services.'.$module) }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
            <p class="owner-chart-period" data-dashboard-period="{{ $period['key'] }}">{{ __('executive_dashboard.periods.'.$period['key']) }}: <bdi dir="ltr">{{ $period['current']['from'] }}</bdi> – <bdi dir="ltr">{{ $period['current']['to'] }}</bdi>@if($summary['department'] !== null) · {{ __('executive_dashboard.scope_department') }} <bdi dir="ltr">{{ $summary['department'] }}</bdi>@endif</p>
        </div>
        <div class="owner-chart-key" aria-hidden="true"><span><b class="owner-key-dot owner-orange-bg"></b>{{ __('executive_dashboard.current') }}</span><span><b class="owner-key-dot owner-navy-bg"></b>{{ __('executive_dashboard.comparison') }}</span></div>
        {{-- No series island without the chart contract: the server-side status below already says so. --}}
        @if(is_array($charts))<script type="application/json" data-owner-series>@json($charts)</script>@endif
        <div class="owner-chart-main" data-owner-activity role="img" aria-label="{{ __('owner_overview.activity_title') }}"></div>
        <p class="owner-chart-status" data-owner-chart-status @if(is_array($charts) && $chartModules !== []) hidden @endif>{{ __('executive_dashboard.chart_unavailable') }}</p>
        <div class="owner-chart-footer"><span><i class="ti tabler-alert-circle" aria-hidden="true"></i>{{ __('owner_overview.activity_note') }}</span><a class="owner-text-action" href="#owner-overview-details">{{ __('executive_dashboard.details') }}<i class="ti tabler-arrow-left direction-arrow" aria-hidden="true"></i></a></div>
    </section>

    <section class="card owner-attention-card" aria-labelledby="owner-attention-title">
        <div class="owner-attention-heading">
            <h2 id="owner-attention-title"><span class="owner-icon-tile owner-orange"><i class="ti tabler-alert-triangle" aria-hidden="true"></i></span>{{ __('owner_overview.attention_title') }}</h2>
            @if($attentionOpen > 0)<span class="owner-attention-count">{{ __('owner_overview.attention_count', ['count' => $attentionOpen]) }}</span>@endif
        </div>
        @if($attention !== [])
            <ul class="owner-attention-list list-unstyled">
                @foreach($attention as [$icon, $tone, $title, $section, $count, $href, $key])
                    <li><{{ $href ? 'a' : 'div' }} class="owner-attention-item" @if($href) href="{{ $href }}" @endif data-owner-attention="{{ $key }}">
                        <span class="owner-icon-tile owner-{{ $tone }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i></span>
                        <span><strong>{{ $title }}</strong><small>{{ $section }}</small></span>
                        <bdi dir="ltr" @class(['owner-attention-value', 'is-open' => $count > 0])>{{ $count }}</bdi>
                        @if($href)<i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i>@endif
                    </{{ $href ? 'a' : 'div' }}></li>
                @endforeach
            </ul>
        @else
            <p class="owner-chart-status">{{ __('ui_reference.unavailable') }}</p>
        @endif
    </section>
    <details class="owner-overview-about">
        <summary>{{ __('owner_overview.about') }}</summary>
        <p>{{ __('owner_overview.about_text') }} {{ __('executive_dashboard.basis') }}</p>
    </details>
</div>
