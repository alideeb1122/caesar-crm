@extends('owner.layout')
@section('content')
    <nav aria-label="{{ __('owner_workspace.breadcrumbs') }}" class="mb-4"><a href="{{ $overviewUrl }}">{{ __('owner_preview.overview') }}</a> / {{ __('owner_preview.'.$current) }}</nav>
    <div class="page-heading"><div><h1>{{ __('owner_preview.'.$current) }}</h1><p>{{ __('owner_workspace.'.$current.'_description') }}</p></div></div>
    @if($current === 'settings')
    <section class="card"><div class="card-body">
        <h2 class="h5">{{ __('report_recipients.title') }}</h2>
        <p>{{ __('report_recipients.help') }}</p>
        <a class="btn btn-primary" href="{{ route('owner.report-recipients.index', ['lang' => $locale]) }}"><i class="ti tabler-mail" aria-hidden="true"></i>{{ __('report_recipients.manage') }}</a>
    </div></section>
    @elseif($current === 'reports')
    <div class="row g-4" data-owner-reports>
        @foreach([
            [route('owner.visa-finance-report.index', ['lang' => $locale]), 'e-passport', 'visa_finance_report.menu', 'owner_workspace.report_visa_help'],
            [route('owner.reservation-report.index', ['lang' => $locale]), 'plane', 'reservation_report.menu', 'owner_workspace.report_reservations_help'],
            [route('owner.attendance.report', ['lang' => $locale]), 'calendar-stats', 'owner_workspace.report_attendance_daily', 'owner_workspace.report_attendance_daily_help'],
            [route('owner.attendance.month', ['lang' => $locale]), 'calendar-month', 'owner_workspace.report_attendance_monthly', 'owner_workspace.report_attendance_monthly_help'],
        ] as [$url, $icon, $title, $help])
            <div class="col-12 col-md-6">
                <section class="card h-100"><div class="card-body d-flex flex-column align-items-start gap-3">
                    <span class="avatar bg-label-primary rounded"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i></span>
                    <div><h2 class="h5 mb-2">{{ __($title) }}</h2><p class="text-body-secondary mb-0">{{ __($help) }}</p></div>
                    <a class="btn btn-outline-primary mt-auto" href="{{ $url }}">{{ __('owner_workspace.open_report') }}<i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'left' : 'right' }} ms-2" aria-hidden="true"></i></a>
                </div></section>
            </div>
        @endforeach
    </div>
    @elseif(in_array($current, ['reservations', 'transport'], true))
    @if($current === 'reservations')
    {{-- S-06-O1: only the air ticket list with its exceptional correction is connected; the Owner never creates tickets. --}}
    <section class="card mb-6"><div class="card-body">
        <h2 class="h5">{{ __('reservation_ticket_ui.list_title') }}</h2>
        <p>{{ __('reservation_ticket_ui.list_help_owner') }}</p>
        <a class="btn btn-primary" href="{{ route('owner.reservation-tickets.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('reservation_ticket_ui.owner_open_list') }}</a>
    </div></section>
    @endif
    {{-- S-07-U1: ground transport orders are read-only for the Owner, reachable from reservations and from the transport area. --}}
    <section class="card"><div class="card-body">
        <h2 class="h5">{{ __('reservation_ground_ui.list_title') }}</h2>
        <p>{{ __('reservation_ground_ui.list_help_owner') }}</p>
        <a class="btn btn-primary" href="{{ route('owner.reservation-ground.index', ['lang' => $locale]) }}"><i class="ti tabler-bus" aria-hidden="true"></i>{{ __('reservation_ground_ui.owner_open_list') }}</a>
    </div></section>
    @else
    <section class="card"><div class="card-body unavailable-panel">
        <span class="avatar bg-label-primary rounded mb-4"><i class="ti tabler-plug-connected" aria-hidden="true"></i></span>
        <h2>{{ __('owner_workspace.connection_title') }}</h2>
        <p>{{ __('owner_workspace.unconnected') }}</p><p class="text-body-secondary mb-0">{{ __('owner_workspace.no_actions') }}</p>
    </div></section>
    @endif
@endsection
