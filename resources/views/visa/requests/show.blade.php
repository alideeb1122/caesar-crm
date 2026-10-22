@extends('staff.layout')
@php
    $catalogTitle = __('visa_request_ui.detail_title', ['id' => $item->public_id]);
    $status = fn (?string $key): string => $key !== null && \Illuminate\Support\Facades\Lang::has('visa_request_ui.statuses.'.$key) ? __('visa_request_ui.statuses.'.$key) : (string) $key;
    $names = fn (string $prefix): ?array => $item->{$prefix.'_name_ar_snapshot'} === null ? null : [$item->{$prefix.'_name_ar_snapshot'}, $item->{$prefix.'_name_en_snapshot'}];
    $catalog = array_filter(['country' => $names('country'), 'type' => $names('visa_type'), 'service' => $names('service'), 'supplier' => $names('supplier')]);
    // Historical installment and agent_representative keep their own labels, marked as earlier values (D-251).
    $legacy = fn (string $label, bool $old): string => $old ? $label.' ('.__('visa_request_ui.legacy_value').')' : $label;
    $plain = [
        'payment_status' => $legacy(__('visa_request_ui.payment_statuses.'.$item->payment_status), in_array($item->payment_status, \App\Visa\VisaRequestInput::LEGACY_PAYMENT_STATUSES, true)),
    ];
    // Cash requests saved before the location existed show an explicit unknown instead of a guess.
    if ($item->payment_status === 'cash_customer') {
        $plain['cash_location'] = $item->cash_location === null ? __('visa_request_ui.cash_location_unknown') : __('visa_request_ui.cash_locations.'.$item->cash_location);
    }
    $plain += [
        'customer_type' => $legacy(__('visa_request_ui.customer_types.'.$item->customer_type), in_array($item->customer_type, \App\Visa\VisaRequestInput::LEGACY_CUSTOMER_TYPES, true)),
        'customer_name' => $item->customer_name, 'phone' => $item->phone, 'submission_date' => $item->submission_date,
        'currency_code' => $item->currency_code, 'sale_amount' => $item->sale_amount, 'cost_amount' => $item->cost_amount,
    ];
    $nameLabel = $item->customer_type === 'agency' ? __('visa_request_ui.customer_name_labels.agency') : __('visa_request_ui.fields.customer_name');
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_request_ui.detail_title', ['id' => $item->public_id])])
<div class="visa-request-toolbar mb-6">
    <div class="visa-request-actions">
        <span class="badge bg-label-primary">{{ $status($item->status) }}</span>
        <span class="badge bg-label-secondary">{{ __('visa_request_ui.preparation.'.$item->preparation_status) }}</span>
    </div>
    <div class="visa-request-actions">
        {{-- The change page itself shows whether a change can be proposed now; VisaChangeRequests decides. --}}
        <a class="btn btn-outline-primary" href="{{ route('staff.visa-requests.change', ['publicId' => $item->public_id, 'lang' => $locale]) }}"><i class="ti tabler-history" aria-hidden="true"></i>{{ __('visa_change_ui.change_link') }}</a>
        <a class="btn btn-text-secondary" href="{{ route('staff.visa-requests.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_request_ui.back_list') }}</a>
    </div>
</div>
@if(($item->correction_round ?? null) !== null)
    <div class="alert alert-warning visa-request-toolbar" role="status">
        <span>{{ __('visa_review_ui.correction_waiting', ['round' => $item->correction_round]) }}</span>
        <a class="btn btn-primary" href="{{ route('staff.visa-requests.correction', ['publicId' => $item->public_id, 'lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('visa_review_ui.correction_link') }}</a>
    </div>
@endif
<div class="visa-request-grid">
    <section class="card" aria-labelledby="request-details-title">
        <div class="card-header"><h2 id="request-details-title" class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.details') }}</h2></div>
        <div class="card-body">
            <dl class="visa-request-choices">
                <div class="visa-request-choice"><dt>{{ __('visa_request_ui.choose_mode') }}</dt><dd>{{ __('visa_request_ui.modes.'.$item->request_mode) }}</dd></div>
                @foreach($catalog as $kind => [$ar, $en])
                    <div class="visa-request-choice"><dt>{{ __('visa_request_ui.kinds.'.$kind) }}</dt><dd>@include('visa.requests._names', ['ar' => $ar, 'en' => $en])</dd></div>
                @endforeach
                @if($item->custom_supplier_name !== null)<div class="visa-request-choice"><dt>{{ __('visa_request_ui.fields.custom_supplier_name') }}</dt><dd dir="auto">{{ $item->custom_supplier_name }}</dd></div>@endif
                @if((int) $item->requires_transport_route_snapshot === 1)
                    @foreach(['transport_from', 'transport_to'] as $field)<div class="visa-request-choice"><dt>{{ __('visa_request_ui.fields.'.$field) }}</dt><dd dir="auto">{{ $item->{$field} }}</dd></div>@endforeach
                @endif
                @foreach($plain as $field => $shown)
                    <div class="visa-request-choice"><dt>{{ $field === 'customer_name' ? $nameLabel : __('visa_request_ui.fields.'.$field) }}</dt><dd dir="auto">{{ $shown ?? __('visa_request_ui.no_value') }}</dd></div>
                @endforeach
                <div class="visa-request-choice visa-request-wide"><dt>{{ __('visa_request_ui.fields.initial_notes') }}</dt><dd class="visa-request-notes" dir="auto">{{ $item->initial_notes }}</dd></div>
            </dl>
        </div>
    </section>
    <div class="visa-request-stack">
        <section class="card" aria-labelledby="request-travelers-title">
            <div class="card-header"><h2 id="request-travelers-title" class="h5 mb-0"><i class="ti tabler-e-passport" aria-hidden="true"></i> {{ __('visa_request_ui.travelers') }}</h2></div>
            <div class="card-body">
                <ol class="mb-0 visa-request-travelers">@foreach($item->travelers as $passport)<li dir="ltr">{{ $passport }}</li>@endforeach</ol>
            </div>
        </section>
        <section class="card" aria-labelledby="request-attachments-title">
            <div class="card-header"><h2 id="request-attachments-title" class="h5 mb-1"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.attachments') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_request_ui.pending_help') }}</p></div>
            <div class="card-body">
                @if($item->attachments === [])
                    <p class="mb-0" role="status">{{ __('visa_request_ui.attachments_empty') }}</p>
                @else
                    {{-- Metadata only: there is deliberately no link, preview or download for files that are not scanned. --}}
                    <ul class="list-unstyled mb-0 visa-request-files">
                        @foreach($item->attachments as $file)
                            <li class="visa-request-file">
                                <i class="ti tabler-folder" aria-hidden="true"></i>
                                <div>
                                    <span class="d-block fw-medium visa-request-break" dir="auto">{{ $file->original_name }}</span>
                                    <span class="small text-body-secondary" dir="ltr">{{ $file->mime_type }} · {{ __('visa_request_ui.size_kb', ['size' => number_format(max(1, (int) ceil($file->size_bytes / 1024)))]) }}</span>
                                </div>
                                <span class="badge bg-label-warning">{{ __('visa_request_ui.scan_statuses.'.($file->scan_status === 'pending_scan' ? 'pending_scan' : 'other')) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
        <section class="card" aria-labelledby="request-timeline-title">
            <div class="card-header"><h2 id="request-timeline-title" class="h5 mb-1"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('visa_request_ui.timeline') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_request_ui.timeline_help') }}</p></div>
            <div class="card-body">
                @if($item->transitions === [])
                    <p class="mb-0" role="status">{{ __('visa_request_ui.timeline_empty') }}</p>
                @else
                    {{-- Original Vuexy basic timeline markup (extended-ui-timeline-basic.html); one item per recorded transition. --}}
                    <ul class="timeline mb-0 visa-request-timeline">
                        @foreach($item->transitions as $event)
                            @php
                                $actor = ($locale === 'ar' ? $event->actor_name_ar : $event->actor_name_en) ?: ($event->actor_name_ar ?: $event->actor_name_en);
                                $time = substr((string) $event->occurred_at, 0, 19);
                                $created = $event->from_status === null;
                            @endphp
                            <li class="timeline-item timeline-item-transparent">
                                <span class="timeline-point timeline-point-{{ $created ? 'success' : 'primary' }}"></span>
                                <div class="timeline-event">
                                    <div class="timeline-header mb-2">
                                        <h3 class="h6 mb-0">{{ $created ? __('visa_request_ui.events.created') : __('visa_request_ui.events.changed', ['from' => $status($event->from_status), 'to' => $status($event->to_status)]) }}</h3>
                                        <small class="text-body-secondary"><time datetime="{{ str_replace(' ', 'T', $time) }}Z" dir="ltr">{{ $time }}</time> {{ __('visa_request_ui.utc') }}</small>
                                    </div>
                                    <p class="mb-0">{{ __('visa_request_ui.by', ['name' => $actor ?: __('visa_request_ui.unknown_actor'), 'role' => __('visa_request_ui.roles.'.$event->actor_role_snapshot)]) }}</p>
                                    @if($event->reason !== null)<p class="mt-2 mb-0"><span class="fw-medium">{{ __('visa_request_ui.reason') }}:</span> <span class="visa-request-notes" dir="auto">{{ $event->reason }}</span></p>@endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    </div>
    @isset($item->rounds)@include('visa.reviews._rounds', ['rounds' => $item->rounds])@endisset
</div>
@endsection
