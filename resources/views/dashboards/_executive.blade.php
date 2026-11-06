{{--
    The Owner or head executive summary (DashboardHome state). $action is this home's own GET address; $links holds only
    existing lists the reader is allowed to open, unfiltered, because those lists have no matching period filter.
    Vuexy CRM composition: a filter header, statistic cards, chart cards, then one card per module whose full figures sit
    in a native disclosure. Every figure below is read from the summary as is; nothing is summed across modules or currencies.
    $detailsOnly (ready state only) keeps just the module cards and the counting notes, for a home that draws its own
    filters, statistics and charts above them: no form, statistic cards, charts or chart scripts are repeated.
--}}
@php
    $detailsOnly = ($detailsOnly ?? false) && $dashboard['state'] === 'ready';
    $summary = $dashboard['summary'];
    $filters = $dashboard['filters'];
    $range = fn (array $period): string => __('executive_dashboard.range', ['days' => $period['days']]);
    $periods = ['current' => __('executive_dashboard.current'), 'comparison' => __('executive_dashboard.comparison')];
    $amounts = ['sale' => __('executive_dashboard.sale'), 'cost' => __('executive_dashboard.cost'), 'result' => __('executive_dashboard.result')];
    $refundAmounts = ['to_customer' => __('executive_dashboard.to_customer'), 'from_supplier' => __('executive_dashboard.from_supplier'), 'result' => __('executive_dashboard.refund_result')];
    // Extra filters stay folded unless one is already in use, the custom range is chosen, or one of them was refused.
    $extra = array_filter(['from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? ''] + ($reader === 'owner' ? ['department' => $filters['department'] ?? ''] : []),
        fn ($value): bool => $value !== null && $value !== '');
    $moreOpen = $extra !== [] || ($filters['period'] ?? null) === 'custom' || array_intersect(['from', 'to', 'department'], $dashboard['invalid'] ?? []) !== [];
@endphp
@if($dashboard['state'] === 'ready' && ! $detailsOnly)
    {{-- The purchased Vuexy ApexCharts bundle, unchanged, only where charts can draw; it runs before the dashboard script. --}}
    <link rel="stylesheet" href="{{ asset('ui/vuexy/charts/apex-charts.css').'?v='.substr(hash_file('sha256', public_path('ui/vuexy/charts/apex-charts.css')), 0, 12) }}">
    <script defer src="{{ asset('ui/vuexy/charts/apexcharts.js').'?v='.substr(hash_file('sha256', public_path('ui/vuexy/charts/apexcharts.js')), 0, 12) }}"></script>
@endif
<link rel="stylesheet" href="{{ asset('css/executive-dashboard.css').'?v='.substr(hash_file('sha256', public_path('css/executive-dashboard.css')), 0, 12) }}">
@unless($detailsOnly)
<script defer src="{{ asset('js/executive-dashboard.js').'?v='.substr(hash_file('sha256', public_path('js/executive-dashboard.js')), 0, 12) }}"></script>
@endunless
<section class="executive-dashboard mb-6" aria-labelledby="executive-dashboard-title" data-executive-dashboard="{{ $dashboard['state'] }}"@if($detailsOnly) data-executive-details-only @endif>
    @if($detailsOnly)
        <h2 id="executive-dashboard-title" class="visually-hidden">{{ __('executive_dashboard.title') }}</h2>
    @else
        <div class="executive-dashboard-head mb-4">
            <div class="executive-dashboard-heading">
                <h2 id="executive-dashboard-title" class="visually-hidden">{{ __('executive_dashboard.title') }}</h2>
                @if($summary !== null)<span class="badge bg-label-primary executive-dashboard-scope">{{ $summary['department'] === null ? __('executive_dashboard.scope_all') : __('executive_dashboard.scope_department') }}@if($summary['department'] !== null) <bdi dir="ltr">{{ $summary['department'] }}</bdi>@endif</span>@endif
                @if($dashboard['state'] === 'ready')
                    @php $period = $summary['period']; @endphp
                    <p class="executive-dashboard-period small mb-0" data-dashboard-period="{{ $period['key'] }}">
                        <span class="fw-medium text-heading">{{ __('executive_dashboard.periods.'.$period['key']) }}: <bdi dir="ltr">{{ $period['current']['from'] }}</bdi> – <bdi dir="ltr">{{ $period['current']['to'] }}</bdi></span>
                        <span class="text-body-secondary">({{ $range($period['current']) }})</span>
                    </p>
                @endif
            </div>
            <form method="get" action="{{ $action }}" class="executive-dashboard-filters" aria-label="{{ __('executive_dashboard.filters') }}">
                <input type="hidden" name="lang" value="{{ $locale }}">
                <div class="executive-dashboard-filter-main">
                    <div class="executive-dashboard-field">
                        <label class="form-label" for="dashboard-period">{{ __('executive_dashboard.period') }}</label>
                        <select class="form-select @if(in_array('period', $dashboard['invalid'] ?? [], true)) is-invalid @endif" id="dashboard-period" name="period">
                            @foreach(\App\Dashboards\DashboardPeriod::PERIODS as $key)
                                <option value="{{ $key }}" @selected(($filters['period'] ?? 'today') === $key)>{{ __('executive_dashboard.periods.'.$key) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="executive-dashboard-actions">
                        <button type="submit" class="btn btn-primary">{{ __('executive_dashboard.apply') }}</button>
                        <a class="btn btn-icon btn-outline-secondary" href="{{ $action.'?'.http_build_query(['lang' => $locale]) }}" aria-label="{{ __('executive_dashboard.reset') }}" title="{{ __('executive_dashboard.reset') }}"><i class="ti tabler-refresh" aria-hidden="true"></i></a>
                    </div>
                </div>
                <details class="executive-dashboard-more" data-dashboard-more @if($moreOpen) open @endif>
                    <summary><i class="ti tabler-adjustments-horizontal" aria-hidden="true"></i><span>{{ __('executive_dashboard.more_filters') }}</span>
                        @if($extra !== [])<span class="badge bg-label-primary" data-dashboard-active-filters="{{ count($extra) }}">{{ __('executive_dashboard.active_filters', ['count' => count($extra)]) }}</span>@endif</summary>
                    <div class="executive-dashboard-more-grid">
                        @foreach(['from', 'to'] as $field)
                            <div class="executive-dashboard-field" data-dashboard-custom>
                                <label class="form-label" for="dashboard-{{ $field }}">{{ __('executive_dashboard.'.$field) }}</label>
                                <input class="form-control @if(in_array($field, $dashboard['invalid'] ?? [], true)) is-invalid @endif" type="date" id="dashboard-{{ $field }}" name="{{ $field }}" value="{{ $filters[$field] ?? '' }}" dir="ltr" aria-describedby="dashboard-custom-help">
                            </div>
                        @endforeach
                        @if($reader === 'owner')
                            <div class="executive-dashboard-field" data-dashboard-fixed>
                                <label class="form-label" for="dashboard-department">{{ __('executive_dashboard.department') }}</label>
                                <input class="form-control @if(in_array('department', $dashboard['invalid'] ?? [], true)) is-invalid @endif" type="text" id="dashboard-department" name="department" value="{{ $filters['department'] ?? '' }}" dir="ltr"
                                    maxlength="32" autocomplete="off" spellcheck="false" aria-describedby="dashboard-department-help">
                                <p class="form-text mb-0" id="dashboard-department-help">{{ __('executive_dashboard.department_help') }}</p>
                            </div>
                        @endif
                        <p class="form-text mb-0 executive-dashboard-wide" id="dashboard-custom-help" data-dashboard-custom>{{ __('executive_dashboard.custom_help') }}</p>
                    </div>
                </details>
            </form>
        </div>
    @endif

    @if($dashboard['state'] === 'invalid')
        <div class="alert alert-danger mb-0" role="alert" data-dashboard-invalid>
            <p class="mb-1">{{ __('executive_dashboard.invalid') }}</p>
            <p class="mb-0">{{ __('executive_dashboard.invalid_fields') }}
                @foreach($dashboard['invalid'] as $field){{ trans()->has('executive_dashboard.fields.'.$field) ? __('executive_dashboard.fields.'.$field) : $field }}@if(! $loop->last){{ $locale === 'ar' ? '، ' : ', ' }}@endif @endforeach</p>
        </div>
    @elseif($dashboard['state'] === 'unavailable')
        <div class="alert alert-warning mb-0" role="alert" data-dashboard-unavailable>
            <p class="mb-1">{{ __('executive_dashboard.unavailable') }}</p>
            <p class="mb-0 small">{{ __('executive_dashboard.reference') }} <bdi dir="ltr"><code>{{ $dashboard['reference'] }}</code></bdi></p>
        </div>
    @else
        @php
            $period = $summary['period'];
            $attendance = $summary['attendance'];
            $attendanceConnected = ($attendance['status'] ?? null) === 'connected';
            $financeModules = $summary['finance'] === null ? [] : array_values(array_filter(['visa', 'tickets', 'ground'], fn (string $module): bool => $summary[$module] !== null));
            // Statistic cards: each module's own count for the current period beside its comparison, never a trend or a percentage.
            $kpis = [];
            foreach (['visa' => ['e-passport', fn ($period) => $period['requests'], 'requests'], 'tickets' => ['plane', fn ($period) => $period['ordinary']['tickets'], 'ordinary'],
                'ground' => ['bus', fn ($period) => $period['orders'], 'orders']] as $module => [$icon, $count, $label]) {
                if ($summary[$module] !== null) {
                    $kpis[$module] = [$icon, __('executive_dashboard.'.$label), $count($summary[$module]['current']), $count($summary[$module]['comparison'])];
                }
            }
        @endphp
        @unless($detailsOnly)
        <h3 class="visually-hidden">{{ __('executive_dashboard.key_figures') }}</h3>
        <div class="row g-6 mb-6 executive-dashboard-kpis">
            @foreach($kpis as $module => [$icon, $label, $current, $comparison])
                <div class="col-6 col-lg">
                    <div class="card h-100" data-dashboard-kpi="{{ $module }}"><div class="card-body">
                        <span class="badge bg-label-primary rounded p-2 mb-3"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i></span>
                        <p class="card-title h6 mb-1">{{ __('executive_dashboard.'.$module) }}</p>
                        <p class="card-subtitle small mb-2">{{ $label }} · {{ __('executive_dashboard.current') }}</p>
                        <p class="h4 text-heading mb-1"><bdi dir="ltr">{{ $current }}</bdi></p>
                        <p class="small text-body-secondary mb-0">{{ __('executive_dashboard.comparison') }}: <bdi dir="ltr">{{ $comparison }}</bdi></p>
                    </div></div>
                </div>
            @endforeach
            {{-- Finance delivery has no statistic card: its open statuses and held files read only in their own module card below. --}}
            <div class="col-6 col-lg">
                <div class="card h-100" data-dashboard-kpi="attendance"><div class="card-body">
                    <span class="badge bg-label-primary rounded p-2 mb-3"><i class="ti tabler-clock" aria-hidden="true"></i></span>
                    <p class="card-title h6 mb-1">{{ __('executive_dashboard.attendance') }}</p>
                    @if($attendanceConnected)
                        <p class="card-subtitle small mb-2">{{ __('executive_dashboard.attendance_open') }}</p>
                        <p class="h4 text-heading mb-1"><bdi dir="ltr">{{ $attendance['now']['open_sessions'] }}</bdi></p>
                        <p @class(['small mb-0', 'text-danger' => $attendance['now']['pending_review_sessions'] > 0, 'text-body-secondary' => $attendance['now']['pending_review_sessions'] === 0])>{{ __('executive_dashboard.attendance_counts.pending_review_sessions') }}: <bdi dir="ltr">{{ $attendance['now']['pending_review_sessions'] }}</bdi></p>
                    @else
                        {{-- Not connected: a word, never a zero. --}}
                        <p class="card-subtitle small mb-0">{{ __('ui_reference.unavailable') }}</p>
                    @endif
                </div></div>
            </div>
        </div>

        @include('dashboards._charts')
        @endunless

        <div class="row g-6 executive-dashboard-sections">
        @if($summary['visa'] !== null)
            <div class="col-12 col-xl-6">
            <section class="card h-100 executive-dashboard-section" aria-labelledby="dashboard-visa-title" data-dashboard-section="visa">
                <div class="card-header executive-dashboard-section-head">
                    <h3 id="dashboard-visa-title" class="card-title h6 mb-0"><i class="ti tabler-e-passport" aria-hidden="true"></i>{{ __('executive_dashboard.visa') }}</h3>
                    @isset($links['visa'])<a class="btn btn-sm btn-outline-primary" href="{{ $links['visa'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.visa') }}</span></a>@endisset
                </div>
                <div class="card-body">
                    <ul class="executive-dashboard-counts list-unstyled">
                        @foreach($periods as $key => $title)
                            <li><span>{{ __('executive_dashboard.requests') }} · {{ $title }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="visa.{{ $key }}">{{ $summary['visa'][$key]['requests'] }}</bdi></li>
                        @endforeach
                    </ul>
                    <details class="executive-dashboard-details">
                        <summary>{{ __('executive_dashboard.details') }}</summary>
                        <h4 class="h6 small fw-medium">{{ __('executive_dashboard.queue') }}</h4>
                        <ul class="executive-dashboard-counts list-unstyled">
                            @foreach($summary['visa']['queue'] as $stage => $count)
                                <li><span>{{ __('visa_workspace.stage_options.'.$stage) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="visa.queue.{{ $stage }}">{{ $count }}</bdi></li>
                            @endforeach
                        </ul>
                        @foreach($periods as $key => $title)
                            @php
                                $rows = [];
                                foreach ($summary['visa'][$key]['money'] as $status => $currencies) {
                                    foreach ($currencies as $currency => $money) {
                                        $rows[] = [__('visa_request_ui.statuses.'.$status), $currency, $money];
                                    }
                                }
                            @endphp
                            <h4 class="h6 small fw-medium mt-3">{{ $title }}</h4>
                            @include('dashboards._money', ['rows' => $rows, 'columns' => $amounts, 'label' => __('executive_dashboard.status'), 'caption' => __('executive_dashboard.visa').' — '.$title])
                        @endforeach
                        <p class="small text-body-secondary mt-3 mb-0">{{ __('executive_dashboard.money_help') }}</p>
                    </details>
                </div>
            </section>
            </div>
        @endif
        @if($summary['tickets'] !== null)
            <div class="col-12 col-xl-6">
            <section class="card h-100 executive-dashboard-section" aria-labelledby="dashboard-tickets-title" data-dashboard-section="tickets">
                <div class="card-header executive-dashboard-section-head">
                    <h3 id="dashboard-tickets-title" class="card-title h6 mb-0"><i class="ti tabler-plane" aria-hidden="true"></i>{{ __('executive_dashboard.tickets') }}</h3>
                    @isset($links['tickets'])<a class="btn btn-sm btn-outline-primary" href="{{ $links['tickets'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.tickets') }}</span></a>@endisset
                </div>
                <div class="card-body">
                    <ul class="executive-dashboard-counts list-unstyled">
                        @foreach($periods as $key => $title)
                            <li><span>{{ __('executive_dashboard.ordinary') }} · {{ $title }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="tickets.{{ $key }}.ordinary">{{ $summary['tickets'][$key]['ordinary']['tickets'] }}</bdi></li>
                        @endforeach
                    </ul>
                    <details class="executive-dashboard-details">
                        <summary>{{ __('executive_dashboard.details') }}</summary>
                        @foreach($periods as $key => $title)
                            @php
                                $ticketSummary = $summary['tickets'][$key];
                                $ordinary = [];
                                foreach ($ticketSummary['ordinary']['money'] as $currency => $money) {
                                    $ordinary[] = [null, $currency, $money];
                                }
                                $refunds = [];
                                foreach (\App\Reservations\TicketInput::REFUND_OPERATIONS as $operation) {
                                    foreach ($ticketSummary['operations'][$operation]['money'] as $currency => $money) {
                                        $refunds[] = [__('reservation_ticket.operations.'.$operation), $currency, $money];
                                    }
                                }
                            @endphp
                            <h4 class="h6 small fw-medium mt-3">{{ $title }} · {{ __('executive_dashboard.ordinary') }}</h4>
                            @include('dashboards._money', ['rows' => $ordinary, 'columns' => $amounts, 'label' => null, 'caption' => __('executive_dashboard.ordinary').' — '.$title])
                            <h4 class="h6 small fw-medium mt-3">{{ $title }} · {{ __('executive_dashboard.refunds') }}</h4>
                            @include('dashboards._money', ['rows' => $refunds, 'columns' => $refundAmounts, 'label' => __('executive_dashboard.operation'), 'caption' => __('executive_dashboard.refunds').' — '.$title])
                        @endforeach
                        <p class="small text-body-secondary mt-3 mb-0">{{ __('executive_dashboard.money_help') }}</p>
                    </details>
                </div>
            </section>
            </div>
        @endif
        @if($summary['ground'] !== null)
            <div class="col-12 col-xl-6">
            <section class="card h-100 executive-dashboard-section" aria-labelledby="dashboard-ground-title" data-dashboard-section="ground">
                <div class="card-header executive-dashboard-section-head">
                    <h3 id="dashboard-ground-title" class="card-title h6 mb-0"><i class="ti tabler-bus" aria-hidden="true"></i>{{ __('executive_dashboard.ground') }}</h3>
                    @isset($links['ground'])<a class="btn btn-sm btn-outline-primary" href="{{ $links['ground'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.ground') }}</span></a>@endisset
                </div>
                <div class="card-body">
                    <ul class="executive-dashboard-counts list-unstyled">
                        @foreach($periods as $key => $title)
                            <li><span>{{ __('executive_dashboard.orders') }} · {{ $title }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="ground.{{ $key }}">{{ $summary['ground'][$key]['orders'] }}</bdi></li>
                        @endforeach
                    </ul>
                    <details class="executive-dashboard-details">
                        <summary>{{ __('executive_dashboard.details') }}</summary>
                        @foreach($periods as $key => $title)
                            @php $rows = array_map(fn ($currency, $money) => [null, $currency, $money], array_keys($summary['ground'][$key]['money']), $summary['ground'][$key]['money']); @endphp
                            <h4 class="h6 small fw-medium mt-3">{{ $title }}</h4>
                            @include('dashboards._money', ['rows' => $rows, 'columns' => $amounts, 'label' => null, 'caption' => __('executive_dashboard.ground').' — '.$title])
                        @endforeach
                        <p class="small text-body-secondary mt-3 mb-0">{{ __('executive_dashboard.money_help') }}</p>
                    </details>
                </div>
            </section>
            </div>
        @endif
        @if($summary['finance'] !== null)
            @php $held = $summary['finance']['held']; @endphp
            <div class="col-12 col-xl-6">
            <section class="card h-100 executive-dashboard-section" aria-labelledby="dashboard-finance-title" data-dashboard-section="finance">
                <div class="card-header executive-dashboard-section-head">
                    <h3 id="dashboard-finance-title" class="card-title h6 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i>{{ __('executive_dashboard.finance') }}</h3>
                    @isset($links['finance'])<a class="btn btn-sm btn-outline-primary" href="{{ $links['finance'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.finance') }}</span></a>@endisset
                </div>
                <div class="card-body">
                    <ul class="executive-dashboard-counts list-unstyled">
                        @foreach($financeModules as $module)
                            <li @class(['fw-medium text-danger-emphasis' => $summary['finance'][$module]['attention'] > 0])><span>{{ __('executive_dashboard.attention') }} · {{ __('executive_dashboard.modules.'.$module) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="finance.{{ $module }}.attention">{{ $summary['finance'][$module]['attention'] }}</bdi></li>
                        @endforeach
                        @if(($held['status'] ?? null) === 'connected')
                            <li @class(['fw-medium text-danger-emphasis' => $held['count'] > 0])><span>{{ __('executive_dashboard.held') }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="finance.held.count">{{ $held['count'] }}</bdi></li>
                        @endif
                    </ul>
                    @if(($held['status'] ?? null) !== 'connected')
                        <p class="small mb-3"><span class="text-body-secondary">{{ __('executive_dashboard.held_title') }}:</span> <span data-dashboard-count="finance.held.unavailable">{{ __('ui_reference.unavailable') }}</span></p>
                    @endif
                    <details class="executive-dashboard-details">
                        <summary>{{ __('executive_dashboard.details_counts') }}</summary>
                        <p class="small text-body-secondary">{{ __('executive_dashboard.finance_help') }}</p>
                        @foreach($financeModules as $module)
                            <h4 class="h6 small fw-medium">{{ __('executive_dashboard.modules.'.$module) }}</h4>
                            <ul class="executive-dashboard-counts list-unstyled">
                                @foreach(\App\Dashboards\ExecutiveSummary::FINANCE_OPEN as $status)
                                    <li><span>{{ __('finance_delivery.statuses.'.$status) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="finance.{{ $module }}.{{ $status }}">{{ $summary['finance'][$module][$status] }}</bdi></li>
                                @endforeach
                            </ul>
                        @endforeach
                        @if(($held['status'] ?? null) === 'connected')
                            <h4 class="h6 small fw-medium">{{ __('executive_dashboard.held_title') }}</h4>
                            <p class="small text-body-secondary mb-1">{{ __('executive_dashboard.held_help') }}</p>
                            <ul class="executive-dashboard-counts list-unstyled mb-0">
                                @foreach(['waiting' => 'held_waiting', 'usable' => 'held_usable'] as $key => $label)
                                    <li><span>{{ __('executive_dashboard.'.$label) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="finance.held.{{ $key }}">{{ $held[$key] }}</bdi></li>
                                @endforeach
                            </ul>
                        @endif
                    </details>
                </div>
            </section>
            </div>
        @endif
            <div class="col-12 col-xl-6">
            <section class="card h-100 executive-dashboard-section" aria-labelledby="dashboard-attendance-title" data-dashboard-section="attendance">
                @php
                    // Hours and minutes rounded down; the exact approved seconds stay in the data attribute.
                    $hours = fn (int $seconds): string => sprintf('%d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
                    // Person-days proven required on whole closed days; a summary without this contract, or a null, stays unknown.
                    $missing = is_array($attendance['no_registration'] ?? null) && ($attendance['no_registration']['scope'] ?? null) === 'proven_subset' ? $attendance['no_registration'] : [];
                @endphp
                <div class="card-header executive-dashboard-section-head">
                    <h3 id="dashboard-attendance-title" class="card-title h6 mb-0"><i class="ti tabler-clock" aria-hidden="true"></i>{{ __('executive_dashboard.attendance') }}</h3>
                    @isset($links['attendance'])<a class="btn btn-sm btn-outline-primary" href="{{ $links['attendance'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.attendance') }}</span></a>@endisset
                </div>
                <div class="card-body">
                @if($attendanceConnected)
                    <h4 class="h6 small fw-medium" data-dashboard-attendance="connected">{{ __('executive_dashboard.attendance_now') }}</h4>
                    <ul class="executive-dashboard-counts list-unstyled">
                        @foreach($attendance['now'] as $key => $count)
                            <li @class(['fw-medium text-danger-emphasis' => $key === 'pending_review_sessions' && $count > 0])><span>{{ __('executive_dashboard.attendance_counts.'.$key) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="attendance.now.{{ $key }}">{{ $count }}</bdi></li>
                        @endforeach
                    </ul>
                    <details class="executive-dashboard-details">
                        <summary>{{ __('executive_dashboard.details_counts') }}</summary>
                        <p class="small text-body-secondary mb-1">{{ __('executive_dashboard.attendance_help') }}</p>
                        @foreach($periods as $periodKey => $title)
                            <h4 class="h6 small fw-medium mt-3">{{ $title }}</h4>
                            <ul class="executive-dashboard-counts list-unstyled">
                                @foreach($attendance[$periodKey] as $key => $value)
                                    <li><span>{{ __('executive_dashboard.attendance_counts.'.$key) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="attendance.{{ $periodKey }}.{{ $key }}"@if(str_ends_with($key, '_seconds')) data-seconds="{{ $value }}"@endif>{{ str_ends_with($key, '_seconds') ? $hours($value) : $value }}</bdi></li>
                                @endforeach
                                @foreach(['known_not_recorded_days', 'proven_person_days'] as $key)
                                    @php($value = is_array($missing[$periodKey] ?? null) ? ($missing[$periodKey][$key] ?? null) : null)
                                    <li><span>{{ __('executive_dashboard.attendance_missing.'.$key) }}</span>@if(is_int($value) && $value >= 0)<bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="attendance.{{ $periodKey }}.no_registration.{{ $key }}">{{ $value }}</bdi>@else<span class="executive-dashboard-number" data-dashboard-unknown="attendance.{{ $periodKey }}.no_registration.{{ $key }}">{{ __('executive_dashboard.attendance_missing.unknown') }}</span>@endif</li>
                                @endforeach
                            </ul>
                        @endforeach
                        <p class="small text-body-secondary mb-0 mt-2" data-dashboard-attendance-missing-scope>{{ __('executive_dashboard.attendance_missing.scope') }}</p>
                    </details>
                    <p class="small text-body-secondary mb-0 mt-3" data-dashboard-attendance-unknown>{{ __('executive_dashboard.attendance_unknown') }}</p>
                @else
                    {{-- Not connected: never shown as zero. --}}
                    <p class="small mb-0" data-dashboard-attendance="{{ $attendance['status'] ?? 'not_connected' }}">{{ __('ui_reference.unavailable') }}</p>
                @endif
                </div>
            </section>
            </div>
        </div>
        <details class="executive-dashboard-about mt-4">
            <summary>{{ __('executive_dashboard.about') }}</summary>
            <p class="small text-body-secondary mb-1 mt-2">{{ __('executive_dashboard.semantics') }} {{ __('executive_dashboard.unavailable_not_zero') }}</p>
            <p class="small text-body-secondary mb-1">{{ __('executive_dashboard.compared', ['days' => $period['comparison']['days']]) }}: <bdi dir="ltr">{{ $period['comparison']['from'] }}</bdi> – <bdi dir="ltr">{{ $period['comparison']['to'] }}</bdi></p>
            <p class="small text-body-secondary mb-0 mt-2">{{ __('executive_dashboard.basis') }} {{ __('executive_dashboard.money_help') }}</p>
        </details>
    @endif
</section>
