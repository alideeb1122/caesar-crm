@extends('staff.layout')
@php
    $catalogTitle = __('reservation_ticket_ui.suppliers_title');
    $bag = $errors->getBag('default');
    $value = fn (string $field): string => is_string($old[$field] ?? null) ? $old[$field] : '';
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/reservation-ticket-form.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ticket-form.css')), 0, 12) }}">
<link rel="stylesheet" href="{{ asset('css/visa-request.css').'?v='.substr(hash_file('sha256', public_path('css/visa-request.css')), 0, 12) }}">
<div class="page-heading">
    <div><h1>{{ __('reservation_ticket_ui.suppliers_title') }}</h1><p>{{ __('reservation_ticket_ui.suppliers_help') }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ route('staff.reservation-tickets.create', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ticket_ui.new_ticket') }}</a>
</div>
@if($outcome === 'uncertain')<div class="alert alert-danger" role="alert">{{ __('reservation_ticket_ui.uncertain') }}</div>@endif

@if($canManage)
    <section class="card mb-6" aria-labelledby="supplier-add-title">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="supplier-add-title"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ticket_ui.add_supplier') }}</h2>
            <form data-busy-form class="ticket-grid" method="post" action="{{ route('staff.reservation-suppliers.store', ['lang' => $locale]) }}">
                @csrf
                @foreach(['name_ar' => 'rtl', 'name_en' => 'ltr'] as $field => $dir)
                    <div>
                        <label class="form-label" for="supplier-{{ $field }}">{{ __('reservation_ticket_ui.'.$field) }}</label>
                        <input type="text" class="form-control{{ $bag->has($field) ? ' is-invalid' : '' }}" id="supplier-{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" maxlength="190" dir="{{ $dir }}" autocomplete="off"
                            @if($field === 'name_ar') required @endif @if($bag->has($field)) aria-invalid="true" aria-describedby="supplier-{{ $field }}-error" @endif>
                        @if($bag->has($field))<div class="invalid-feedback" id="supplier-{{ $field }}-error">{{ $bag->first($field) }}</div>@endif
                    </div>
                @endforeach
                @foreach(array_diff(array_keys($bag->toArray()), ['name_ar', 'name_en', 'supplier', 'confirm', 'status']) as $field)<div class="alert alert-danger ticket-wide mb-0" role="alert">{{ $bag->first($field) }}</div>@endforeach
                <div class="ticket-actions ticket-wide"><button type="submit" class="btn btn-primary">{{ __('reservation_ticket_ui.add') }}</button></div>
            </form>
        </div>
    </section>
@else
    <div class="alert alert-info" role="status">{{ __('reservation_ticket_ui.suppliers_employee_help') }}</div>
@endif

<section class="card mb-6" aria-labelledby="supplier-list-title">
    <div class="card-body">
        <h2 class="h5" id="supplier-list-title">{{ __('reservation_ticket_ui.suppliers_title') }}</h2>
        @if($canManage)<p class="text-body-secondary">{{ __('supplier_feedback.manage_help') }}</p>@endif
        @foreach(['supplier', 'confirm', 'status'] as $field)
            @if($bag->has($field))<div class="alert alert-danger" role="alert" id="supplier-manage-error" tabindex="-1">{{ $bag->first($field) }}</div>@endif
        @endforeach
        <form class="ticket-filters" method="get" action="{{ route('staff.reservation-suppliers.index') }}" role="search">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="ticket-filter-q">
                <label class="form-label" for="supplier-list-q">{{ __('reservation_ticket_ui.supplier_search_label') }}</label>
                <input type="search" class="form-control{{ $searchError ? ' is-invalid' : '' }}" id="supplier-list-q" name="q" value="{{ $q }}" maxlength="100" autocomplete="off"
                    @if($searchError) aria-invalid="true" aria-describedby="supplier-list-q-error" @endif>
                @if($searchError)<div class="invalid-feedback" id="supplier-list-q-error">{{ $searchError }}</div>@endif
            </div>
            @if($canManage)
                <div>
                    <label class="form-label" for="supplier-list-status">{{ __('supplier_feedback.status_filter') }}</label>
                    <select class="form-select" id="supplier-list-status" name="status">
                        <option value="">{{ __('supplier_feedback.status_all') }}</option>
                        @foreach(\App\Reservations\TicketSuppliers::STATUSES as $option)<option value="{{ $option }}" @selected($filter === $option)>{{ __('supplier_feedback.statuses.'.$option) }}</option>@endforeach
                    </select>
                </div>
            @endif
            <div class="ticket-filter-actions"><button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('reservation_ticket_ui.apply') }}</button></div>
        </form>
        @if($items->isEmpty())
            <p class="mb-0 text-body-secondary" role="status">{{ __('reservation_ticket_ui.suppliers_empty') }}</p>
        @elseif($canManage)
            <ul class="list-group mb-0" data-supplier-manage>
                @foreach($items as $row)
                    <li class="list-group-item d-flex flex-wrap align-items-start justify-content-between gap-3">
                        <div>
                            <span class="d-block fw-medium" dir="rtl" lang="ar">{{ $row->name_ar }}</span>
                            @if($row->name_en)<span class="d-block small text-body-secondary" dir="ltr" lang="en">{{ $row->name_en }}</span>@endif
                            <span class="badge {{ $row->status === 'active' ? 'bg-label-success' : 'bg-label-secondary' }} mt-1">{{ __('supplier_feedback.statuses.'.$row->status) }}</span>
                        </div>
                        <div class="d-flex flex-wrap align-items-start gap-2">
                            <form data-busy-form method="post" action="{{ route('staff.reservation-suppliers.status', ['id' => $row->id] + $listQuery) }}">
                                @csrf
                                <input type="hidden" name="status" value="{{ $row->status === 'active' ? 'inactive' : 'active' }}">
                                <button type="submit" class="btn btn-sm {{ $row->status === 'active' ? 'btn-outline-warning' : 'btn-outline-success' }}">
                                    <i class="ti {{ $row->status === 'active' ? 'tabler-ban' : 'tabler-refresh' }}" aria-hidden="true"></i>{{ __($row->status === 'active' ? 'supplier_feedback.disable' : 'supplier_feedback.reactivate') }}<span class="visually-hidden">: {{ $row->name_ar }}</span>
                                </button>
                            </form>
                            <details class="supplier-delete">
                                <summary class="btn btn-sm btn-outline-danger"><i class="ti tabler-trash" aria-hidden="true"></i>{{ __('supplier_feedback.delete') }}<span class="visually-hidden">: {{ $row->name_ar }}</span></summary>
                                <form data-busy-form method="post" class="mt-2" action="{{ route('staff.reservation-suppliers.delete', ['id' => $row->id] + $listQuery) }}">
                                    @csrf
                                    <p class="form-text mb-2">{{ __('supplier_feedback.delete_help') }}</p>
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="checkbox" name="confirm" value="1" id="supplier-delete-{{ $row->id }}" required>
                                        <label class="form-check-label" for="supplier-delete-{{ $row->id }}">{{ __('supplier_feedback.delete_confirm') }}</label>
                                    </div>
                                    <button type="submit" class="btn btn-sm btn-danger">{{ __('supplier_feedback.delete') }}</button>
                                </form>
                            </details>
                        </div>
                    </li>
                @endforeach
            </ul>
        @else
            <ul class="list-unstyled ticket-files mb-0">
                @foreach($items as $row)<li><span dir="rtl">{{ $row->name_ar }}</span>@if($row->name_en)<span class="text-body-secondary" dir="ltr">{{ $row->name_en }}</span>@endif</li>@endforeach
            </ul>
        @endif
        {{-- The shared Vuexy previous/next partial; Laravel's default links() view is Tailwind, which this workspace does not load. --}}
        @include('visa.requests._pagination', ['paginator' => $items, 'direction' => $locale === 'ar' ? 'rtl' : 'ltr'])
    </div>
</section>
@endsection
