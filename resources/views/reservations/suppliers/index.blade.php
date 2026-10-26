@extends('staff.layout')
@php
    $catalogTitle = __('reservation_ticket_ui.suppliers_title');
    $bag = $errors->getBag('default');
    $value = fn (string $field): string => is_string($old[$field] ?? null) ? $old[$field] : '';
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/reservation-ticket-form.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ticket-form.css')), 0, 12) }}">
<div class="page-heading">
    <div><h1>{{ __('reservation_ticket_ui.suppliers_title') }}</h1><p>{{ __('reservation_ticket_ui.suppliers_help') }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ route('staff.reservation-tickets.create', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ticket_ui.new_ticket') }}</a>
</div>
@if($outcome === 'uncertain')<div class="alert alert-danger" role="alert">{{ __('reservation_ticket_ui.uncertain') }}</div>@endif

@if($canManage)
    <section class="card mb-6" aria-labelledby="supplier-add-title">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="supplier-add-title"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ticket_ui.add_supplier') }}</h2>
            <form class="ticket-grid" method="post" action="{{ route('staff.reservation-suppliers.store', ['lang' => $locale]) }}">
                @csrf
                @foreach(['name_ar' => 'rtl', 'name_en' => 'ltr'] as $field => $dir)
                    <div>
                        <label class="form-label" for="supplier-{{ $field }}">{{ __('reservation_ticket_ui.'.$field) }}</label>
                        <input type="text" class="form-control{{ $bag->has($field) ? ' is-invalid' : '' }}" id="supplier-{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" maxlength="190" dir="{{ $dir }}" autocomplete="off"
                            @if($field === 'name_ar') required @endif @if($bag->has($field)) aria-invalid="true" aria-describedby="supplier-{{ $field }}-error" @endif>
                        @if($bag->has($field))<div class="invalid-feedback" id="supplier-{{ $field }}-error">{{ $bag->first($field) }}</div>@endif
                    </div>
                @endforeach
                @foreach(array_diff(array_keys($bag->toArray()), ['name_ar', 'name_en']) as $field)<div class="alert alert-danger ticket-wide mb-0" role="alert">{{ $bag->first($field) }}</div>@endforeach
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
        <form class="ticket-filters" method="get" action="{{ route('staff.reservation-suppliers.index') }}" role="search">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="ticket-filter-q">
                <label class="form-label" for="supplier-list-q">{{ __('reservation_ticket_ui.supplier_search_label') }}</label>
                <input type="search" class="form-control{{ $searchError ? ' is-invalid' : '' }}" id="supplier-list-q" name="q" value="{{ $q }}" maxlength="100" autocomplete="off"
                    @if($searchError) aria-invalid="true" aria-describedby="supplier-list-q-error" @endif>
                @if($searchError)<div class="invalid-feedback" id="supplier-list-q-error">{{ $searchError }}</div>@endif
            </div>
            <div class="ticket-filter-actions"><button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('reservation_ticket_ui.apply') }}</button></div>
        </form>
        @if($items->isEmpty())
            <p class="mb-0 text-body-secondary" role="status">{{ __('reservation_ticket_ui.suppliers_empty') }}</p>
        @else
            <ul class="list-unstyled ticket-files mb-0">
                @foreach($items as $row)<li><span dir="rtl">{{ $row->name_ar }}</span>@if($row->name_en)<span class="text-body-secondary" dir="ltr">{{ $row->name_en }}</span>@endif</li>@endforeach
            </ul>
            @if($items->hasPages())<div class="mt-4">{{ $items->links() }}</div>@endif
        @endif
    </div>
</section>
@endsection
