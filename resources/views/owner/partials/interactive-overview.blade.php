{{--
    The approved Owner overview composition over a ready summary only: heading with the period form, welcome and four
    statistics, the daily chart of one service beside the visa queue ring, then a money, approved-hours and attention row.
    Every figure is read from the summary as is: services, refunds and currencies are never added together, and an
    unavailable source shows a word, never a zero. Cards open existing full pages; the exact figures stay in the folded
    module cards below this composition. owner-overview.js draws the charts and counters; without it nothing is hidden.
--}}
@php
    $summary = $dashboard['summary'];
    $filters = $dashboard['filters'];
    $period = $summary['period'];
    $attendance = $summary['attendance'];
    $attendanceConnected = ($attendance['status'] ?? null) === 'connected';
    $version = fn (string $path): string => asset($path).'?v='.substr(hash_file('sha256', public_path($path)), 0, 12);
    $hours = fn (int $seconds): string => sprintf('%d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    $extra = array_filter(['from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? '', 'department' => $filters['department'] ?? ''], fn ($value): bool => $value !== null && $value !== '');

    // Four statistics: each service's own current count; attendance is the open sessions now, without a denominator.
    $stats = [];
    foreach (['visa' => ['e-passport', 'gold', fn ($p) => $p['requests']], 'tickets' => ['plane', 'teal', fn ($p) => $p['ordinary']['tickets']],
        'ground' => ['bus', 'orange', fn ($p) => $p['orders']]] as $module => [$icon, $tone, $count]) {
        $stats[$module] = [$icon, $tone, $summary[$module] === null ? null : $count($summary[$module]['current'])];
    }
    $stats['attendance'] = ['clock', 'blue', $attendanceConnected ? $attendance['now']['open_sessions'] : null];

    $chartModules = array_values(array_filter(['visa', 'tickets', 'ground'], fn (string $module): bool => $summary[$module] !== null));
    $charts = $summary['charts'] ?? null;

    // The ring reads only the visa queue: one unit, the current stage. A stage link exists only for the unfiltered list.
    $queue = [];
    if ($summary['visa'] !== null) {
        foreach ($summary['visa']['queue'] as $stage => $count) {
            $queue[] = ['stage' => $stage, 'label' => __('visa_workspace.stage_options.'.$stage), 'value' => $count];
        }
    }
    $queueTotal = array_sum(array_column($queue, 'value'));
    $queueChart = array_map(fn (array $row): array => ['label' => $row['label'], 'value' => $row['value']], $queue);
    $stageLinks = isset($links['visa']) && $summary['department'] === null;

    // One scoped money figure: ordinary tickets (else ground) result for one currency, USD first; nothing is summed.
    $moneyModule = $summary['tickets'] !== null ? 'tickets' : ($summary['ground'] !== null ? 'ground' : null);
    $moneyOf = fn (string $key): array => match ($moneyModule) {
        'tickets' => $summary['tickets'][$key]['ordinary']['money'], 'ground' => $summary['ground'][$key]['money'], default => [] };
    $money = $moneyOf('current');
    $moneyComparison = $moneyOf('comparison');
    $currency = array_key_exists('USD', $money) ? 'USD' : array_key_first($money);

    $regular = $attendanceConnected ? $attendance['current']['regular_seconds'] : null;
    $overtime = $attendanceConnected ? $attendance['current']['overtime_seconds'] : null;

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
        $attention[] = ['clock', 'blue', __('owner_overview.attention_review'), __('executive_dashboard.attendance'), $attendance['now']['pending_review_sessions'], $links['attendance'] ?? null, 'attendance.review'];
    }
    $attentionOpen = count(array_filter($attention, fn (array $item): bool => $item[4] > 0));
@endphp
<link rel="stylesheet" href="{{ $version('ui/vuexy/charts/apex-charts.css') }}">
<link rel="stylesheet" href="{{ $version('css/owner-overview.css') }}">
<script defer src="{{ $version('ui/vuexy/charts/apexcharts.js') }}"></script>
<script defer src="{{ $version('js/owner-overview.js') }}"></script>
<div class="owner-overview" data-owner-overview data-owner-current="{{ __('executive_dashboard.current') }}" data-owner-comparison="{{ __('executive_dashboard.comparison') }}"
    data-owner-chart-unavailable="{{ __('executive_dashboard.chart_unavailable') }}" data-owner-total-label="{{ __('executive_dashboard.chart_queue_total') }}">
    <div class="owner-overview-heading">
        <div>
            <small>{{ __('owner_overview.eyebrow') }}@if($summary['department'] !== null) · {{ __('executive_dashboard.scope_department') }} <bdi dir="ltr">{{ $summary['department'] }}</bdi>@endif</small>
            <h1>{{ $greeting }}</h1>
            <p>{{ __('owner_overview.subtitle') }}</p>
        </div>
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

    <section class="owner-summary-row">
        <article class="card owner-welcome-card">
            <div>
                <h2>{{ __('owner_overview.welcome_title') }}</h2>
                <p data-dashboard-period="{{ $period['key'] }}">{{ __('executive_dashboard.periods.'.$period['key']) }}: <bdi dir="ltr">{{ $period['current']['from'] }}</bdi> – <bdi dir="ltr">{{ $period['current']['to'] }}</bdi></p>
                <a class="owner-text-action" href="#owner-overview-details">{{ __('owner_overview.welcome_action') }}<i class="ti tabler-arrow-left direction-arrow" aria-hidden="true"></i></a>
            </div>
            @if(is_file(public_path('ui/vuexy/dashboard-welcome.png')))<img src="{{ $version('ui/vuexy/dashboard-welcome.png') }}" alt="">@endif
        </article>
        <article class="card owner-stats-card">
            <div class="owner-section-heading"><h2>{{ __('owner_overview.stats_title') }}</h2><small>{{ __('executive_dashboard.range', ['days' => $period['current']['days']]) }}</small></div>
            <div class="owner-stats-grid">
                @foreach($stats as $module => [$icon, $tone, $value])
                    @php($href = $links[$module] ?? null)
                    <{{ $href ? 'a' : 'div' }} class="owner-stat" @if($href) href="{{ $href }}" @endif data-owner-stat="{{ $module }}">
                        <span class="owner-icon-tile owner-{{ $tone }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i></span>
                        <span><strong>@if(is_int($value))@include('owner.partials.overview-count', ['value' => $value])@else<span class="owner-unavailable" data-owner-unavailable="{{ $module }}">{{ __('ui_reference.unavailable') }}</span>@endif</strong><small>{{ __('owner_overview.stats.'.$module) }}</small></span>
                    </{{ $href ? 'a' : 'div' }}>
                @endforeach
            </div>
        </article>
    </section>

    <section class="owner-analytics-row">
        <article class="card owner-activity-card">
            <div class="owner-section-heading"><div><h2>{{ __('owner_overview.activity_title') }}</h2><p>{{ __('owner_overview.activity_help') }}</p></div><i class="ti tabler-chart-bar" aria-hidden="true"></i></div>
            <div class="owner-chart-overview">
                <div class="owner-chart-key" aria-hidden="true"><span><b class="owner-key-dot owner-orange-bg"></b>{{ __('executive_dashboard.current') }}</span><span><b class="owner-key-dot owner-navy-bg"></b>{{ __('executive_dashboard.comparison') }}</span></div>
                <label class="owner-module-control"><span class="visually-hidden">{{ __('owner_overview.module') }}</span>
                    <select data-owner-module>
                        @foreach($chartModules as $module)
                            <option value="{{ $module }}">{{ __('executive_dashboard.chart_categories.'.$module) }}</option>
                        @endforeach
                    </select><i class="ti tabler-chevron-down" aria-hidden="true"></i>
                </label>
            </div>
            {{-- No series island without the chart contract: the server-side status below already says so. --}}
            @if(is_array($charts))<script type="application/json" data-owner-series>@json($charts)</script>@endif
            <div class="owner-chart-main" data-owner-activity role="img" aria-label="{{ __('owner_overview.activity_title') }}"></div>
            <p class="owner-chart-status" data-owner-chart-status @if(is_array($charts) && $chartModules !== []) hidden @endif>{{ __('executive_dashboard.chart_unavailable') }}</p>
            <div class="owner-chart-footer"><span><i class="ti tabler-alert-circle" aria-hidden="true"></i>{{ __('owner_overview.activity_note') }}</span><a class="owner-text-action" href="#owner-overview-details">{{ __('executive_dashboard.details') }}<i class="ti tabler-arrow-left direction-arrow" aria-hidden="true"></i></a></div>
        </article>
        <article class="card owner-split-card">
            <div class="owner-section-heading"><div><h2>{{ __('owner_overview.queue_title') }}</h2><p>{{ __('owner_overview.queue_help') }}</p></div><i class="ti tabler-chart-donut" aria-hidden="true"></i></div>
            @if($queue !== [])
                <script type="application/json" data-owner-queue>@json($queueChart)</script>
                <div class="owner-chart-donut" data-owner-donut role="img" aria-label="{{ __('owner_overview.queue_title') }}" @if($queueTotal === 0) hidden @endif></div>
                <p class="owner-chart-status" data-owner-donut-status @if($queueTotal > 0) hidden @endif>{{ __('executive_dashboard.chart_queue_empty') }}</p>
                <div class="owner-split-legend">
                    @foreach($queue as $index => $row)
                        @php($href = $stageLinks ? $links['visa'].(str_contains($links['visa'], '?') ? '&' : '?').http_build_query(['stage' => $row['stage']]) : null)
                        <{{ $href ? 'a' : 'div' }} class="owner-legend-row" @if($href) href="{{ $href }}" @endif data-owner-stage="{{ $row['stage'] }}">
                            <span><b class="owner-key-dot owner-{{ ['navy', 'gold', 'teal', 'orange'][$index % 4] }}-bg"></b>{{ $row['label'] }}</span><strong><bdi dir="ltr">{{ $row['value'] }}</bdi></strong>@if($href)<i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i>@endif
                        </{{ $href ? 'a' : 'div' }}>
                    @endforeach
                </div>
            @else
                <p class="owner-chart-status" data-owner-donut-status>{{ __('ui_reference.unavailable') }}</p>
            @endif
        </article>
    </section>

    <section class="owner-secondary-row">
        <article class="card owner-profit-card" data-owner-money="{{ $moneyModule ?? 'unavailable' }}">
            <div class="owner-section-heading"><div><h2>{{ $moneyModule === 'ground' ? __('owner_overview.money_title_ground') : __('owner_overview.money_title') }}</h2>@if($currency !== null)<p>{{ __('owner_overview.money_help', ['currency' => $currency]) }}</p>@endif</div><span class="owner-icon-tile owner-teal"><i class="ti tabler-trending-up" aria-hidden="true"></i></span></div>
            @if($moneyModule === null)
                <p class="owner-chart-status">{{ __('ui_reference.unavailable') }}</p>
            @elseif($currency === null)
                <p class="owner-chart-status">{{ __('owner_overview.money_empty') }}</p>
            @else
                <div class="owner-profit-value"><strong><bdi dir="ltr" data-owner-money-result="{{ $currency }}">{{ $money[$currency]['result'] }}</bdi></strong><small><bdi dir="ltr">{{ $currency }}</bdi></small></div>
                @if($moneyModule === 'tickets')
                    <div class="owner-chart-profit" data-owner-profit data-profit-currency="{{ $currency }}" role="img" aria-label="{{ __('owner_overview.money_help', ['currency' => $currency]) }}" hidden></div>
                @endif
                <ul class="owner-money-facts list-unstyled">
                    <li><span>{{ __('executive_dashboard.sale') }}</span><bdi dir="ltr">{{ $money[$currency]['sale'] }}</bdi></li>
                    <li><span>{{ __('executive_dashboard.cost') }}</span><bdi dir="ltr">{{ $money[$currency]['cost'] }}</bdi></li>
                    <li><span>{{ __('owner_overview.money_comparison') }}</span>@isset($moneyComparison[$currency])<bdi dir="ltr">{{ $moneyComparison[$currency]['result'] }}</bdi>@else<span>{{ __('executive_dashboard.empty') }}</span>@endisset</li>
                </ul>
                @if(count($money) > 1)
                    <p class="owner-money-others">{{ __('owner_overview.money_others') }}: @foreach(array_diff_key($money, [$currency => true]) as $code => $amount)<bdi dir="ltr">{{ $amount['result'] }} {{ $code }}</bdi>@if(! $loop->last){{ $locale === 'ar' ? '، ' : ', ' }}@endif @endforeach</p>
                @endif
            @endif
            @if($moneyModule !== null)<a class="owner-text-action" href="#owner-overview-details">{{ __('owner_overview.money_action') }}<i class="ti tabler-arrow-left direction-arrow" aria-hidden="true"></i></a>@endif
        </article>
        <article class="card owner-attendance-card">
            <div class="owner-section-heading"><div><h2>{{ __('owner_overview.hours_title') }}</h2><p>{{ __('owner_overview.hours_help') }}</p></div><i class="ti tabler-clock" aria-hidden="true"></i></div>
            @if($attendanceConnected)
                <div class="owner-attendance-content">
                    @if($regular + $overtime > 0)
                        <div class="owner-chart-attendance" data-owner-hours data-regular-seconds="{{ $regular }}" data-overtime-seconds="{{ $overtime }}" data-owner-hours-label="{{ __('owner_overview.hours_label') }}" role="img" aria-label="{{ __('owner_overview.hours_label') }}"></div>
                    @endif
                    <div class="owner-attendance-facts">
                        <span><b class="owner-key-dot owner-gold-bg"></b>{{ __('executive_dashboard.attendance_counts.regular_seconds') }}<strong><bdi dir="ltr" data-seconds="{{ $regular }}">{{ $hours($regular) }}</bdi></strong></span>
                        <span><b class="owner-key-dot owner-gray-bg"></b>{{ __('executive_dashboard.attendance_counts.overtime_seconds') }}<strong><bdi dir="ltr" data-seconds="{{ $overtime }}">{{ $hours($overtime) }}</bdi></strong></span>
                        @if($regular + $overtime === 0)<span class="owner-hours-empty">{{ __('owner_overview.hours_empty') }}</span>@endif
                        @isset($links['attendance'])<a class="owner-text-action" href="{{ $links['attendance'] }}">{{ __('owner_overview.hours_action') }}<i class="ti tabler-arrow-left direction-arrow" aria-hidden="true"></i></a>@endisset
                    </div>
                </div>
            @else
                <p class="owner-chart-status" data-owner-hours-status>{{ __('ui_reference.unavailable') }}</p>
            @endif
        </article>
        <article class="card owner-attention-card">
            <div class="owner-section-heading"><div><h2>{{ __('owner_overview.attention_title') }}</h2><p>{{ __('owner_overview.attention_help') }}</p></div>@if($attentionOpen > 0)<span class="owner-attention-count">{{ __('owner_overview.attention_count', ['count' => $attentionOpen]) }}</span>@endif</div>
            @forelse($attention as [$icon, $tone, $title, $subtitle, $count, $href, $key])
                <{{ $href ? 'a' : 'div' }} class="owner-attention-item" @if($href) href="{{ $href }}" @endif data-owner-attention="{{ $key }}">
                    <span class="owner-icon-tile owner-{{ $tone }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i></span>
                    <span><strong>{{ $title }}</strong><small>{{ $subtitle }}</small></span>
                    <bdi dir="ltr" @class(['owner-attention-value', 'is-open' => $count > 0])>{{ $count }}</bdi>
                    @if($href)<i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i>@endif
                </{{ $href ? 'a' : 'div' }}>
            @empty
                <p class="owner-chart-status">{{ __('ui_reference.unavailable') }}</p>
            @endforelse
        </article>
    </section>
    <details class="owner-overview-about">
        <summary>{{ __('owner_overview.about') }}</summary>
        <p>{{ __('owner_overview.about_text') }} {{ __('executive_dashboard.basis') }}</p>
    </details>
</div>
