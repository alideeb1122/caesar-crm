@php
    $workspaceNavigation = [
        ['overview', 'smart-home', $overviewUrl, __('owner_preview.overview')],
        ['calendar', 'calendar', route('owner.calendar.index', ['lang' => $locale]), __('calendar_inbox.menu')],
        ['attendance', 'clock', route('owner.attendance.index', ['lang' => $locale]), __('attendance_ui.title')],
        ['visa', 'e-passport', $workspaceUrls['visa'], __('owner_preview.visa')],
        ['reservations', 'plane', $workspaceUrls['reservations'], __('owner_preview.reservations')],
        ['transport', 'bus', $workspaceUrls['transport'], __('owner_preview.transport')],
        ['hr', 'clock', $workspaceUrls['hr'], __('owner_preview.hr')],
        ['departments', 'sitemap', $departmentsUrl, __('owner_departments.title')],
        ['employees', 'users', $workspaceUrls['employees'], __('owner_accounts.title')],
        ['reports', 'chart-bar', $workspaceUrls['reports'], __('owner_preview.reports')],
        ['assignments', 'list-check', $workspaceUrls['assignments'], __('owner_preview.assignments')],
        ['announcements', 'speakerphone', $workspaceUrls['announcements'], __('owner_preview.announcements')],
        ['files', 'folder', $workspaceUrls['files'], __('owner_preview.files')],
        ['conversations', 'messages', $workspaceUrls['conversations'], __('owner_preview.conversations')],
        ['audit', 'history', $workspaceUrls['audit'], __('owner_preview.audit')],
        ['sessions', 'devices', $sessionsUrl, __('owner.sessions')],
        ['settings', 'settings', $workspaceUrls['settings'], __('owner_preview.settings')],
    ];
    // Direct read-only route, present only where the real Owner page assembly provides it.
    if (isset($financeRecipientsUrl)) {
        array_splice($workspaceNavigation, -1, 0, [['finance-recipients', 'mail', $financeRecipientsUrl, __('finance_recipients.owner_title')]]);
    }
    if (isset($financeDeliveryUrl)) {
        array_splice($workspaceNavigation, -1, 0, [['finance-delivery', 'list-check', $financeDeliveryUrl, __('finance_delivery.owner_title')]]);
        // S15-VISA-FIN: the read-only company visa financial report, beside the other finance reads of the real Owner pages.
        array_splice($workspaceNavigation, -1, 0, [['visa-finance-report', 'chart-bar', route('owner.visa-finance-report.index', ['lang' => $locale]), __('visa_finance_report.menu')]]);
        // S18-RES-REPORTS A: the read-only company reservations report (tickets and ground).
        array_splice($workspaceNavigation, -1, 0, [['reservation-report', 'chart-bar', route('owner.reservation-report.index', ['lang' => $locale]), __('reservation_report.menu')]]);
        // FIN-REPORTS: the explicit Finance entry opens the read-only Finance reports by period.
        array_splice($workspaceNavigation, -1, 0, [['finance-reports', 'chart-donut', route('owner.finance-reports.index', ['lang' => $locale]), __('finance_reports.owner_menu')]]);
    }
@endphp
<ul class="menu-inner py-1" data-workspace-links="owner">
    @foreach($workspaceNavigation as [$key, $icon, $url, $label])
        <li class="menu-item {{ $current === $key ? 'active' : '' }}"><a class="menu-link" href="{{ $url }}" title="{{ $label }}" @if($current === $key) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-{{ $icon }}" aria-hidden="true"></i><div>{{ $label }}</div></a></li>
    @endforeach
</ul>
