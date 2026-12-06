@php
    // OWNER-NAV: the one Owner menu, rendered on every Owner page, in the narrow drawer and in the no-JS menu alike. The
    // overview stays first and direct; four groups follow in the approved order. Every entry is an existing Owner route.
    // The group holding the current page renders open with that page marked; every other group renders closed, so the
    // overview starts with all groups closed and every page load derives the state again from $current.
    $financeUrl = route('owner.finance-reports.index', ['lang' => $locale]);
    $workspaceGroups = [
        'daily' => ['calendar', [
            ['calendar', route('owner.calendar.index', ['lang' => $locale]), __('calendar_inbox.menu')],
            ['attendance', route('owner.attendance.index', ['lang' => $locale]), __('attendance_ui.title')],
            ['assignments', $workspaceUrls['assignments'], __('owner_preview.assignments')],
            ['announcements', $workspaceUrls['announcements'], __('owner_preview.announcements')],
        ]],
        'operations' => ['plane', [
            ['visa', $workspaceUrls['visa'], __('owner_preview.visa')],
            ['reservations', $workspaceUrls['reservations'], __('owner_preview.reservations')],
            ['transport', $workspaceUrls['transport'], __('owner_preview.transport')],
        ]],
        // FIN-DAILY-REPORT: the Owner's read-only comprehensive report and its latest saves, both on the Finance page.
        'finance' => ['chart-donut', [
            ['finance-reports', $financeUrl, __('finance_daily.menu')],
            ['finance-reports-recent', $financeUrl.'#owner-finance-daily-recent-title', __('finance_daily.previous_reports')],
        ]],
        // HR complaints and attendance summaries stay tabs of the HR entry, not entries of their own.
        'company' => ['sitemap', [
            ['hr', $workspaceUrls['hr'], __('owner_navigation.hr')],
            ['departments', $departmentsUrl, __('owner_departments.title')],
            ['employees', $workspaceUrls['employees'], __('owner_navigation.accounts')],
            ['reports', $workspaceUrls['reports'], __('owner_preview.reports')],
            ['files', $workspaceUrls['files'], __('owner_preview.files')],
            ['conversations', $workspaceUrls['conversations'], __('owner_navigation.conversations')],
            ['audit', $workspaceUrls['audit'], __('owner_preview.audit')],
            ['sessions', $sessionsUrl, __('owner.sessions')],
            ['settings', $workspaceUrls['settings'], __('owner_preview.settings')],
        ]],
    ];
    // The other read-only finance routes, present only where the real Owner page assembly provides them.
    if (isset($financeDeliveryUrl)) {
        // S15-VISA-FIN and S18-RES-REPORTS A: the read-only company visa financial and reservations reports.
        $workspaceGroups['finance'][1][] = ['visa-finance-report', route('owner.visa-finance-report.index', ['lang' => $locale]), __('visa_finance_report.menu')];
        $workspaceGroups['finance'][1][] = ['reservation-report', route('owner.reservation-report.index', ['lang' => $locale]), __('reservation_report.menu')];
        $workspaceGroups['finance'][1][] = ['finance-delivery', $financeDeliveryUrl, __('finance_delivery.owner_title')];
    }
    if (isset($financeRecipientsUrl)) {
        $workspaceGroups['finance'][1][] = ['finance-recipients', $financeRecipientsUrl, __('finance_recipients.owner_title')];
    }
@endphp
<ul class="menu-inner py-1" data-workspace-links="owner">
    <li class="menu-item {{ $current === 'overview' ? 'active' : '' }}"><a class="menu-link" href="{{ $overviewUrl }}" title="{{ __('owner_preview.overview') }}" @if($current === 'overview') aria-current="page" @endif><i class="menu-icon icon-base ti tabler-smart-home" aria-hidden="true"></i><div>{{ __('owner_preview.overview') }}</div></a></li>
    @foreach($workspaceGroups as $group => [$groupIcon, $groupLinks])
        @php($groupOpen = in_array($current, array_column($groupLinks, 0), true))
        <li @class(['menu-item', 'active' => $groupOpen, 'open' => $groupOpen]) data-owner-nav-group="{{ $group }}">
            {{-- vuexy-workspace-menu.js keeps aria-expanded in step with the vendor menu; without JS every group is shown. --}}
            <button type="button" class="menu-link menu-toggle" aria-expanded="{{ $groupOpen ? 'true' : 'false' }}" title="{{ __('owner_navigation.groups.'.$group) }}"><i class="menu-icon icon-base ti tabler-{{ $groupIcon }}" aria-hidden="true"></i><div>{{ __('owner_navigation.groups.'.$group) }}</div></button>
            <ul class="menu-sub">
                @foreach($groupLinks as [$key, $url, $label])
                    <li class="menu-item {{ $current === $key ? 'active' : '' }}"><a class="menu-link" href="{{ $url }}" title="{{ $label }}" @if($current === $key) aria-current="page" @endif><div>{{ $label }}</div></a></li>
                @endforeach
            </ul>
        </li>
    @endforeach
</ul>
