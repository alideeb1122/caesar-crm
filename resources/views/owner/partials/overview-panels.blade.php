{{--
    OWNER-OVERVIEW panels below the company activity card (OwnerOverviewPanels and the same executive summary): the Finance
    comprehensive report headline as the Finance page shows it, then Visa, Reservations and HR cards, then quick access.
    Read-only: every link opens an existing Owner page. A figure keeps its own meaning and is never summed; a source that
    could not be read says so and is never shown as zero, and "none yet" is worded apart from both.
--}}
@php
    $unavailable = \App\Dashboards\OwnerOverviewPanels::UNAVAILABLE;
    $panelSummary = ($dashboard['state'] ?? null) === 'ready' ? $dashboard['summary'] : null;
    $panelPeriod = $panelSummary === null ? null : __('executive_dashboard.periods.'.$panelSummary['period']['key']);
    $visaUrl = route('owner.page', ['page' => 'visa', 'lang' => $locale]);
    // The visa list filters by stage but not by department, so a stage link exists only for the company-wide summary.
    $stageUrl = fn (string $stage): ?string => $panelSummary !== null && $panelSummary['department'] === null ? $visaUrl.'&'.http_build_query(['stage' => $stage]) : null;
    $queue = $panelSummary['visa']['queue'] ?? null;
    $attendanceNow = ($panelSummary['attendance']['status'] ?? null) === 'connected' ? $panelSummary['attendance']['now']['open_sessions'] : null;
    // [figure key, label, value (int, null = unavailable, or a prepared text), link]
    $cards = [
        'visa' => ['e-passport', 'gold', $visaUrl, __('owner_overview.cards.visa_help'), [
            ['visa.new', __('owner_overview.cards.visa_new'), $queue['new'] ?? null, $stageUrl('new') ?? $visaUrl],
            ['visa.awaiting_head', __('owner_overview.cards.visa_awaiting_head'), $queue['awaiting_head'] ?? null, $stageUrl('awaiting_head') ?? $visaUrl],
            ['visa.change_request', __('owner_overview.cards.visa_change_request'), $queue['change_request'] ?? null, $stageUrl('change_request') ?? $visaUrl],
        ]],
        'reservations' => ['plane', 'teal', $workspaceUrls['reservations'], $panelPeriod === null ? __('owner_overview.cards.reservations_help') : __('owner_overview.cards.reservations_period', ['period' => $panelPeriod]), [
            ['reservations.tickets', __('owner_overview.cards.tickets'), $panelSummary['tickets']['current']['ordinary']['tickets'] ?? null, route('owner.reservation-tickets.index', ['lang' => $locale])],
            ['reservations.ground', __('owner_overview.cards.ground'), $panelSummary['ground']['current']['orders'] ?? null, route('owner.reservation-ground.index', ['lang' => $locale])],
        ]],
        'hr' => ['users', 'blue', $workspaceUrls['hr'], __('owner_overview.cards.hr_help'), [
            ['hr.on_duty', __('owner_overview.cards.on_duty'), $attendanceNow, route('owner.attendance.index', ['lang' => $locale])],
            ['hr.summary', __('owner_overview.cards.latest_summary'), match (true) {
                $panels['summary'] === $unavailable => null,
                $panels['summary'] === null => __('owner_overview.cards.summary_none'),
                default => __('owner_overview.cards.summary_at', ['date' => $panels['summary']->work_date, 'time' => \App\Attendance\AttendanceToday::local($panels['summary']->captured_at)])
                    .' · '.__('hr_workspace.summary.states.'.$panels['summary']->state),
            }, route('owner.hr.summaries.index', ['lang' => $locale])],
            ['hr.complaints', __('owner_overview.cards.new_complaints'), $panels['complaints'] === $unavailable ? null : $panels['complaints'], route('owner.hr.complaints.index', ['lang' => $locale, 'status' => 'submitted'])],
        ]],
    ];
@endphp
<section class="owner-finance-panel" aria-labelledby="owner-overview-finance-title" data-owner-finance-panel="{{ $panels['finance'] === $unavailable ? 'unavailable' : 'ready' }}">
    <div class="owner-panel-heading">
        <div><h2 id="owner-overview-finance-title">{{ __('finance_daily.owner_section_title') }}</h2><p>{{ __('owner_overview.finance_help') }}</p></div>
        <a class="owner-text-action" href="{{ route('owner.finance-reports.index', ['lang' => $locale]) }}">{{ __('owner_overview.finance_open') }}<i class="ti tabler-arrow-left direction-arrow" aria-hidden="true"></i></a>
    </div>
    @if($panels['finance'] === $unavailable)
        <div class="alert alert-warning" role="status">{{ __('finance_daily.report_states.read_failed') }}</div>
    @else
        @include('finance.daily-report._headline', ['headline' => $panels['finance']])
    @endif
</section>

<section class="owner-panels-row" aria-label="{{ __('owner_overview.cards.label') }}">
    @foreach($cards as $card => [$icon, $tone, $cardUrl, $help, $figures])
        <article class="card owner-panel-card" data-owner-panel="{{ $card }}" aria-labelledby="owner-panel-{{ $card }}">
            <div class="owner-section-heading">
                <div><h2 id="owner-panel-{{ $card }}"><a href="{{ $cardUrl }}">{{ __('owner_overview.cards.'.$card.'_title') }}</a></h2><p>{{ $help }}</p></div>
                <span class="owner-icon-tile owner-{{ $tone }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i></span>
            </div>
            <ul class="owner-panel-list list-unstyled">
                @foreach($figures as [$key, $label, $value, $href])
                    <li><a class="owner-panel-row" href="{{ $href }}" data-owner-panel-figure="{{ $key }}" data-owner-panel-state="{{ $value === null ? 'unavailable' : (is_int($value) ? 'count' : 'text') }}">
                        <span>{{ $label }}</span>
                        @if($value === null)
                            <span class="owner-unavailable">{{ __('ui_reference.unavailable') }}</span>
                        @elseif(is_int($value))
                            <strong><bdi dir="ltr">{{ $value }}</bdi></strong>
                        @else
                            <small class="owner-panel-text">{{ $value }}</small>
                        @endif
                        <i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i>
                    </a></li>
                @endforeach
            </ul>
        </article>
    @endforeach
</section>

@include('owner.partials.quick-access')
