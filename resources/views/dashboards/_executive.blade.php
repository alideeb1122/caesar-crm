{{--
    The Owner or head executive summary (DashboardHome state). $action is this home's own GET address; $links holds only
    existing lists the reader is allowed to open, unfiltered, because those lists have no matching period filter.
--}}
@php
    $summary = $dashboard['summary'];
    $filters = $dashboard['filters'];
    $range = fn (array $period): string => __('executive_dashboard.range', ['days' => $period['days']]);
    $periods = ['current' => __('executive_dashboard.current'), 'comparison' => __('executive_dashboard.comparison')];
    $amounts = ['sale' => __('executive_dashboard.sale'), 'cost' => __('executive_dashboard.cost'), 'result' => __('executive_dashboard.result')];
    $refundAmounts = ['to_customer' => __('executive_dashboard.to_customer'), 'from_supplier' => __('executive_dashboard.from_supplier'), 'result' => __('executive_dashboard.refund_result')];
@endphp
@if($dashboard['state'] === 'ready')
    {{-- The purchased Vuexy ApexCharts bundle, unchanged, only where charts can draw; it runs before the dashboard script. --}}
    <link rel="stylesheet" href="{{ asset('ui/vuexy/charts/apex-charts.css').'?v='.substr(hash_file('sha256', public_path('ui/vuexy/charts/apex-charts.css')), 0, 12) }}">
    <script defer src="{{ asset('ui/vuexy/charts/apexcharts.js').'?v='.substr(hash_file('sha256', public_path('ui/vuexy/charts/apexcharts.js')), 0, 12) }}"></script>
@endif
<link rel="stylesheet" href="{{ asset('css/executive-dashboard.css').'?v='.substr(hash_file('sha256', public_path('css/executive-dashboard.css')), 0, 12) }}">
<script defer src="{{ asset('js/executive-dashboard.js').'?v='.substr(hash_file('sha256', public_path('js/executive-dashboard.js')), 0, 12) }}"></script>
<section class="card mb-6 executive-dashboard" aria-labelledby="executive-dashboard-title" data-executive-dashboard="{{ $dashboard['state'] }}">
    <div class="card-header">
        <h2 id="executive-dashboard-title" class="h5 mb-1">{{ __('executive_dashboard.title') }}
            @if($summary !== null)<span class="badge bg-label-primary">{{ $summary['department'] === null ? __('executive_dashboard.scope_all') : __('executive_dashboard.scope_department') }}@if($summary['department'] !== null) <bdi dir="ltr">{{ $summary['department'] }}</bdi>@endif</span>@endif
        </h2>
        <p class="text-body-secondary small mb-0">{{ __('executive_dashboard.semantics') }}</p>
    </div>
    <div class="card-body">
        <form method="get" action="{{ $action }}" class="executive-dashboard-filters mb-4" aria-label="{{ __('executive_dashboard.filters') }}">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="dashboard-period">{{ __('executive_dashboard.period') }}</label>
                <select class="form-select" id="dashboard-period" name="period">
                    @foreach(\App\Dashboards\DashboardPeriod::PERIODS as $key)
                        <option value="{{ $key }}" @selected(($filters['period'] ?? 'today') === $key)>{{ __('executive_dashboard.periods.'.$key) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label" for="dashboard-from">{{ __('executive_dashboard.from') }}</label>
                <input class="form-control" type="date" id="dashboard-from" name="from" value="{{ $filters['from'] ?? '' }}" aria-describedby="dashboard-custom-help">
            </div>
            <div>
                <label class="form-label" for="dashboard-to">{{ __('executive_dashboard.to') }}</label>
                <input class="form-control" type="date" id="dashboard-to" name="to" value="{{ $filters['to'] ?? '' }}" aria-describedby="dashboard-custom-help">
            </div>
            @if($reader === 'owner')
                <div>
                    <label class="form-label" for="dashboard-department">{{ __('executive_dashboard.department') }}</label>
                    <input class="form-control" type="text" id="dashboard-department" name="department" value="{{ $filters['department'] ?? '' }}" dir="ltr"
                        maxlength="32" autocomplete="off" spellcheck="false" aria-describedby="dashboard-department-help">
                    <p class="form-text mb-0" id="dashboard-department-help">{{ __('executive_dashboard.department_help') }}</p>
                </div>
            @endif
            <div class="executive-dashboard-actions">
                <button type="submit" class="btn btn-primary">{{ __('executive_dashboard.apply') }}</button>
                <a class="btn btn-outline-secondary" href="{{ $action.'?'.http_build_query(['lang' => $locale]) }}">{{ __('executive_dashboard.reset') }}</a>
            </div>
            <p class="form-text mb-0" id="dashboard-custom-help">{{ __('executive_dashboard.custom_help') }}</p>
        </form>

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
            @php $period = $summary['period']; @endphp
            <div class="executive-dashboard-period mb-4" data-dashboard-period="{{ $period['key'] }}">
                <p class="fw-medium mb-1">{{ __('executive_dashboard.periods.'.$period['key']) }}: <bdi dir="ltr">{{ $period['current']['from'] }}</bdi> – <bdi dir="ltr">{{ $period['current']['to'] }}</bdi>
                    <span class="text-body-secondary small">({{ $range($period['current']) }})</span></p>
                <p class="small text-body-secondary mb-1">{{ __('executive_dashboard.compared', ['days' => $period['comparison']['days']]) }}: <bdi dir="ltr">{{ $period['comparison']['from'] }}</bdi> – <bdi dir="ltr">{{ $period['comparison']['to'] }}</bdi></p>
                <p class="small text-body-secondary mb-0">{{ __('executive_dashboard.basis') }} {{ __('executive_dashboard.money_help') }}</p>
            </div>

            @include('dashboards._charts')

            <div class="executive-dashboard-sections">
            @if($summary['visa'] !== null)
                <section class="executive-dashboard-section" aria-labelledby="dashboard-visa-title" data-dashboard-section="visa">
                    <h3 id="dashboard-visa-title" class="h6">{{ __('executive_dashboard.visa') }}</h3>
                    <ul class="executive-dashboard-counts list-unstyled">
                        @foreach($periods as $key => $title)
                            <li><span>{{ __('executive_dashboard.requests') }} · {{ $title }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="visa.{{ $key }}">{{ $summary['visa'][$key]['requests'] }}</bdi></li>
                        @endforeach
                    </ul>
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
                    @isset($links['visa'])<a class="btn btn-sm btn-outline-primary mt-3" href="{{ $links['visa'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.visa') }}</span></a>@endisset
                </section>
            @endif
            @if($summary['tickets'] !== null)
                <section class="executive-dashboard-section" aria-labelledby="dashboard-tickets-title" data-dashboard-section="tickets">
                    <h3 id="dashboard-tickets-title" class="h6">{{ __('executive_dashboard.tickets') }}</h3>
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
                        <h4 class="h6 small fw-medium mt-3">{{ $title }}</h4>
                        <p class="small mb-1">{{ __('executive_dashboard.ordinary') }}: <bdi dir="ltr" class="fw-medium" data-dashboard-count="tickets.{{ $key }}.ordinary">{{ $ticketSummary['ordinary']['tickets'] }}</bdi></p>
                        @include('dashboards._money', ['rows' => $ordinary, 'columns' => $amounts, 'label' => null, 'caption' => __('executive_dashboard.ordinary').' — '.$title])
                        <p class="small mb-1 mt-2">{{ __('executive_dashboard.refunds') }}</p>
                        @include('dashboards._money', ['rows' => $refunds, 'columns' => $refundAmounts, 'label' => __('executive_dashboard.operation'), 'caption' => __('executive_dashboard.refunds').' — '.$title])
                    @endforeach
                    @isset($links['tickets'])<a class="btn btn-sm btn-outline-primary mt-3" href="{{ $links['tickets'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.tickets') }}</span></a>@endisset
                </section>
            @endif
            @if($summary['ground'] !== null)
                <section class="executive-dashboard-section" aria-labelledby="dashboard-ground-title" data-dashboard-section="ground">
                    <h3 id="dashboard-ground-title" class="h6">{{ __('executive_dashboard.ground') }}</h3>
                    @foreach($periods as $key => $title)
                        @php $rows = array_map(fn ($currency, $money) => [null, $currency, $money], array_keys($summary['ground'][$key]['money']), $summary['ground'][$key]['money']); @endphp
                        <h4 class="h6 small fw-medium mt-3">{{ $title }}</h4>
                        <p class="small mb-1">{{ __('executive_dashboard.orders') }}: <bdi dir="ltr" class="fw-medium" data-dashboard-count="ground.{{ $key }}">{{ $summary['ground'][$key]['orders'] }}</bdi></p>
                        @include('dashboards._money', ['rows' => $rows, 'columns' => $amounts, 'label' => null, 'caption' => __('executive_dashboard.ground').' — '.$title])
                    @endforeach
                    @isset($links['ground'])<a class="btn btn-sm btn-outline-primary mt-3" href="{{ $links['ground'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.ground') }}</span></a>@endisset
                </section>
            @endif
            @if($summary['finance'] !== null)
                <section class="executive-dashboard-section" aria-labelledby="dashboard-finance-title" data-dashboard-section="finance">
                    <h3 id="dashboard-finance-title" class="h6">{{ __('executive_dashboard.finance') }}</h3>
                    <p class="small text-body-secondary">{{ __('executive_dashboard.finance_help') }}</p>
                    @foreach(['visa', 'tickets', 'ground'] as $module)
                        @continue($summary[$module] === null)
                        <h4 class="h6 small fw-medium">{{ __('executive_dashboard.modules.'.$module) }}</h4>
                        <ul class="executive-dashboard-counts list-unstyled">
                            @foreach(\App\Dashboards\ExecutiveSummary::FINANCE_OPEN as $status)
                                <li><span>{{ __('finance_delivery.statuses.'.$status) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="finance.{{ $module }}.{{ $status }}">{{ $summary['finance'][$module][$status] }}</bdi></li>
                            @endforeach
                            <li class="fw-medium"><span>{{ __('executive_dashboard.attention') }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="finance.{{ $module }}.attention">{{ $summary['finance'][$module]['attention'] }}</bdi></li>
                        </ul>
                    @endforeach
                    @php $held = $summary['finance']['held']; @endphp
                    <h4 class="h6 small fw-medium">{{ __('executive_dashboard.held_title') }}</h4>
                    @if(($held['status'] ?? null) === 'connected')
                        <p class="small text-body-secondary mb-1">{{ __('executive_dashboard.held_help') }}</p>
                        <ul class="executive-dashboard-counts list-unstyled">
                            @foreach(['count' => 'held', 'waiting' => 'held_waiting', 'usable' => 'held_usable'] as $key => $label)
                                <li @class(['fw-medium text-danger-emphasis' => $key === 'count' && $held[$key] > 0])><span>{{ __('executive_dashboard.'.$label) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="finance.held.{{ $key }}">{{ $held[$key] }}</bdi></li>
                            @endforeach
                        </ul>
                    @else
                        <p class="small mb-0" data-dashboard-count="finance.held.unavailable">{{ __('ui_reference.unavailable') }}</p>
                    @endif
                    @isset($links['finance'])<a class="btn btn-sm btn-outline-primary mt-3" href="{{ $links['finance'] }}">{{ __('executive_dashboard.open') }}<span class="visually-hidden">: {{ __('executive_dashboard.finance') }}</span></a>@endisset
                </section>
            @endif
            <section class="executive-dashboard-section" aria-labelledby="dashboard-attendance-title" data-dashboard-section="attendance">
                <h3 id="dashboard-attendance-title" class="h6">{{ __('executive_dashboard.attendance') }}</h3>
                @php
                    $attendance = $summary['attendance'];
                    // Hours and minutes rounded down; the exact approved seconds stay in the data attribute.
                    $hours = fn (int $seconds): string => sprintf('%d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
                    // Person-days proven required on whole closed days; a summary without this contract, or a null, stays unknown.
                    $missing = is_array($attendance['no_registration'] ?? null) && ($attendance['no_registration']['scope'] ?? null) === 'proven_subset' ? $attendance['no_registration'] : [];
                @endphp
                @if(($attendance['status'] ?? null) === 'connected')
                    <p class="small text-body-secondary mb-1" data-dashboard-attendance="connected">{{ __('executive_dashboard.attendance_help') }}</p>
                    <h4 class="h6 small fw-medium">{{ __('executive_dashboard.attendance_now') }}</h4>
                    <ul class="executive-dashboard-counts list-unstyled">
                        @foreach($attendance['now'] as $key => $count)
                            <li @class(['fw-medium text-danger-emphasis' => $key === 'pending_review_sessions' && $count > 0])><span>{{ __('executive_dashboard.attendance_counts.'.$key) }}</span><bdi dir="ltr" class="executive-dashboard-number" data-dashboard-count="attendance.now.{{ $key }}">{{ $count }}</bdi></li>
                        @endforeach
                    </ul>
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
                    <p class="small text-body-secondary mb-0 mt-1" data-dashboard-attendance-unknown>{{ __('executive_dashboard.attendance_unknown') }}</p>
                @else
                    {{-- Not connected: never shown as zero. --}}
                    <p class="small mb-0" data-dashboard-attendance="{{ $attendance['status'] ?? 'not_connected' }}">{{ __('ui_reference.unavailable') }}</p>
                @endif
            </section>
            </div>
        @endif
    </div>
</section>
