@extends('layouts.workspace')
@php
    $workspaceRole = 'staff';
    $workspaceUser = $user;
    $workspaceName = \App\Identity\AccountName::display($user->display_name_ar, $user->display_name_en, $locale);
    $workspaceTitle = $catalogTitle ?? __('staff.home');
    $workspaceArea = __('staff.home');
    $workspaceHomeUrl = route('staff.home', ['lang' => $locale]);
    // Catalog screens pass a validated language URL that keeps their filter, entry and page context.
    // Otherwise the switch keeps the current route and its query (filters, page), changing only the language.
    $workspaceLanguageUrl = $catalogLanguageUrl ?? route(request()->route()->getName(), [...array_diff_key(request()->query(), request()->route()->parameters()), ...request()->route()->parameters(), 'lang' => $locale === 'ar' ? 'en' : 'ar']);
    // Presentation only: the catalog service independently rejects every other role, department and session.
    $visaCatalogLink = ($role ?? null) === 'department_head' && ($department->code ?? null) === 'VISA' && ($department->status ?? null) === 'active';
    // Presentation only: EmployeeVisaRequests independently rejects every role except the active VISA employee.
    $visaRequestsLink = ($role ?? null) === 'employee' && ($department->code ?? null) === 'VISA' && ($department->status ?? null) === 'active';
    // Presentation only: TicketRequests, TicketSuppliers and TicketCreation independently re-check the active RESERVATIONS role.
    $ticketLink = in_array($role ?? null, ['employee', 'department_head'], true) && ($department->code ?? null) === 'RESERVATIONS' && ($department->status ?? null) === 'active';
    // Presentation only: FinanceWorkspaceAccess independently re-checks the active FINANCE employee or head on every read.
    $financeLink = in_array($role ?? null, \App\Finance\FinanceWorkspaceAccess::ROLES, true) && ($department->code ?? null) === \App\Finance\FinanceWorkspaceAccess::DEPARTMENT && ($department->status ?? null) === 'active';
    // Presentation only: DepartmentFileAccess independently re-checks the account's role, department and each file's scope.
    $departmentFilesLink = \App\DepartmentFiles\DepartmentFileAccess::eligible($role ?? null, $department ?? null);
    // Presentation only: AnnouncementAccess independently re-checks the account on every read and command.
    $announcementsLink = \App\Announcements\AnnouncementAccess::eligible($role ?? null, $department ?? null);
    // Presentation only: ComplaintAccess independently re-checks the account on every read and command.
    $complaintsLink = \App\Complaints\ComplaintAccess::submits($role ?? null, $department ?? null);
    $complaintsHrLink = \App\Complaints\ComplaintAccess::handles($role ?? null, $department ?? null);
    // Presentation only: DepartmentReportAccess independently re-checks the head or HR writer on every read and command.
    $dailyReportLink = \App\DepartmentReports\DepartmentReportAccess::writes($role ?? null, $department ?? null);
    // Presentation only: ArgoAccess independently re-checks the active RESERVATIONS head on every read and command.
    // The Argo-inspired theme is scoped to the Argo screens of an eligible head; every other screen keeps the CRM palette.
    $argoLink = \App\Argo\ArgoAccess::eligible($role ?? null, $department ?? null);
    // Presentation only: ArgoReports independently re-checks the active RESERVATIONS employee on every read and command.
    $argoReportsLink = \App\Argo\ArgoAccess::reports($role ?? null, $department ?? null);
    $workspaceTheme = $argoLink && request()->routeIs('staff.argo.*') ? 'argo' : null;
    // Request search for the two visa readers only; the list re-authorizes. The head searches every department request.
    // A module screen may pass its own scoped destination (the ground screens search ground orders).
    if (request()->routeIs('staff.calendar.*') || request()->routeIs('staff.attendance.*') || request()->routeIs('staff.attendance-hr.*')) {
        $workspaceRequestSearch = null;
    } elseif (isset($shellSearch)) {
        $workspaceRequestSearch = $shellSearch;
    } elseif ($visaRequestsLink) {
        $workspaceRequestSearch = ['action' => route('staff.visa-requests.index')];
    } elseif ($visaCatalogLink) {
        $workspaceRequestSearch = ['action' => route('staff.visa-reviews.index'), 'view' => 'all'];
    } elseif ($ticketLink) {
        $workspaceRequestSearch = ['action' => route('staff.reservation-tickets.index'), 'label' => 'reservation_ticket_ui.search_label', 'submit' => 'reservation_ticket_ui.apply', 'max' => 100];
    } elseif ($financeLink) {
        $workspaceRequestSearch = ['action' => route('staff.finance-inbox.index'), 'label' => 'finance_inbox.search_label', 'submit' => 'finance_inbox.apply', 'max' => \App\Finance\FinanceInbox::SEARCH_MAX];
    }
    // CRM-UI-DEC15: the sidebar in compact groups after the Owner's menu. Each destination keeps the presentation flag above
    // that already gated it; grouping changes neither who sees a link nor where it leads. The daily report stays first, then
    // home, the department's own work, the shared workday and the account services.
    $navLink = fn (string $url, string $label, string $icon, bool $active, array $extra = []): array => ['url' => $url, 'label' => __($label), 'icon' => $icon, 'active' => $active] + $extra;
    $navUrl = fn (string $name, array $query = []): string => route($name, $query + ['lang' => $locale]);
    $activeDepartment = ($department->status ?? null) === 'active';
    $visaGroup = $reservationsGroup = $financeGroup = $argoGroup = $workdayGroup = $servicesGroup = [];
    if ($visaRequestsLink) {
        $visaGroup[] = $navLink($navUrl('staff.visa-requests.index'), 'visa_request_ui.menu', 'e-passport', request()->routeIs('staff.visa-requests.*'), ['attention' => 'visa_returned']);
    }
    if ($visaCatalogLink) {
        $visaGroup[] = $navLink($navUrl('staff.visa-catalog.index', ['kind' => 'country']), 'visa_catalog.catalog_title', 'e-passport', request()->routeIs('staff.visa-catalog.*'));
        // Presentation only: HeadVisaReviews and VisaChangeReviews independently reject every role except the active VISA head.
        $visaGroup[] = $navLink($navUrl('staff.visa-reviews.index'), 'visa_review_ui.menu', 'list-check', request()->routeIs('staff.visa-reviews.*'), ['attention' => 'visa_reviews']);
        $visaGroup[] = $navLink($navUrl('staff.visa-changes.index'), 'visa_change_ui.menu', 'history', request()->routeIs('staff.visa-changes.*'), ['attention' => 'visa_changes']);
        // Presentation only: FinanceRouteAccess and FinanceDeliveryReads independently reject every role except the active head.
        $visaGroup[] = $navLink($navUrl('staff.finance-recipients.index'), 'finance_recipients.menu', 'mail', request()->routeIs('staff.finance-recipients.*'));
        $visaGroup[] = $navLink($navUrl('staff.finance-delivery.index'), 'finance_delivery.menu', 'list-check', request()->routeIs('staff.finance-delivery.*'), ['attention' => 'finance']);
        // Presentation only: VisaFinanceReport independently rejects every role except the active VISA head.
        $visaGroup[] = $navLink($navUrl('staff.visa-finance-report.index'), 'visa_finance_report.menu', 'chart-bar', request()->routeIs('staff.visa-finance-report.*'));
    }
    if ($ticketLink) {
        $reservationsGroup[] = $navLink($navUrl('staff.reservation-tickets.index'), 'reservation_ticket_ui.menu', 'plane', request()->routeIs('staff.reservation-tickets.*') && ! request()->routeIs('staff.reservation-tickets.corrections'));
        if ($role === 'department_head') {
            // Presentation only: TicketRequests::correctionList and correctable independently allow only the active RESERVATIONS head.
            $reservationsGroup[] = $navLink($navUrl('staff.reservation-tickets.corrections'), 'reservation_ticket_ui.corrections_menu', 'settings', request()->routeIs('staff.reservation-tickets.corrections'));
        }
        // Presentation only: GroundRequests and GroundCreation independently re-check the active RESERVATIONS role.
        $reservationsGroup[] = $navLink($navUrl('staff.reservation-ground.index'), 'reservation_ground_ui.menu', 'bus', request()->routeIs('staff.reservation-ground.*'), ['attention' => 'ground_reminders']);
        if ($role === 'department_head') {
            // Presentation only: ReservationReport independently allows only the active RESERVATIONS head.
            $reservationsGroup[] = $navLink($navUrl('staff.reservation-report.index'), 'reservation_report.menu', 'chart-bar', request()->routeIs('staff.reservation-report.*'));
            $reservationsGroup[] = $navLink($navUrl('staff.finance-recipients.index'), 'finance_recipients.menu', 'mail', request()->routeIs('staff.finance-recipients.*'));
            $reservationsGroup[] = $navLink($navUrl('staff.finance-delivery.index'), 'finance_delivery.menu', 'list-check', request()->routeIs('staff.finance-delivery.*'), ['attention' => 'finance']);
            $reservationsGroup[] = $navLink($navUrl('staff.reservation-suppliers.index'), 'reservation_ticket_ui.suppliers_menu', 'sitemap', request()->routeIs('staff.reservation-suppliers.*'));
        }
    }
    if ($argoReportsLink) {
        $reservationsGroup[] = $navLink($navUrl('staff.argo-reports.index'), 'argo_reports.menu', 'alert-triangle', request()->routeIs('staff.argo-reports.*'), ['attention' => 'argo_updates']);
    }
    if ($financeLink) {
        // Presentation only: FinanceDailyReports and FinanceReports independently re-check the Finance account on every read.
        $financeGroup[] = $navLink($navUrl('staff.finance-daily-report.index'), 'finance_daily.menu', 'table', request()->routeIs('staff.finance-daily-report.*'));
        if (\App\Finance\FinanceWorkbooks::enabled()) {
            // FIN-V5-29, presentation only: FinanceWorkbooks independently re-checks the Finance member and each workbook's owner.
            $financeGroup[] = $navLink($navUrl('staff.finance-workspace.index'), 'finance_workspace.menu', 'folder', request()->routeIs('staff.finance-workspace.*'));
        }
        foreach (['index' => ['mail', 'menu', null], 'visa' => ['e-passport', 'menu_visa', 'visa'], 'tickets' => ['plane', 'menu_tickets', 'tickets']] as $page => [$icon, $label, $count]) {
            $financeGroup[] = $navLink($navUrl('staff.finance-inbox.'.$page), 'finance_inbox.'.$label, $icon, request()->routeIs('staff.finance-inbox.'.$page), $count === null ? [] : ['badge' => (int) ($financeUnread[$count] ?? 0)]);
        }
        $financeGroup[] = $navLink($navUrl('staff.finance-reports.index'), 'finance_reports.menu', 'chart-bar', request()->routeIs('staff.finance-reports.*'));
    }
    if ($argoLink) {
        $argoGroup[] = $navLink($navUrl('staff.argo.index'), 'argo.menu', 'alert-triangle', request()->routeIs('staff.argo.*') && ! request()->routeIs('staff.argo.settings', 'staff.argo.reports.*'));
        $argoGroup[] = $navLink($navUrl('staff.argo.reports.index'), 'argo_reports.tab_reports', 'messages', request()->routeIs('staff.argo.reports.*'), ['attention' => 'argo_reports']);
        $argoGroup[] = $navLink($navUrl('staff.argo.settings'), 'argo.settings_menu', 'settings', request()->routeIs('staff.argo.settings'));
    }
    $workdayGroup[] = $navLink($navUrl('staff.calendar.index'), 'calendar_inbox.menu', 'calendar', request()->routeIs('staff.calendar.*'), ['attention' => 'calendar']);
    if (in_array($role ?? null, ['employee', 'department_head', 'hr'], true) && $activeDepartment) {
        $workdayGroup[] = $navLink($navUrl('staff.attendance.index'), 'attendance_ui.title', 'clock', request()->routeIs('staff.attendance.*'), ['attention' => 'attendance']);
    }
    if (($role ?? null) === 'hr' && $activeDepartment) {
        $workdayGroup[] = $navLink($navUrl('staff.attendance-hr.index'), 'attendance_hr_ui.title', 'list-check', request()->routeIs('staff.attendance-hr.*'), ['attention' => 'attendance_reviews']);
    }
    if ($complaintsHrLink) {
        $workdayGroup[] = $navLink($navUrl('staff.complaints.hr.index'), 'complaints.menu_hr', 'users', request()->routeIs('staff.complaints.hr.*'), ['attention' => 'complaints_hr']);
    }
    if ($announcementsLink) {
        $workdayGroup[] = $navLink($navUrl('staff.announcements.index'), 'announcements.menu', 'speakerphone', request()->routeIs('staff.announcements.*'), ['attention' => 'announcements']);
    }
    if ($complaintsLink) {
        $servicesGroup[] = $navLink($navUrl('staff.complaints.index'), 'complaints.menu', 'messages', request()->routeIs('staff.complaints.*') && ! request()->routeIs('staff.complaints.hr.*'), ['attention' => 'complaints']);
    }
    if ($departmentFilesLink) {
        $servicesGroup[] = $navLink($navUrl('staff.department-files.index'), 'department_files.menu', 'folder', request()->routeIs('staff.department-files.*'));
    }
    $servicesGroup[] = $navLink($navUrl('staff.sessions'), 'owner.sessions', 'devices', request()->routeIs('staff.sessions'));
    $navEntries = [];
    if ($dailyReportLink) {
        // DEPARTMENT-DAILY-REPORTS: the writer's permanent first entry.
        $navEntries[] = $navLink($navUrl('staff.daily-report.index'), 'department_reports.menu', 'calendar-stats', request()->routeIs('staff.daily-report.*'), ['marker' => 'data-daily-report-nav', 'strong' => true]);
    }
    $navEntries[] = $navLink($navUrl('staff.home'), 'staff.home', 'smart-home', request()->routeIs('staff.home'));
    foreach ([
        ['visa', __('workspace_navigation.groups.visa'), 'e-passport', $visaGroup, null],
        ['reservations', __('workspace_navigation.groups.reservations'), 'plane', $reservationsGroup, null],
        ['finance', __('finance_inbox.section'), 'chart-donut', $financeGroup, null],
        // The Argo-inspired theme is scoped to the Argo screens; its group keeps the marker the Argo checks look for.
        ['argo', __('argo.section'), 'alert-triangle', $argoGroup, 'data-argo-nav'],
        ['workday', __('workspace_navigation.groups.workday'), 'calendar', $workdayGroup, null],
        ['services', __('workspace_navigation.groups.services'), 'user', $servicesGroup, null],
    ] as [$group, $label, $icon, $links, $marker]) {
        $navEntries[] = ['group' => $group, 'label' => $label, 'icon' => $icon, 'links' => $links, 'marker' => $marker];
    }
@endphp
@section('workspace_tools')
    {{-- Personal unread counts are fetched separately; the shell never marks an inbox row read. --}}
    @include('owner.partials.notification-menu', ['menuScope' => 'staff'])
@endsection
@push('workspace_styles')
    <link rel="stylesheet" href="{{ asset('css/owner-notification-menu.css').'?v='.substr(hash_file('sha256', public_path('css/owner-notification-menu.css')), 0, 12) }}">
    <script defer src="{{ asset('js/owner-notification-menu.js').'?v='.substr(hash_file('sha256', public_path('js/owner-notification-menu.js')), 0, 12) }}"></script>
    @if($argoLink)
        {{-- ARGO-INCIDENT-TICKETS: the scoped theme rules and the once-a-day follow-up popup; the CRM palette applies unless the body carries the Argo theme. --}}
        <link rel="stylesheet" href="{{ asset('css/argo.css').'?v='.substr(hash_file('sha256', public_path('css/argo.css')), 0, 12) }}">
        <script defer src="{{ asset('js/argo-reminder.js').'?v='.substr(hash_file('sha256', public_path('js/argo-reminder.js')), 0, 12) }}"></script>
        <meta name="argo-reminder" content="{{ route('staff.argo.reminder', ['lang' => $locale]) }}">
    @elseif($argoReportsLink && request()->routeIs('staff.argo-reports.*'))
        <link rel="stylesheet" href="{{ asset('css/argo.css').'?v='.substr(hash_file('sha256', public_path('css/argo.css')), 0, 12) }}">
    @endif
@endpush
@section('workspace_menu')
    <ul class="menu-inner py-1" data-workspace-links="staff">
        @include('layouts.partials.workspace-nav', ['navEntries' => $navEntries, 'navGroupAttribute' => 'data-workspace-nav-group'])
    </ul>
@endsection
