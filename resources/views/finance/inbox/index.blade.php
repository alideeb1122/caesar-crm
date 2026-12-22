@extends('staff.layout')
{{-- FIN-WORKSPACE inbox, read only. FinanceInbox re-authorizes the Finance account; the only form here is the personal read mark. --}}
@php
    $catalogTitle = __('finance_inbox.title'.($module === null ? '' : '_'.$module));
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $filtered = $filters['q'] !== '' || $filters['state'] !== '' || $filters['unread'];
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ $catalogTitle }}</h1><p>{{ __('finance_inbox.help') }}</p></div></div>
@if(session('status'))
    <div class="alert alert-success" role="status"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ session('status') }}</div>
@endif
@if($filters['invalid'])
    <div class="alert alert-warning" role="status"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('finance_inbox.invalid_filters') }}</div>
@endif
<section class="card" aria-labelledby="finance-inbox-list-title">
    <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
        <h2 id="finance-inbox-list-title" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_inbox.list_title') }}</h2>
        <form data-busy-form method="post" action="{{ route('staff.finance-inbox.read-all') }}">
            @csrf
            <input type="hidden" name="lang" value="{{ $locale }}">
            @if($module !== null)<input type="hidden" name="module" value="{{ $module }}">@endif
            <button class="btn btn-sm btn-label-secondary" type="submit"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ __('finance_inbox.read_all') }}</button>
        </form>
    </div>
    <div class="card-body">
        <form method="get" action="{{ route($listRoute) }}" class="visa-request-filters finance-delivery-filters mb-5">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="finance-inbox-q">{{ __('finance_inbox.search') }}</label>
                <input class="form-control" id="finance-inbox-q" name="q" type="search" maxlength="{{ \App\Finance\FinanceInbox::SEARCH_MAX }}" dir="auto" autocomplete="off" value="{{ $filters['q'] }}" aria-describedby="finance-inbox-q-help">
                <p id="finance-inbox-q-help" class="form-text mb-0">{{ __('finance_inbox.search_help') }}</p>
            </div>
            <div>
                <label class="form-label" for="finance-inbox-state">{{ __('finance_inbox.state') }}</label>
                <select class="form-select" id="finance-inbox-state" name="state">
                    <option value="">{{ __('finance_inbox.all') }}</option>
                    @foreach(array_keys(\App\Finance\FinanceInbox::STATES) as $state)<option value="{{ $state }}" @selected($filters['state'] === $state)>{{ __('finance_inbox.states.'.$state) }}</option>@endforeach
                </select>
            </div>
            <div class="form-check align-self-end mb-2">
                <input class="form-check-input" id="finance-inbox-unread" name="unread" type="checkbox" value="1" @checked($filters['unread'])>
                <label class="form-check-label" for="finance-inbox-unread">{{ __('finance_inbox.unread_only') }}</label>
            </div>
            <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i> {{ __('finance_inbox.apply') }}</button>
            @if($filtered)<a class="btn btn-label-secondary" href="{{ route($listRoute, ['lang' => $locale]) }}">{{ __('finance_inbox.reset') }}</a>@endif
        </form>
        <p class="small text-body-secondary">{{ __('finance_inbox.utc_note') }}</p>
        @if($list->isEmpty())
            <x-motion-scene :name="$filtered || $list->currentPage() > 1 ? 'search' : 'empty'" />
            <p class="mb-0" role="status">{{ $filtered || $list->currentPage() > 1 ? __('finance_inbox.empty_filtered') : __('finance_inbox.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('finance_inbox.list_title') }}</caption>
                    <thead><tr>
                        @foreach(['module', 'reference', 'event', 'customer', ...($module === 'visa' ? [] : ['pnr']), 'amounts', 'state', 'created', 'details'] as $column)<th scope="col">{{ __('finance_inbox.columns.'.$column) }}</th>@endforeach
                    </tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($list as $row)
                        @php($rowModule = $row->air_ticket_id !== null ? 'tickets' : 'visa')
                        <tr @class(['fw-semibold' => $row->read_at === null])>
                            <td data-label="{{ __('finance_inbox.columns.module') }}"><i class="ti tabler-{{ $rowModule === 'visa' ? 'e-passport' : 'plane' }}" aria-hidden="true"></i> {{ __('finance_inbox.modules.'.$rowModule) }}
                                @if($row->read_at === null)<span class="badge bg-label-primary">{{ __('finance_inbox.unread') }}</span>@endif</td>
                            <td data-label="{{ __('finance_inbox.columns.reference') }}"><bdi dir="ltr" class="visa-request-pid">{{ $row->public_id }}</bdi></td>
                            <td data-label="{{ __('finance_inbox.columns.event') }}">{{ __('finance_inbox.events.'.$rowModule.'.'.$row->event_type) }}</td>
                            <td data-label="{{ __('finance_inbox.columns.customer') }}"><bdi>{{ $row->customer_name ?? '—' }}</bdi></td>
                            @if($module !== 'visa')<td data-label="{{ __('finance_inbox.columns.pnr') }}">@if($rowModule === 'tickets')<bdi dir="ltr">{{ $row->pnr }}</bdi>@if($row->booking_reference !== null) / <bdi dir="ltr">{{ $row->booking_reference }}</bdi>@endif @else — @endif</td>@endif
                            <td data-label="{{ __('finance_inbox.columns.amounts') }}"><span class="d-block">{{ __('finance_inbox.sale') }}: <bdi dir="ltr">{{ $row->sale_amount }} {{ $row->currency_code }}</bdi></span><span class="d-block">{{ __('finance_inbox.cost') }}: <bdi dir="ltr">{{ $row->cost_amount }} {{ $row->currency_code }}</bdi></span></td>
                            <td data-label="{{ __('finance_inbox.columns.state') }}">@include('finance.delivery._status', ['state' => \App\Finance\FinanceInbox::state($row)])</td>
                            <td data-label="{{ __('finance_inbox.columns.created') }}"><time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($row->created_at)) }}Z">{{ $time($row->created_at) }}</time></td>
                            <td data-label="{{ __('finance_inbox.columns.details') }}"><a class="btn btn-sm btn-outline-primary" href="{{ route('staff.finance-inbox.show', ['id' => $row->id, 'lang' => $locale]) }}" aria-label="{{ __('finance_inbox.view_label', ['reference' => $row->public_id]) }}"><i class="ti tabler-eye" aria-hidden="true"></i> {{ __('finance_inbox.view') }}</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @include('visa.requests._pagination', ['paginator' => $list])
    </div>
</section>
@endsection
