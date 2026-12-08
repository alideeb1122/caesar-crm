{{--
    OWNER-OVERVIEW panels at the top of the overview (OwnerOverviewPanels and the same executive summary): the Visa,
    Reservations and HR cards with today's entries first, then the Finance comprehensive report headline as the Finance
    page shows it, then quick access. Read-only: each whole card is one link to its Owner section page, and nothing inside
    a card is a second control. A figure keeps its own meaning and is never summed; a source that could not be read says
    so and is never shown as zero, and "none yet" is worded apart from both.
--}}
@php
    $unavailable = \App\Dashboards\OwnerOverviewPanels::UNAVAILABLE;
    $panelSummary = ($dashboard['state'] ?? null) === 'ready' ? $dashboard['summary'] : null;
    // Today's entries (ExecutiveSummary::today), whatever period the chart shows; a service that did not read stays unavailable.
    $today = $panelSummary['today'] ?? null;
    $todayOf = fn (string $module, string $key): ?int => $today !== null && ($panelSummary[$module] ?? null) !== null ? $today[$key] : null;
    $queue = $panelSummary['visa']['queue'] ?? null;
    $attendanceConnected = ($panelSummary['attendance']['status'] ?? null) === 'connected';
    // [figure key, label, value (int, null = unavailable, or a prepared text)]; the first list is today's, the second the current state.
    $cards = [
        'visa' => ['e-passport', 'gold', route('owner.page', ['page' => 'visa', 'lang' => $locale]), [
            ['visa.today', __('owner_overview.cards.visa_today'), $todayOf('visa', 'visa')],
        ], [
            ['visa.new', __('owner_overview.cards.visa_new'), $queue['new'] ?? null],
            ['visa.awaiting_head', __('owner_overview.cards.visa_awaiting_head'), $queue['awaiting_head'] ?? null],
            ['visa.change_request', __('owner_overview.cards.visa_change_request'), $queue['change_request'] ?? null],
        ]],
        'reservations' => ['plane', 'teal', $workspaceUrls['reservations'], [
            ['reservations.tickets', __('owner_overview.cards.tickets'), $todayOf('tickets', 'tickets')],
            ['reservations.ground', __('owner_overview.cards.ground'), $todayOf('ground', 'ground')],
        ], []],
        'hr' => ['users', 'blue', $workspaceUrls['hr'], [
            ['hr.attendance_today', __('owner_overview.cards.attendance_today'), $attendanceConnected && $today !== null ? $today['attendance_people'] : null],
        ], [
            ['hr.on_duty', __('owner_overview.cards.on_duty'), $attendanceConnected ? $panelSummary['attendance']['now']['open_sessions'] : null],
            ['hr.summary', __('owner_overview.cards.latest_summary'), match (true) {
                $panels['summary'] === $unavailable => null,
                $panels['summary'] === null => __('owner_overview.cards.summary_none'),
                default => __('owner_overview.cards.summary_at', ['date' => $panels['summary']->work_date, 'time' => \App\Attendance\AttendanceToday::local($panels['summary']->captured_at)])
                    .' · '.__('hr_workspace.summary.states.'.$panels['summary']->state),
            }],
            ['hr.complaints', __('owner_overview.cards.new_complaints'), $panels['complaints'] === $unavailable ? null : $panels['complaints']],
        ]],
    ];
    $state = fn (mixed $value): string => $value === null ? 'unavailable' : (is_int($value) ? 'count' : 'text');
@endphp
<section class="owner-panels" aria-labelledby="owner-panels-title">
    <div class="owner-panels-heading">
        <h2 id="owner-panels-title">{{ __('owner_overview.cards.label') }}</h2>
        @if($today !== null)<small data-owner-today="{{ $today['date'] }}">{{ __('owner_overview.cards.today', ['date' => \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $today['date'])->format('d/m/Y')]) }}</small>@endif
    </div>
    <div class="owner-panels-row">
        @foreach($cards as $card => [$icon, $tone, $cardUrl, $daily, $current])
            <article class="card owner-panel-card" data-owner-panel="{{ $card }}" aria-labelledby="owner-panel-{{ $card }}">
                <div class="owner-section-heading">
                    <h3 id="owner-panel-{{ $card }}"><a class="owner-panel-link" href="{{ $cardUrl }}">{{ __('owner_overview.cards.'.$card.'_title') }}</a><i class="ti tabler-chevron-left direction-arrow owner-panel-arrow" aria-hidden="true"></i></h3>
                    <span class="owner-icon-tile owner-{{ $tone }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i></span>
                </div>
                <dl class="owner-panel-today">
                    @foreach($daily as [$key, $label, $value])
                        <div class="owner-panel-figure" data-owner-panel-figure="{{ $key }}" data-owner-panel-state="{{ $state($value) }}">
                            <dt>{{ $label }}</dt>
                            <dd>@if(is_int($value))<strong>@include('owner.partials.overview-count', ['value' => $value])</strong>@else<span class="owner-unavailable">{{ __('ui_reference.unavailable') }}</span>@endif</dd>
                        </div>
                    @endforeach
                </dl>
                @if($current !== [])
                    <dl class="owner-panel-list">
                        @foreach($current as [$key, $label, $value])
                            <div class="owner-panel-row" data-owner-panel-figure="{{ $key }}" data-owner-panel-state="{{ $state($value) }}">
                                <dt>{{ $label }}</dt>
                                <dd>@if($value === null)<span class="owner-unavailable">{{ __('ui_reference.unavailable') }}</span>@elseif(is_int($value))<strong><bdi dir="ltr">{{ $value }}</bdi></strong>@else<small class="owner-panel-text">{{ $value }}</small>@endif</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </article>
        @endforeach
    </div>
</section>

<section class="owner-finance-panel" aria-labelledby="owner-overview-finance-title" data-owner-finance-panel="{{ $panels['finance'] === $unavailable ? 'unavailable' : 'ready' }}">
    <div class="owner-panel-heading">
        <h2 id="owner-overview-finance-title">{{ __('finance_daily.owner_section_title') }}</h2>
        <a class="owner-text-action" href="{{ route('owner.finance-reports.index', ['lang' => $locale]) }}">{{ __('owner_overview.finance_open') }}<i class="ti tabler-arrow-left direction-arrow" aria-hidden="true"></i></a>
    </div>
    @if($panels['finance'] === $unavailable)
        <div class="alert alert-warning" role="status">{{ __('finance_daily.report_states.read_failed') }}</div>
    @else
        @include('finance.daily-report._headline', ['headline' => $panels['finance'], 'compact' => true])
    @endif
</section>

@include('owner.partials.quick-access')
