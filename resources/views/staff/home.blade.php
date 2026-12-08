@extends('staff.layout')
@php
    $visaActive = ($department->code ?? null) === 'VISA' && $department->status === 'active';
    // Active RESERVATIONS staff reach their lists from the sidebar; home keeps one New ticket action and the summary below.
    $reservationsActive = in_array($role, \App\Reservations\TicketCreatorAccess::ROLES, true) && ($department->code ?? null) === 'RESERVATIONS' && $department->status === 'active';
    $help = match (true) {
        $role === 'employee' && $visaActive => 'visa_request_ui.staff_ready_help',
        $role === 'department_head' && $visaActive => 'visa_workspace.head_ready_help',
        $department->status === 'active' => 'staff.ready_help',
        default => 'staff.waiting_help',
    };
    // Active VISA staff reach every list from the sidebar too; home keeps one role action, the help behind a toggle and the queues below.
    $visaStaff = $visaActive && in_array($role, ['employee', 'department_head'], true);
    $listRoute = $role === 'employee' ? 'staff.visa-requests.index' : 'staff.visa-reviews.index';
    // Links from a count open the matching list: the head's list in its all-requests view, filtered to that stage.
    $stageUrl = fn (string $stage): string => route($listRoute, ['lang' => $locale, ...($role === 'employee' ? [] : ['view' => 'all']), 'stage' => $stage]);
    $date = fn (?string $value): string => substr((string) $value, 0, 16);
@endphp
@section('content')
@if(($dailyReport ?? null) !== null)
    @include('department-reports._home-entry')
@endif
@if(($financeAttention ?? null) !== null)
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="status" data-finance-attention-summary>
        <i class="ti tabler-alert-circle" aria-hidden="true"></i>
        @if($financeAttention === 'unavailable')
            <span>{{ __('finance_alerts.home_unavailable') }}</span>
        @else
            <span>{{ __('finance_alerts.home_pending', ['count' => $financeAttention]) }}</span>
        @endif
        <a class="alert-link" href="{{ route('staff.notifications.index', ['lang' => $locale, 'type' => 'finance_failure', 'status' => 'open']) }}">{{ __('finance_alerts.home_open') }}</a>
    </div>
@endif
@if(($hrToday ?? null) !== null)
    {{-- HR-WORKSPACE: the active HR account's home starts with today's attendance; no welcome panel. --}}
    @include('attendance.summaries._hr-home')
@elseif(($financeDaily ?? null) !== null)
    {{-- FIN-DAILY-REPORT: the active Finance account's home starts with today's comprehensive report; no general ready notice. --}}
    @include('finance.daily-report._home')
@elseif($visaStaff)
<div class="page-heading visa-home-heading">
    <div><h1>{{ __('staff.welcome', ['name' => \App\Identity\AccountName::display($user->display_name_ar, $user->display_name_en, $locale)]) }}</h1><p>{{ __('staff.role') }}: {{ __('staff.'.$role) }} · {{ $locale === 'ar' ? $department->name_ar : $department->name_en }}</p></div>
    @if($role === 'employee')
        <a class="btn btn-primary" href="{{ route('staff.visa-requests.create', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('visa_request_ui.new_request') }}</a>
    @else
        <a class="btn btn-primary" href="{{ route('staff.visa-reviews.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('visa_review_ui.menu') }}</a>
    @endif
</div>
<details class="visa-home-help card mb-6">
    <summary class="card-body py-3">{{ __('visa_workspace.home_help_toggle') }}</summary>
    <p class="card-body pt-0 mb-0 text-body-secondary small">{{ __($help) }}</p>
</details>
@else
<div class="page-heading"><div><h1>{{ __('staff.welcome', ['name' => \App\Identity\AccountName::display($user->display_name_ar, $user->display_name_en, $locale)]) }}</h1><p>{{ __('staff.role') }}: {{ __('staff.'.$role) }}</p></div></div>
<section class="card mb-6">
    <div class="card-header"><h2 class="mb-0">{{ $locale === 'ar' ? $department->name_ar : $department->name_en }}</h2></div>
    <div class="card-body">
        @if($reservationsActive)
        <div class="visa-request-actions">
            <a class="btn btn-primary" href="{{ route('staff.reservation-tickets.create', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ticket_ui.new_ticket') }}</a>
        </div>
        @else
        <div class="alert {{ $department->status === 'active' ? 'alert-info' : 'alert-warning' }}" role="status"><h3>{{ __($department->status === 'active' ? 'staff.ready_title' : 'staff.waiting_title') }}</h3><p class="mb-0">{{ __($help) }}</p></div>
        <div class="visa-request-actions">
            <a class="btn btn-primary" href="{{ route('staff.sessions', ['lang' => $locale]) }}"><i class="ti tabler-devices" aria-hidden="true"></i>{{ __('owner.sessions') }}</a>
        </div>
        @endif
    </div>
</section>
@endif
@php
    $visaSummary ??= null;
    // Computed by NotificationCenter in the controller: an int, 'unavailable', or null when there is nothing to show.
    $reminderSummary ??= null;
@endphp
@if($reminderSummary !== null)
    <section class="card mb-6" aria-labelledby="reminder-summary-title" data-reminder-summary>
        <div class="card-body d-flex flex-wrap align-items-center gap-3">
            <h2 id="reminder-summary-title" class="h6 mb-0"><i class="ti tabler-bell" aria-hidden="true"></i> {{ __('notifications.home_title') }}</h2>
            <p class="mb-0 {{ $reminderSummary === 'unavailable' ? 'text-warning-emphasis' : 'text-body-secondary' }}" role="status">{{ $reminderSummary === 'unavailable' ? __('notifications.home_unavailable') : ($reminderSummary > 0 ? __('notifications.home_pending', ['count' => $reminderSummary]) : __('notifications.home_none')) }}</p>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.notifications.index', ['lang' => $locale] + (is_int($reminderSummary) && $reminderSummary > 0 ? ['type' => 'ground_trip', 'status' => 'open'] : [])) }}">{{ __('notifications.home_open') }}</a>
        </div>
    </section>
@endif
@php
    // Computed by EmployeeComplaints in the controller: a count, 'unavailable', or null outside the active HR account.
    $complaintsWaiting ??= null;
@endphp
@if($complaintsWaiting !== null)
    <section class="card mb-6" aria-labelledby="complaints-summary-title" data-complaints-summary>
        <div class="card-body d-flex flex-wrap align-items-center gap-3">
            <h2 id="complaints-summary-title" class="h6 mb-0"><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('complaints.home_title') }}</h2>
            <p class="mb-0 {{ $complaintsWaiting === 'unavailable' ? 'text-warning-emphasis' : 'text-body-secondary' }}" role="status">{{ $complaintsWaiting === 'unavailable' ? __('complaints.home_unavailable') : trans_choice('complaints.home_waiting', $complaintsWaiting, ['count' => $complaintsWaiting]) }}</p>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.complaints.hr.index', ['lang' => $locale] + (is_int($complaintsWaiting) && $complaintsWaiting > 0 ? ['status' => 'submitted'] : [])) }}">{{ __('complaints.home_open') }}</a>
        </div>
    </section>
@endif
@php
    // HR-WORKSPACE: the submitter's own complaints waiting for their clarification; null when none.
    $complaintsAwaitingMe ??= null;
@endphp
@if($complaintsAwaitingMe !== null)
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="status" data-complaints-awaiting-me>
        <i class="ti tabler-alert-circle" aria-hidden="true"></i>
        <span>{{ trans_choice('complaints.home_awaiting_me', $complaintsAwaitingMe, ['count' => $complaintsAwaitingMe]) }}</span>
        <a class="alert-link" href="{{ route('staff.complaints.index', ['lang' => $locale]) }}">{{ __('complaints.home_awaiting_open') }}</a>
    </div>
@endif
@php
    // Computed by FinanceInbox in the controller: unread counts, 'unavailable', or null outside active FINANCE staff.
    $financeInbox ??= null;
@endphp
@if($financeInbox !== null)
    <section class="card mb-6" aria-labelledby="finance-inbox-summary-title" data-finance-inbox-summary>
        <div class="card-body d-flex flex-wrap align-items-center gap-3">
            <h2 id="finance-inbox-summary-title" class="h6 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_inbox.home_title') }}</h2>
            <p class="mb-0 {{ $financeInbox === 'unavailable' ? 'text-warning-emphasis' : 'text-body-secondary' }}" role="status">{{ $financeInbox === 'unavailable' ? __('finance_inbox.home_unavailable') : __('finance_inbox.home_unread', $financeInbox) }}</p>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.finance-inbox.index', ['lang' => $locale] + (is_array($financeInbox) && array_sum($financeInbox) > 0 ? ['unread' => '1'] : [])) }}">{{ __('finance_inbox.home_open') }}</a>
        </div>
        @if(($financeRecent ?? []) !== [])
            {{-- FIN-DAILY-REPORT: the newest unread entries through the inbox's own scoped list; each opens its read-only detail. --}}
            <div class="card-body pt-0" data-finance-inbox-recent>
                <h3 class="h6 mb-2">{{ __('finance_daily.inbox_recent_title') }}</h3>
                <ul class="list-unstyled mb-0">
                    @foreach($financeRecent as $entry)
                        @php
                            $entryModule = $entry->air_ticket_id !== null ? 'tickets' : 'visa';
                        @endphp
                        <li class="d-flex flex-wrap align-items-center gap-2 {{ $loop->last ? '' : 'mb-2' }}">
                            <i class="ti tabler-{{ $entryModule === 'visa' ? 'e-passport' : 'plane' }}" aria-hidden="true"></i>
                            <a href="{{ route('staff.finance-inbox.show', ['id' => $entry->id, 'lang' => $locale]) }}"><bdi dir="ltr" class="visa-request-pid">{{ $entry->public_id }}</bdi></a>
                            <span class="small text-body-secondary">{{ __('finance_inbox.events.'.$entryModule.'.'.$entry->event_type) }}</span>
                            <bdi class="small">{{ $entry->customer_name ?? '—' }}</bdi>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>
@endif
@php
    // Computed by ReservationWorkspace in the controller: counts, 'unavailable', or null outside active RESERVATIONS staff.
    $reservationSummary ??= null;
@endphp
@if($reservationSummary === 'unavailable')
    <div class="alert alert-warning" role="status" data-reservation-summary="unavailable">{{ __('reservation_workspace.unavailable') }}</div>
@elseif(is_array($reservationSummary))
    <link rel="stylesheet" href="{{ asset('css/visa-request.css').'?v='.substr(hash_file('sha256', public_path('css/visa-request.css')), 0, 12) }}">
    @php
        // Plain counts only: the lists have no filter for these groups, so each card links to its whole (same-scope) list.
        // Upcoming counts are a subset, so a group is empty when its record counts are zero.
        $reservationCards = [
            ['tickets', 'tickets_title', ['ordinary' => 'ordinary', 'refunds' => 'refunds', 'upcoming' => 'upcoming'], route('staff.reservation-tickets.index', ['lang' => $locale]), 'show_tickets', 'tickets_empty',
                $reservationSummary['tickets']['ordinary'] + $reservationSummary['tickets']['refunds'] === 0],
            ['ground', 'ground_title', ['orders' => 'orders', 'upcoming' => 'ground_upcoming'], route('staff.reservation-ground.index', ['lang' => $locale]), 'show_ground', 'ground_empty',
                $reservationSummary['ground']['orders'] === 0],
            ['finance', 'finance_title', ['waiting' => 'finance.waiting', 'sent' => 'finance.sent', 'failed' => 'finance.failed'], $role === 'department_head' ? route('staff.finance-delivery.index', ['lang' => $locale]) : null, 'show_finance', 'finance_empty',
                array_sum($reservationSummary['finance']) === 0],
        ];
    @endphp
    <section class="card mb-6" aria-labelledby="reservation-counts-title" data-reservation-summary>
        <div class="card-header"><h2 id="reservation-counts-title" class="h5 mb-1">{{ __($role === 'employee' ? 'reservation_workspace.counts_title' : 'reservation_workspace.head_counts_title') }}</h2><p class="text-body-secondary small mb-0">{{ __('reservation_workspace.counts_help') }}</p></div>
        <div class="card-body">
            @foreach($reservationCards as [$group, $title, $counts, $url, $open, $empty, $isEmpty])
                <div class="{{ $loop->last ? '' : 'mb-4' }}">
                    <h3 id="reservation-{{ $group }}-title" class="h6 mb-2">{{ __('reservation_workspace.'.$title) }}</h3>
                    @if($group === 'finance')<p class="text-body-secondary small mb-2">{{ __('reservation_workspace.finance_help') }}</p>@endif
                    <ul class="visa-workspace-counts list-unstyled mb-2" aria-labelledby="reservation-{{ $group }}-title">
                        @foreach($counts as $key => $label)
                            <li><span class="visa-workspace-count"><span class="visa-workspace-number" data-reservation-count="{{ $group }}.{{ $key }}">{{ $reservationSummary[$group][$key] }}</span><span>{{ __('reservation_workspace.'.$label) }}</span></span></li>
                        @endforeach
                    </ul>
                    @if($isEmpty)
                        <p class="small text-body-secondary mb-2" role="status">{{ __('reservation_workspace.'.$empty) }}</p>
                    @endif
                    @if($url !== null)<a class="btn btn-sm btn-outline-primary" href="{{ $url }}">{{ __('reservation_workspace.'.$open) }}</a>@endif
                </div>
            @endforeach
        </div>
    </section>
@endif
@if($visaSummary === 'unavailable')
    <div class="alert alert-warning" role="status">{{ __('visa_workspace.unavailable') }}</div>
@elseif(is_array($visaSummary))
    <link rel="stylesheet" href="{{ asset('css/visa-request.css').'?v='.substr(hash_file('sha256', public_path('css/visa-request.css')), 0, 12) }}">
    @php
        // S14-C2: the five StaffController stages in request order, grouped by who acts next; every stage keeps its own count and list link.
        $flow = ['intake' => ['new'], 'employee' => ['awaiting_employee'], 'decision' => ['awaiting_head', 'change_request'], 'finance' => ['approved']];
        $turn = $role === 'employee' ? 'employee' : 'decision';
        $toCorrect = $visaSummary['counts']['awaiting_employee'];
    @endphp
    <div class="visa-home">
    @if($role === 'employee')
        <section class="card mb-6 visa-home-next {{ $toCorrect > 0 ? 'is-attention' : '' }}" aria-labelledby="visa-next-title" data-visa-next="{{ $toCorrect > 0 ? 'correct' : 'clear' }}">
            <div class="card-body">
                <span class="visa-home-next-icon" aria-hidden="true"><i class="ti {{ $toCorrect > 0 ? 'tabler-alert-circle' : 'tabler-circle-check' }}"></i></span>
                <div class="visa-home-next-text">
                    <p class="visa-home-eyebrow">{{ __('visa_workspace.next_title') }}</p>
                    <h2 id="visa-next-title" class="h5 mb-1">{{ __($toCorrect > 0 ? 'visa_workspace.next_correct_title' : 'visa_workspace.next_clear_title') }}</h2>
                    <p class="mb-0 text-body-secondary small">{{ $toCorrect > 0 ? __('visa_workspace.next_correct_help', ['count' => $toCorrect]) : __('visa_workspace.next_clear_help') }}</p>
                </div>
                @if($toCorrect > 0)<a class="btn btn-primary" href="#visa-queue-returned"><i class="ti tabler-chevron-down" aria-hidden="true"></i>{{ __('visa_workspace.next_correct_action') }}</a>@endif
            </div>
        </section>
    @endif
    <section class="card mb-6" aria-labelledby="visa-counts-title">
        <div class="card-header"><h2 id="visa-counts-title" class="h5 mb-1">{{ __($role === 'employee' ? 'visa_workspace.counts_title' : 'visa_workspace.head_counts_title') }}</h2><p class="text-body-secondary small mb-0">{{ __('visa_workspace.counts_help') }}</p></div>
        <div class="card-body">
            <ol class="visa-home-flow">
                @foreach($flow as $group => $stages)
                    @php $active = $group === $turn && array_sum(array_map(fn (string $stage): int => $visaSummary['counts'][$stage], $stages)) > 0; @endphp
                    <li class="visa-home-step {{ $active ? 'is-attention' : '' }}" data-visa-step="{{ $group }}">
                        <div class="visa-home-step-head">
                            <h3 id="visa-step-{{ $group }}" class="visa-home-step-title">{{ __('visa_workspace.flow.'.($role === 'employee' ? 'employee' : 'head').'.'.$group) }}</h3>
                            @if($active)<span class="visa-home-turn">{{ __('visa_workspace.your_turn') }}</span>@endif
                        </div>
                        <ul class="visa-home-stages" aria-labelledby="visa-step-{{ $group }}">
                            @foreach($stages as $stage)
                                <li><a class="visa-home-stage {{ $visaSummary['counts'][$stage] === 0 ? 'is-empty' : '' }}" href="{{ $stageUrl($stage) }}"><span class="visa-workspace-number" data-stage-count="{{ $stage }}">{{ $visaSummary['counts'][$stage] }}</span><span class="visa-home-stage-label">{{ __('visa_workspace.stage_options.'.$stage) }}</span>
                                    @if($stage === 'new' && isset($visaSummary['new_ready']))<span class="visa-home-stage-note">{{ __('visa_workspace.new_ready', ['count' => $visaSummary['new_ready']]) }}</span>@endif</a></li>
                            @endforeach
                        </ul>
                        @if($group === 'finance' && $role !== 'employee')<p class="visa-home-step-help">{{ __('visa_workspace.flow_finance_help') }}</p>@endif
                    </li>
                @endforeach
            </ol>
        </div>
    </section>
    @php
        $queues = $role === 'employee'
            ? [['returned', 'employee_returned', 'awaiting_employee'], ['awaiting_head', 'employee_waiting', 'awaiting_head']]
            : [['awaiting_head', 'head_waiting', 'awaiting_head']];
    @endphp
    <div class="visa-workspace-queues visa-home-grid">
    @foreach($queues as [$key, $text, $stage])
        <section class="card mb-6" aria-labelledby="visa-queue-{{ $key }}" data-visa-queue="{{ $key }}">
            <div class="card-header visa-request-toolbar"><div><h2 id="visa-queue-{{ $key }}" class="h5 mb-0">{{ __('visa_workspace.'.$text.'_title') }} <span class="badge bg-label-primary">{{ $visaSummary['counts'][$stage] }}</span></h2>
                @if($visaSummary['counts'][$stage] > count($visaSummary[$key]) && $visaSummary[$key] !== [])<p class="small text-body-secondary mb-0 mt-1">{{ __('visa_workspace.shown_latest', ['shown' => count($visaSummary[$key]), 'total' => $visaSummary['counts'][$stage]]) }}</p>@endif</div>
                @if($visaSummary['counts'][$stage] > 0)<a class="btn btn-sm btn-outline-primary" href="{{ $stageUrl($stage) }}">{{ __('visa_workspace.show_list') }}</a>@endif</div>
            <div class="card-body">
                @if($visaSummary[$key] === [])
                    <p class="mb-0 text-body-secondary" role="status">{{ __('visa_workspace.'.$text.'_empty') }}</p>
                @else
                    <ul class="list-unstyled mb-0 visa-workspace-rows">
                        @foreach($visaSummary[$key] as $row)
                            <li class="visa-home-row">
                                <div class="visa-home-row-main">
                                    <div><bdi class="fw-medium visa-request-pid" dir="ltr">{{ $row->public_id }}</bdi> <span dir="auto">{{ $row->customer_name }}</span>
                                        @if($role !== 'employee')<span class="small text-body-secondary" dir="auto">— {{ \App\Identity\AccountName::display($row->creator_name_ar, $row->creator_name_en, $locale) ?: __('visa_request_ui.unknown_actor') }}</span>@endif</div>
                                    <div class="visa-request-badges">@include('visa.requests._stage', ['row' => $row, 'claims' => $role !== 'employee'])</div>
                                    @if($stage === 'awaiting_employee')
                                        <p class="small mb-0"><span class="fw-medium">{{ __('visa_workspace.reason') }}:</span> <span dir="auto" class="visa-request-reason">{{ $row->return_reason }}</span></p>
                                        <p class="small text-body-secondary mb-0" dir="auto">{{ __('visa_workspace.returned_at', ['date' => $date($row->returned_at)]) }}</p>
                                    @else
                                        <p class="small text-body-secondary mb-0" dir="auto">{{ __('visa_workspace.resubmitted_at', ['date' => $date($row->resubmitted_at)]) }}</p>
                                    @endif
                                </div>
                                <div class="visa-request-actions visa-home-row-actions">
                                    @if($role === 'employee')
                                        @if($stage === 'awaiting_employee')<a class="btn btn-sm btn-primary" href="{{ route('staff.visa-requests.correction', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __('visa_workspace.correct') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a>@endif
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-requests.show', ['publicId' => $row->public_id, 'lang' => $locale]) }}">{{ __('visa_request_ui.view') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a>
                                    @else
                                        @php
                                            $decide = $row->files_ready !== null && ! ($row->claimed_at !== null && (int) $row->claimed_by_me !== 1);
                                        @endphp
                                        <a class="btn btn-sm {{ $decide ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('staff.visa-reviews.show', ['publicId' => $row->public_id, 'lang' => $locale]) }}">{{ __($decide ? 'visa_workspace.decide' : 'visa_workspace.open') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    @endforeach
    @if($role !== 'employee')
        @php
            // Needs attention first, then queued, then accepted by the mail server; any other source group keeps its place at the end.
            $notices = array_replace(array_intersect_key(['attention' => 0, 'pending' => 0, 'delivered' => 0, 'superseded' => 0], $visaSummary['notices']), $visaSummary['notices']);
        @endphp
        <section class="card mb-6" aria-labelledby="visa-notices-title" data-visa-notices>
            <div class="card-header"><h2 id="visa-notices-title" class="h5 mb-1">{{ __('visa_workspace.notices_title') }}</h2><p class="text-body-secondary small mb-0">{{ __('visa_workspace.notices_help') }}</p></div>
            <div class="card-body">
                <ul class="visa-workspace-counts visa-home-notices list-unstyled mb-3">
                    @foreach($notices as $group => $count)<li><span class="visa-workspace-count visa-home-notice-{{ $group }} {{ $count === 0 ? 'is-empty' : '' }}"><span class="visa-workspace-number" data-notice-count="{{ $group }}">{{ $count }}</span><span>{{ __('visa_workspace.notices.'.$group) }}</span></span></li>@endforeach
                </ul>
                <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.finance-delivery.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('finance_delivery.menu') }}</a>
            </div>
        </section>
    @endif
    </div>
    </div>
@endif
@if(($dashboard ?? null) !== null)
    @include('dashboards._executive', ['reader' => 'head', 'action' => route('staff.home'), 'links' => $department->code === 'VISA'
        ? ['visa' => route('staff.visa-reviews.index', ['lang' => $locale, 'view' => 'all']), 'finance' => route('staff.finance-delivery.index', ['lang' => $locale])]
        : ['tickets' => route('staff.reservation-tickets.index', ['lang' => $locale]), 'ground' => route('staff.reservation-ground.index', ['lang' => $locale]),
            'finance' => route('staff.finance-delivery.index', ['lang' => $locale])]])
@endif
@endsection
