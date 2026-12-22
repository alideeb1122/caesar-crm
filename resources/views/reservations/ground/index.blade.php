@extends($shellLayout ?? 'staff.layout')
@php
    // The Owner's routes render this list in the Owner shell with the Owner route names and no create action.
    $groundRoutes ??= 'staff.reservation-ground.';
    $catalogTitle = __('reservation_ground_ui.list_title');
    $denied ??= false;
    $filters ??= [];
    $damascus = fn (string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(\App\Reservations\TicketInput::TIMEZONE))->format('Y-m-d H:i');
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $choices = [
        'currency' => array_combine(\App\Reservations\TicketInput::CURRENCIES, \App\Reservations\TicketInput::CURRENCIES),
        'payment' => __('reservation_ground_ui.payment_statuses'),
        'customer' => __('reservation_ground_ui.customer_types'),
    ];
@endphp
@section('content')
@if($denied)
    <div class="page-heading"><div><h1>{{ __('reservation_ground_ui.denied_title') }}</h1></div></div>
    <div class="alert alert-warning" role="alert">{{ __('reservation_ground_ui.denied_help') }}</div>
@else
<link rel="stylesheet" href="{{ asset('css/reservation-ticket-form.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ticket-form.css')), 0, 12) }}">
<link rel="stylesheet" href="{{ asset('css/reservation-ground.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ground.css')), 0, 12) }}">
<div class="page-heading ticket-heading">
    <div><h1>{{ __('reservation_ground_ui.list_title') }}</h1><p>{{ __(match ($role) { 'owner' => 'reservation_ground_ui.list_help_owner', 'department_head' => 'reservation_ground_ui.list_help_head', default => 'reservation_ground_ui.list_help_employee' }) }}</p></div>
    @if($role !== 'owner')<a class="btn btn-primary" href="{{ route('staff.reservation-ground.create', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ground_ui.new_order') }}</a>@endif
</div>
<section class="card mb-6">
    <div class="card-body">
        <form class="ground-filters" method="get" action="{{ route($groundRoutes.'index') }}" role="search" aria-label="{{ __('reservation_ground_ui.filters') }}">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="ground-filter-q">
                <label class="form-label" for="ground-list-q">{{ __('reservation_ground_ui.search_label') }}</label>
                <input type="search" class="form-control{{ $invalid('q') }}" id="ground-list-q" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="{{ \App\Reservations\GroundRequests::SEARCH_MAX }}" autocomplete="off" dir="auto"
                    @if($errors->has('q')) aria-invalid="true" aria-describedby="ground-list-q-error" @endif>
                @if($errors->has('q'))<div class="invalid-feedback" id="ground-list-q-error">{{ $errors->first('q') }}</div>@endif
            </div>
            @foreach($choices as $field => $options)
                <div>
                    <label class="form-label" for="ground-list-{{ $field }}">{{ __('reservation_ground_ui.filter_labels.'.$field) }}</label>
                    <select class="form-select{{ $invalid($field) }}" id="ground-list-{{ $field }}" name="{{ $field }}" @if($errors->has($field)) aria-invalid="true" aria-describedby="ground-list-{{ $field }}-error" @endif>
                        <option value="">{{ __('reservation_ground_ui.all') }}</option>
                        @foreach($options as $value => $label)<option value="{{ $value }}" @selected(($filters[$field] ?? null) === (string) $value)>{{ $label }}</option>@endforeach
                    </select>
                    @if($errors->has($field))<div class="invalid-feedback" id="ground-list-{{ $field }}-error">{{ $errors->first($field) }}</div>@endif
                </div>
            @endforeach
            @foreach(['trip_from', 'trip_to'] as $field)
                <div>
                    <label class="form-label" for="ground-list-{{ str_replace('_', '-', $field) }}">{{ __('reservation_ground_ui.filter_labels.'.$field) }}</label>
                    <input type="date" class="form-control{{ $invalid($field) }}" id="ground-list-{{ str_replace('_', '-', $field) }}" name="{{ $field }}" value="{{ $filters[$field] ?? '' }}" dir="ltr"
                        aria-describedby="{{ trim('ground-list-dates-help '.($errors->has($field) ? 'ground-list-'.$field.'-error' : '')) }}" @if($errors->has($field)) aria-invalid="true" @endif>
                    @if($errors->has($field))<div class="invalid-feedback" id="ground-list-{{ $field }}-error">{{ $errors->first($field) }}</div>@endif
                </div>
            @endforeach
            <div class="ticket-filter-actions">
                <button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('reservation_ground_ui.apply') }}</button>
                @if($filters !== [])<a class="btn btn-outline-secondary" href="{{ route($groundRoutes.'index', ['lang' => $locale]) }}">{{ __('reservation_ground_ui.clear') }}</a>@endif
            </div>
        </form>
        <p class="form-text mb-0" id="ground-list-dates-help">{{ __('reservation_ground_ui.dates_help') }}</p>
    </div>
</section>
<section class="card mb-6" aria-labelledby="ground-list-title">
    <div class="card-body">
        <h2 class="visually-hidden" id="ground-list-title">{{ __('reservation_ground_ui.list_title') }}</h2>
        @if($items->isEmpty())
            <x-motion-scene :name="$filters !== [] ? 'search' : 'empty'" />
            <p class="mb-0 text-body-secondary" role="status">{{ __($filters !== [] ? 'reservation_ground_ui.empty_search' : 'reservation_ground_ui.empty') }}</p>
        @else
            <div class="table-responsive ticket-table-scroll" role="region" aria-label="{{ __('reservation_ground_ui.list_title') }}" tabindex="0">
                <table class="table ticket-table ground-table">
                    <thead><tr>
                        @foreach(['public_id', 'customer', 'passenger', 'route', 'trip', 'payment', 'result'] as $column)<th scope="col">{{ __('reservation_ground_ui.columns.'.$column) }}</th>@endforeach
                        @if(in_array($role, ['department_head', 'owner'], true))<th scope="col">{{ __('reservation_ground_ui.columns.created_by') }}</th>@endif
                        <th scope="col"><span class="visually-hidden">{{ __('reservation_ground_ui.columns.actions') }}</span></th>
                    </tr></thead>
                    <tbody>
                        @foreach($items as $row)
                            @php($loss = str_starts_with((string) $row->result_amount, '-'))
                            <tr>
                                <td><span dir="ltr" class="ticket-ltr">{{ $row->public_id }}</span></td>
                                <td><bdi dir="auto">{{ $row->customer_name ?? $row->agent_rep_name }}</bdi>@if($row->customer_type === 'agent_representative')<span class="d-block small text-body-secondary">{{ __('reservation_ground_ui.customer_types.agent_representative') }}@if($row->customer_name !== null): <bdi dir="auto">{{ $row->agent_rep_name }}</bdi>@endif</span>@endif</td>
                                <td><bdi dir="auto">{{ $row->passenger_name }}</bdi></td>
                                <td class="ground-route-cell"><span dir="auto" class="ground-route-text d-block">{{ $row->origin_location }}</span><span class="ground-route-text d-block small text-body-secondary">{{ __('reservation_ground_ui.to') }} <span dir="auto">{{ $row->destination_location }}</span></span></td>
                                <td><span dir="ltr" class="ticket-ltr">{{ $damascus($row->trip_at_utc) }}</span></td>
                                <td>{{ __('reservation_ground_ui.payment_statuses.'.$row->payment_status) }}</td>
                                <td>@if($loss)<span class="badge bg-label-danger">{{ __('reservation_ground_ui.loss') }}</span> @endif<span dir="ltr" class="ticket-ltr{{ $loss ? ' text-danger-emphasis' : '' }}">{{ $row->result_amount }} {{ $row->currency }}</span></td>
                                @if(in_array($role, ['department_head', 'owner'], true))<td><bdi dir="auto">{{ \App\Identity\AccountName::display($row->creator_name_ar, $row->creator_name_en, $locale) ?: __('reservation_ground_ui.none') }}</bdi></td>@endif
                                <td><a class="btn btn-sm btn-outline-primary" href="{{ route($groundRoutes.'show', ['publicId' => $row->public_id, 'lang' => $locale]) }}">{{ __('reservation_ground_ui.view') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a></td>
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
