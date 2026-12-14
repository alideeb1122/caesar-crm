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
    @endif
@endpush
@section('workspace_menu')
    <ul class="menu-inner py-1" data-workspace-links="staff">
        @if($dailyReportLink)
            {{-- DEPARTMENT-DAILY-REPORTS: the writer's permanent first entry. --}}
            <li class="menu-item {{ request()->routeIs('staff.daily-report.*') ? 'active' : '' }}" data-daily-report-nav><a class="menu-link" href="{{ route('staff.daily-report.index', ['lang' => $locale]) }}" title="{{ __('department_reports.menu') }}" @if(request()->routeIs('staff.daily-report.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-calendar-stats" aria-hidden="true"></i><div class="fw-semibold">{{ __('department_reports.menu') }}</div></a></li>
        @endif
        <li class="menu-item {{ request()->routeIs('staff.calendar.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.calendar.index', ['lang' => $locale]) }}" @if(request()->routeIs('staff.calendar.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-calendar" aria-hidden="true"></i><div>{{ __('calendar_inbox.menu') }}</div>@include('notifications._nav-attention', ['attention' => 'calendar'])</a></li>
        @if(in_array($role ?? null, ['employee', 'department_head', 'hr'], true) && ($department->status ?? null) === 'active')
            <li class="menu-item {{ request()->routeIs('staff.attendance.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.attendance.index', ['lang' => $locale]) }}" @if(request()->routeIs('staff.attendance.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-clock" aria-hidden="true"></i><div>{{ __('attendance_ui.title') }}</div></a></li>
        @endif
        @if(($role ?? null) === 'hr' && ($department->status ?? null) === 'active')
            <li class="menu-item {{ request()->routeIs('staff.attendance-hr.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.attendance-hr.index', ['lang' => $locale]) }}" @if(request()->routeIs('staff.attendance-hr.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-list-check" aria-hidden="true"></i><div>{{ __('attendance_hr_ui.title') }}</div></a></li>
        @endif
        @foreach(['home' => 'smart-home', 'sessions' => 'devices'] as $page => $icon)
            <li class="menu-item {{ request()->routeIs('staff.'.$page) ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.'.$page, ['lang' => $locale]) }}" title="{{ __($page === 'home' ? 'staff.home' : 'owner.sessions') }}" @if(request()->routeIs('staff.'.$page)) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-{{ $icon }}" aria-hidden="true"></i><div>{{ __($page === 'home' ? 'staff.home' : 'owner.sessions') }}</div></a></li>
        @endforeach
        @if($announcementsLink)
            <li class="menu-item {{ request()->routeIs('staff.announcements.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.announcements.index', ['lang' => $locale]) }}" title="{{ __('announcements.menu') }}" @if(request()->routeIs('staff.announcements.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-speakerphone" aria-hidden="true"></i><div>{{ __('announcements.menu') }}</div>@include('notifications._nav-attention', ['attention' => 'announcements'])</a></li>
        @endif
        @if($complaintsHrLink)
            @php($complaintsHrActive = request()->routeIs('staff.complaints.hr.*'))
            <li class="menu-item {{ $complaintsHrActive ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.complaints.hr.index', ['lang' => $locale]) }}" title="{{ __('complaints.menu_hr') }}" @if($complaintsHrActive) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-users" aria-hidden="true"></i><div>{{ __('complaints.menu_hr') }}</div></a></li>
        @endif
        @if($complaintsLink)
            @php($complaintsActive = request()->routeIs('staff.complaints.*') && ! request()->routeIs('staff.complaints.hr.*'))
            <li class="menu-item {{ $complaintsActive ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.complaints.index', ['lang' => $locale]) }}" title="{{ __('complaints.menu') }}" @if($complaintsActive) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-messages" aria-hidden="true"></i><div>{{ __('complaints.menu') }}</div></a></li>
        @endif
        @if($departmentFilesLink)
            <li class="menu-item {{ request()->routeIs('staff.department-files.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.department-files.index', ['lang' => $locale]) }}" title="{{ __('department_files.menu') }}" @if(request()->routeIs('staff.department-files.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-folder" aria-hidden="true"></i><div>{{ __('department_files.menu') }}</div></a></li>
        @endif
        @if($visaCatalogLink)
            <li class="menu-item {{ request()->routeIs('staff.visa-catalog.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.visa-catalog.index', ['kind' => 'country', 'lang' => $locale]) }}" title="{{ __('visa_catalog.catalog_title') }}" @if(request()->routeIs('staff.visa-catalog.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-e-passport" aria-hidden="true"></i><div>{{ __('visa_catalog.catalog_title') }}</div></a></li>
        @endif
        @if($visaCatalogLink)
            {{-- Presentation only: HeadVisaReviews independently rejects every role except the active VISA head. --}}
            <li class="menu-item {{ request()->routeIs('staff.visa-reviews.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.visa-reviews.index', ['lang' => $locale]) }}" title="{{ __('visa_review_ui.menu') }}" @if(request()->routeIs('staff.visa-reviews.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-list-check" aria-hidden="true"></i><div>{{ __('visa_review_ui.menu') }}</div></a></li>
            {{-- Presentation only: VisaChangeReviews independently rejects every role except the active VISA head. --}}
            <li class="menu-item {{ request()->routeIs('staff.visa-changes.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.visa-changes.index', ['lang' => $locale]) }}" title="{{ __('visa_change_ui.menu') }}" @if(request()->routeIs('staff.visa-changes.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-history" aria-hidden="true"></i><div>{{ __('visa_change_ui.menu') }}</div></a></li>
            {{-- Presentation only: FinanceRouteAccess independently rejects every role except the active head. --}}
            <li class="menu-item {{ request()->routeIs('staff.finance-recipients.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.finance-recipients.index', ['lang' => $locale]) }}" title="{{ __('finance_recipients.menu') }}" @if(request()->routeIs('staff.finance-recipients.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-mail" aria-hidden="true"></i><div>{{ __('finance_recipients.menu') }}</div></a></li>
            {{-- Presentation only: FinanceDeliveryReads independently rejects every role except the active head. --}}
            <li class="menu-item {{ request()->routeIs('staff.finance-delivery.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.finance-delivery.index', ['lang' => $locale]) }}" title="{{ __('finance_delivery.menu') }}" @if(request()->routeIs('staff.finance-delivery.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-list-check" aria-hidden="true"></i><div>{{ __('finance_delivery.menu') }}</div>@include('notifications._nav-attention', ['attention' => 'finance'])</a></li>
            {{-- Presentation only: VisaFinanceReport independently rejects every role except the active VISA head. --}}
            <li class="menu-item {{ request()->routeIs('staff.visa-finance-report.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.visa-finance-report.index', ['lang' => $locale]) }}" title="{{ __('visa_finance_report.menu') }}" @if(request()->routeIs('staff.visa-finance-report.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-chart-bar" aria-hidden="true"></i><div>{{ __('visa_finance_report.menu') }}</div></a></li>
        @endif
        @if($ticketLink)
            @php($ticketsActive = request()->routeIs('staff.reservation-tickets.*') && ! request()->routeIs('staff.reservation-tickets.corrections'))
            <li class="menu-item {{ $ticketsActive ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.reservation-tickets.index', ['lang' => $locale]) }}" title="{{ __('reservation_ticket_ui.menu') }}" @if($ticketsActive) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-plane" aria-hidden="true"></i><div>{{ __('reservation_ticket_ui.menu') }}</div></a></li>
            @if($role === 'department_head')
                {{-- Presentation only: TicketRequests::correctionList and correctable independently allow only the active RESERVATIONS head. --}}
                <li class="menu-item {{ request()->routeIs('staff.reservation-tickets.corrections') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.reservation-tickets.corrections', ['lang' => $locale]) }}" title="{{ __('reservation_ticket_ui.corrections_menu') }}" @if(request()->routeIs('staff.reservation-tickets.corrections')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-settings" aria-hidden="true"></i><div>{{ __('reservation_ticket_ui.corrections_menu') }}</div></a></li>
            @endif
            {{-- Presentation only: GroundRequests and GroundCreation independently re-check the active RESERVATIONS role. --}}
            <li class="menu-item {{ request()->routeIs('staff.reservation-ground.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.reservation-ground.index', ['lang' => $locale]) }}" title="{{ __('reservation_ground_ui.menu') }}" @if(request()->routeIs('staff.reservation-ground.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-bus" aria-hidden="true"></i><div>{{ __('reservation_ground_ui.menu') }}</div></a></li>
            @if($role === 'department_head')
                {{-- Presentation only: ReservationReport independently allows only the active RESERVATIONS head. --}}
                <li class="menu-item {{ request()->routeIs('staff.reservation-report.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.reservation-report.index', ['lang' => $locale]) }}" title="{{ __('reservation_report.menu') }}" @if(request()->routeIs('staff.reservation-report.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-chart-bar" aria-hidden="true"></i><div>{{ __('reservation_report.menu') }}</div></a></li>
                <li class="menu-item {{ request()->routeIs('staff.finance-recipients.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.finance-recipients.index', ['lang' => $locale]) }}"><i class="menu-icon icon-base ti tabler-mail" aria-hidden="true"></i><div>{{ __('finance_recipients.menu') }}</div></a></li>
                <li class="menu-item {{ request()->routeIs('staff.finance-delivery.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.finance-delivery.index', ['lang' => $locale]) }}"><i class="menu-icon icon-base ti tabler-list-check" aria-hidden="true"></i><div>{{ __('finance_delivery.menu') }}</div>@include('notifications._nav-attention', ['attention' => 'finance'])</a></li>
                <li class="menu-item {{ request()->routeIs('staff.reservation-suppliers.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.reservation-suppliers.index', ['lang' => $locale]) }}" title="{{ __('reservation_ticket_ui.suppliers_menu') }}" @if(request()->routeIs('staff.reservation-suppliers.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-sitemap" aria-hidden="true"></i><div>{{ __('reservation_ticket_ui.suppliers_menu') }}</div></a></li>
            @endif
        @endif
        @if($argoLink)
            <li class="menu-header small" data-argo-nav><span class="menu-header-text">{{ __('argo.section') }}</span></li>
            @php($argoTicketsActive = request()->routeIs('staff.argo.*') && ! request()->routeIs('staff.argo.settings'))
            <li class="menu-item {{ $argoTicketsActive ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.argo.index', ['lang' => $locale]) }}" title="{{ __('argo.menu') }}" @if($argoTicketsActive) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-alert-triangle" aria-hidden="true"></i><div>{{ __('argo.menu') }}</div></a></li>
            <li class="menu-item {{ request()->routeIs('staff.argo.settings') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.argo.settings', ['lang' => $locale]) }}" title="{{ __('argo.settings_menu') }}" @if(request()->routeIs('staff.argo.settings')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-settings" aria-hidden="true"></i><div>{{ __('argo.settings_menu') }}</div></a></li>
        @endif
        @if($financeLink)
            <li class="menu-header small"><span class="menu-header-text">{{ __('finance_inbox.section') }}</span></li>
            {{-- Presentation only: FinanceDailyReports independently re-checks the Finance account on every read and start. --}}
            <li class="menu-item {{ request()->routeIs('staff.finance-daily-report.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.finance-daily-report.index', ['lang' => $locale]) }}" title="{{ __('finance_daily.menu') }}" @if(request()->routeIs('staff.finance-daily-report.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-table" aria-hidden="true"></i><div>{{ __('finance_daily.menu') }}</div></a></li>
            @foreach(['index' => ['mail', 'menu', null], 'visa' => ['e-passport', 'menu_visa', 'visa'], 'tickets' => ['plane', 'menu_tickets', 'tickets']] as $page => [$icon, $label, $count])
                @php($financeActive = request()->routeIs('staff.finance-inbox.'.$page))
                <li class="menu-item {{ $financeActive ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.finance-inbox.'.$page, ['lang' => $locale]) }}" title="{{ __('finance_inbox.'.$label) }}" @if($financeActive) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-{{ $icon }}" aria-hidden="true"></i><div>{{ __('finance_inbox.'.$label) }}</div>@if($count !== null && ($financeUnread[$count] ?? 0) > 0)<span class="badge bg-label-primary ms-auto">{{ $financeUnread[$count] }}</span>@endif</a></li>
            @endforeach
            {{-- Presentation only: FinanceReports independently re-checks the Finance account on every read, upload and download. --}}
            <li class="menu-item {{ request()->routeIs('staff.finance-reports.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.finance-reports.index', ['lang' => $locale]) }}" title="{{ __('finance_reports.menu') }}" @if(request()->routeIs('staff.finance-reports.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-chart-bar" aria-hidden="true"></i><div>{{ __('finance_reports.menu') }}</div></a></li>
        @endif
        @if($visaRequestsLink)
            <li class="menu-item {{ request()->routeIs('staff.visa-requests.*') ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.visa-requests.index', ['lang' => $locale]) }}" title="{{ __('visa_request_ui.menu') }}" @if(request()->routeIs('staff.visa-requests.*')) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-e-passport" aria-hidden="true"></i><div>{{ __('visa_request_ui.menu') }}</div>@include('notifications._nav-attention', ['attention' => 'visa_returned'])</a></li>
        @endif
    </ul>
@endsection
