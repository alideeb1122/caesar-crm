@extends($shellLayout ?? 'staff.layout')
@php
    // The Owner's routes (S-06-O1) render this list in the Owner shell with the Owner route names and no create action.
    $ticketRoutes ??= 'staff.reservation-tickets.';
    // The head's "ticket corrections" entry renders the same list with a correction action per row and no create action.
    $corrections ??= false;
    $listRoute ??= $ticketRoutes.'index';
    $catalogTitle = __($corrections ? 'reservation_ticket_ui.corrections_menu' : 'reservation_ticket_ui.list_title');
    $denied ??= false;
    $damascus = fn (string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(\App\Reservations\TicketInput::TIMEZONE))->format('Y-m-d H:i');
@endphp
@section('content')
@if($denied)
    <div class="page-heading"><div><h1>{{ __('reservation_ticket_ui.denied_title') }}</h1></div></div>
    <div class="alert alert-warning" role="alert">{{ __('reservation_ticket_ui.denied_help') }}</div>
@else
<link rel="stylesheet" href="{{ asset('css/reservation-ticket-form.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ticket-form.css')), 0, 12) }}">
<div class="page-heading ticket-heading">
    <div><h1>{{ $catalogTitle }}</h1><p>{{ __($corrections ? 'reservation_ticket_ui.corrections_help' : match ($role) { 'owner' => 'reservation_ticket_ui.list_help_owner', 'department_head' => 'reservation_ticket_ui.list_help_head', default => 'reservation_ticket_ui.list_help_employee' }) }}</p></div>
    @if($role !== 'owner' && ! $corrections)<a class="btn btn-primary" href="{{ route('staff.reservation-tickets.create', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ticket_ui.new_ticket') }}</a>@endif
</div>
<section class="card mb-6">
    <div class="card-body">
        <form class="ticket-filters" method="get" action="{{ route($listRoute) }}" role="search">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="ticket-filter-q">
                <label class="form-label" for="ticket-list-q">{{ __('reservation_ticket_ui.search_label') }}</label>
                <input type="search" class="form-control{{ $errors->has('q') ? ' is-invalid' : '' }}" id="ticket-list-q" name="q" value="{{ $q }}" maxlength="100" autocomplete="off"
                    @if($errors->has('q')) aria-invalid="true" aria-describedby="ticket-list-q-error" @endif>
                @if($errors->has('q'))<div class="invalid-feedback" id="ticket-list-q-error">{{ $errors->first('q') }}</div>@endif
            </div>
            <div>
                <label class="form-label" for="ticket-list-operation">{{ __('reservation_ticket_ui.operation_filter') }}</label>
                <select class="form-select" id="ticket-list-operation" name="operation">
                    <option value="">{{ __('reservation_ticket_ui.all_operations') }}</option>
                    @foreach(__('reservation_ticket.operations') as $value => $label)<option value="{{ $value }}" @selected($operation === $value)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="ticket-filter-actions">
                <button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('reservation_ticket_ui.apply') }}</button>
                @if($q !== null || $operation !== null)<a class="btn btn-outline-secondary" href="{{ route($listRoute, ['lang' => $locale]) }}">{{ __('reservation_ticket_ui.clear') }}</a>@endif
            </div>
        </form>
    </div>
</section>
<section class="card mb-6" aria-labelledby="ticket-list-title">
    <div class="card-body">
        <h2 class="visually-hidden" id="ticket-list-title">{{ __('reservation_ticket_ui.list_title') }}</h2>
        @if($items->isEmpty())
            <x-motion-scene :name="$q !== null || $operation !== null ? 'search' : 'empty'" />
            <p class="mb-0 text-body-secondary" role="status">{{ __($q !== null || $operation !== null ? 'reservation_ticket_ui.empty_search' : 'reservation_ticket_ui.empty') }}</p>
        @else
            <div class="table-responsive ticket-table-scroll" role="region" aria-label="{{ __('reservation_ticket_ui.list_title') }}" tabindex="0">
                <table class="table ticket-table">
                    <thead><tr>
                        <th scope="col">{{ __('reservation_ticket_ui.columns.public_id') }}</th>
                        <th scope="col">{{ __('reservation_ticket_ui.columns.operation') }}</th>
                        <th scope="col">{{ __('reservation_ticket_ui.columns.customer') }}</th>
                        <th scope="col">{{ __('reservation_ticket_ui.columns.passenger') }}</th>
                        <th scope="col">{{ __('reservation_ticket_ui.columns.pnr') }}</th>
                        <th scope="col">{{ __('reservation_ticket_ui.columns.flight') }}</th>
                        @if(in_array($role, ['department_head', 'owner'], true))<th scope="col">{{ __('reservation_ticket_ui.columns.created_by') }}</th>@endif
                        <th scope="col"><span class="visually-hidden">{{ __('reservation_ticket_ui.columns.actions') }}</span></th>
                    </tr></thead>
                    <tbody>
                        @foreach($items as $row)
                            <tr>
                                <td><span dir="ltr" class="ticket-ltr">{{ $row->public_id }}</span></td>
                                <td>{{ __('reservation_ticket.operations.'.$row->operation_type) }}</td>
                                <td><bdi dir="auto">{{ $row->customer_name ?? $row->agent_rep_name }}</bdi></td>
                                <td><bdi dir="auto">{{ $row->passenger_name }}</bdi></td>
                                <td><span dir="ltr" class="ticket-ltr">{{ $row->pnr }}</span>@if(($row->booking_reference ?? null) !== null)<span class="d-block small text-body-secondary">{{ __('reservation_ticket_ui.columns.booking_reference') }}: <span dir="ltr" class="ticket-ltr">{{ $row->booking_reference }}</span></span>@endif</td>
                                <td><span dir="ltr" class="ticket-ltr">{{ $damascus($row->flight_at_utc) }}</span></td>
                                @if(in_array($role, ['department_head', 'owner'], true))<td><bdi dir="auto">{{ \App\Identity\AccountName::display($row->creator_name_ar, $row->creator_name_en, $locale) ?: __('reservation_ticket_ui.none') }}</bdi></td>@endif
                                @if($corrections)
                                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route($ticketRoutes.'edit', ['publicId' => $row->public_id, 'lang' => $locale]) }}">{{ __('reservation_ticket_ui.correct_link') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a></td>
                                @else
                                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route($ticketRoutes.'show', ['publicId' => $row->public_id, 'lang' => $locale]) }}">{{ __('reservation_ticket_ui.view') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a></td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($items->hasPages())<div class="mt-4">{{ $items->links() }}</div>@endif
        @endif
    </div>
</section>
@endif
@endsection
