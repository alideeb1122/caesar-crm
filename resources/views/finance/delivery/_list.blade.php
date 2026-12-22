{{-- Finance notifications newest first, read only. $listRoute/$showRoute name the head or Owner routes; $withDepartment adds the department. --}}
@php
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $filtered = $filters['q'] !== '' || $filters['status'] !== '' || $filters['event'] !== '';
@endphp
<div class="alert alert-info" role="note"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ __('finance_delivery.accepted_note') }} {{ __('finance_delivery.utc_note') }}</div>
@if($filters['invalid'])
    <div class="alert alert-warning" role="status"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('finance_delivery.invalid_filters') }}</div>
@endif
<section class="card" aria-labelledby="finance-delivery-list-title">
    <div class="card-header"><h2 id="finance-delivery-list-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('finance_delivery.list_title') }}</h2></div>
    <div class="card-body">
        <form method="get" action="{{ route($listRoute) }}" class="visa-request-filters finance-delivery-filters mb-5">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="finance-delivery-q">{{ __('finance_delivery.search') }}</label>
                <input class="form-control" id="finance-delivery-q" name="q" type="search" maxlength="{{ \App\Finance\FinanceDeliveryReads::SEARCH_MAX }}" dir="ltr" autocomplete="off" value="{{ $filters['q'] }}" aria-describedby="finance-delivery-q-help">
                <p id="finance-delivery-q-help" class="form-text mb-0">{{ __('finance_delivery.search_help') }}</p>
            </div>
            <div>
                <label class="form-label" for="finance-delivery-status">{{ __('finance_delivery.status') }}</label>
                <select class="form-select" id="finance-delivery-status" name="status">
                    <option value="">{{ __('finance_delivery.all') }}</option>
                    @foreach(\App\Finance\FinanceDeliveryReads::STATUSES as $status)<option value="{{ $status }}" @selected($filters['status'] === $status)>{{ __('finance_delivery.statuses.'.$status) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="form-label" for="finance-delivery-event">{{ __('finance_delivery.event') }}</label>
                <select class="form-select" id="finance-delivery-event" name="event">
                    <option value="">{{ __('finance_delivery.all') }}</option>
                    @foreach(\App\Finance\FinanceDeliveryReads::EVENTS as $event)<option value="{{ $event }}" @selected($filters['event'] === $event)>{{ __('finance_delivery.events.'.$event) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="form-label" for="finance-delivery-per-page">{{ __('finance_delivery.per_page') }}</label>
                <select class="form-select" id="finance-delivery-per-page" name="per_page">@foreach(\App\Finance\FinanceDeliveryReads::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $filters['per_page'])>{{ $size }}</option>@endforeach</select>
            </div>
            <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i> {{ __('finance_delivery.apply') }}</button>
            @if($filtered)<a class="btn btn-label-secondary" href="{{ route($listRoute, ['lang' => $locale, 'per_page' => $filters['per_page']]) }}">{{ __('finance_delivery.reset') }}</a>@endif
        </form>
        @if($list->isEmpty())
            <x-motion-scene :name="$filtered || $list->currentPage() > 1 ? 'search' : 'empty'" />
            <p class="mb-0" role="status">{{ $filtered || $list->currentPage() > 1 ? __('finance_delivery.empty_filtered') : __('finance_delivery.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('finance_delivery.list_title') }}</caption>
                    <thead><tr>
                        @foreach(['reference', 'version', 'event', ...($withDepartment ? ['department'] : []), 'status', 'recipients', 'created', 'due', 'details'] as $column)<th scope="col">{{ __('finance_delivery.columns.'.$column) }}</th>@endforeach
                    </tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($list as $row)
                        <tr>
                            <td data-label="{{ __('finance_delivery.columns.reference') }}"><bdi dir="ltr" class="fw-medium visa-request-pid">@if(($row->ground_transport_order_id ?? null) !== null)<a href="{{ route((str_starts_with($listRoute, 'owner.') ? 'owner.' : 'staff.').'reservation-ground.show', ['publicId' => $row->public_id, 'lang' => $locale]) }}">{{ $row->public_id }}</a>@else{{ $row->public_id }}@endif</bdi></td>
                            <td data-label="{{ __('finance_delivery.columns.version') }}">{{ $row->record_version }}</td>
                            <td data-label="{{ __('finance_delivery.columns.event') }}">{{ __('finance_delivery.events.'.$row->event_type) }}</td>
                            @if($withDepartment)<td data-label="{{ __('finance_delivery.columns.department') }}">{{ ($locale === 'ar' ? $row->department_name_ar : $row->department_name_en) ?: $row->department_name_ar }}</td>@endif
                            <td data-label="{{ __('finance_delivery.columns.status') }}">@include('finance.delivery._status', ['state' => (($row->air_ticket_id ?? null) !== null || ($row->ground_transport_order_id ?? null) !== null) && $row->status === 'queued' && $row->next_attempt_at === null ? 'waiting_files' : $row->status])</td>
                            <td data-label="{{ __('finance_delivery.columns.recipients') }}">{{ __('finance_delivery.accepted_count', ['delivered' => $row->recipients_delivered, 'total' => $row->recipients_total]) }}</td>
                            <td data-label="{{ __('finance_delivery.columns.created') }}"><time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($row->created_at)) }}Z">{{ $time($row->created_at) }}</time></td>
                            <td data-label="{{ __('finance_delivery.columns.due') }}">@if($row->next_attempt_at !== null)<time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($row->next_attempt_at)) }}Z">{{ $time($row->next_attempt_at) }}</time>@else{{ __('finance_delivery.none') }}@endif</td>
                            <td data-label="{{ __('finance_delivery.columns.details') }}"><a class="btn btn-sm btn-outline-primary" href="{{ route($showRoute, ['id' => $row->id, 'lang' => $locale] + $context) }}" aria-label="{{ __('finance_delivery.view_label', ['reference' => $row->public_id, 'version' => $row->record_version]) }}"><i class="ti tabler-eye" aria-hidden="true"></i> {{ __('finance_delivery.view') }}</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @include('visa.requests._pagination', ['paginator' => $list])
    </div>
</section>
