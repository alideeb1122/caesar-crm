@php
    // OWNER-NAV: the one Owner menu, rendered on every Owner page, in the narrow drawer and in the no-JS menu alike. The
    // overview stays first and direct; four groups follow in the approved order. Every entry is an existing Owner route.
    // The group holding the current page renders open with that page marked; every other group renders closed, so the
    // overview starts with all groups closed and every page load derives the state again from $current.
    // OWNER-NAV-ICONS: each destination carries its own bundled Tabler glyph (public/ui/vuexy/icons.css) instead of the dot;
    // a fifth value names the live count of work waiting for the Owner there.
    $financeUrl = route('owner.finance-reports.index', ['lang' => $locale]);
    $workspaceGroups = [
        'daily' => ['calendar', [
            ['calendar', route('owner.calendar.index', ['lang' => $locale]), __('calendar_inbox.menu'), 'calendar', 'calendar'],
            ['attendance', route('owner.attendance.index', ['lang' => $locale]), __('attendance_ui.title'), 'clock', 'attendance'],
            ['assignments', $workspaceUrls['assignments'], __('owner_preview.assignments'), 'list-check'],
            ['announcements', $workspaceUrls['announcements'], __('owner_preview.announcements'), 'speakerphone'],
            // DEPARTMENT-DAILY-REPORTS: every department's sent daily report, and the ones still missing.
            ['department-reports', route('owner.department-reports.index', ['lang' => $locale]), __('department_reports.owner.menu'), 'calendar-stats'],
        ]],
        'operations' => ['plane', [
            ['visa', $workspaceUrls['visa'], __('owner_preview.visa'), 'e-passport'],
            ['reservations', $workspaceUrls['reservations'], __('owner_preview.reservations'), 'plane'],
            ['transport', $workspaceUrls['transport'], __('owner_preview.transport'), 'bus'],
        ]],
        // FIN-DAILY-REPORT: the Owner's read-only comprehensive report and its latest saves, both on the Finance page.
        'finance' => ['chart-donut', [
            ['finance-reports', $financeUrl, __('finance_daily.menu'), 'chart-bar'],
            ['finance-reports-recent', $financeUrl.'#owner-finance-daily-recent-title', __('finance_daily.previous_reports'), 'history'],
        ]],
        // HR complaints and attendance summaries stay tabs of the HR entry, not entries of their own.
        'company' => ['sitemap', [
            ['hr', $workspaceUrls['hr'], __('owner_navigation.hr'), 'users'],
            ['departments', $departmentsUrl, __('owner_departments.title'), 'sitemap'],
            ['employees', $workspaceUrls['employees'], __('owner_navigation.accounts'), 'user'],
            ['reports', $workspaceUrls['reports'], __('owner_preview.reports'), 'trending-up'],
            ['files', $workspaceUrls['files'], __('owner_preview.files'), 'folder'],
            ['conversations', $workspaceUrls['conversations'], __('owner_navigation.conversations'), 'messages'],
            ['audit', $workspaceUrls['audit'], __('owner_preview.audit'), 'eye'],
            ['sessions', $sessionsUrl, __('owner.sessions'), 'devices'],
            ['settings', $workspaceUrls['settings'], __('owner_preview.settings'), 'settings'],
        ]],
    ];
    // The other read-only finance routes, present only where the real Owner page assembly provides them.
    if (isset($financeDeliveryUrl)) {
        // S15-VISA-FIN and S18-RES-REPORTS A: the read-only company visa financial and reservations reports.
        $workspaceGroups['finance'][1][] = ['visa-finance-report', route('owner.visa-finance-report.index', ['lang' => $locale]), __('visa_finance_report.menu'), 'e-passport'];
        $workspaceGroups['finance'][1][] = ['reservation-report', route('owner.reservation-report.index', ['lang' => $locale]), __('reservation_report.menu'), 'plane'];
        $workspaceGroups['finance'][1][] = ['finance-delivery', $financeDeliveryUrl, __('finance_delivery.owner_title'), 'mail'];
    }
    if (isset($financeRecipientsUrl)) {
        $workspaceGroups['finance'][1][] = ['finance-recipients', $financeRecipientsUrl, __('finance_recipients.owner_title'), 'users'];
    }
    // CRM-UI-DEC15: drawn by the shared sidebar partial every role uses; the entries above are unchanged.
    $navEntries = [['url' => $overviewUrl, 'label' => __('owner_preview.overview'), 'icon' => 'smart-home', 'active' => $current === 'overview']];
    foreach ($workspaceGroups as $group => [$groupIcon, $groupLinks]) {
        $navEntries[] = ['group' => $group, 'label' => __('owner_navigation.groups.'.$group), 'icon' => $groupIcon,
            'links' => array_map(fn (array $link): array => ['url' => $link[1], 'label' => $link[2], 'icon' => $link[3], 'active' => $current === $link[0]] + (isset($link[4]) ? ['attention' => $link[4]] : []), $groupLinks)];
    }
@endphp
<ul class="menu-inner py-1" data-workspace-links="owner">
    @include('layouts.partials.workspace-nav', ['navEntries' => $navEntries, 'navGroupAttribute' => 'data-owner-nav-group'])
</ul>
