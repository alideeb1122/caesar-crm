{{-- The current approved entry values of a department request, display only (same presentation as the employee detail). --}}
@php
    $names = fn (string $prefix): ?array => $item->{$prefix.'_name_ar_snapshot'} === null ? null : [$item->{$prefix.'_name_ar_snapshot'}, $item->{$prefix.'_name_en_snapshot'}];
    $catalog = array_filter(['country' => $names('country'), 'type' => $names('visa_type'), 'service' => $names('service'), 'supplier' => $names('supplier')]);
    $legacy = fn (string $label, bool $old): string => $old ? $label.' ('.__('visa_request_ui.legacy_value').')' : $label;
    $plain = ['payment_status' => $legacy(__('visa_request_ui.payment_statuses.'.$item->payment_status), in_array($item->payment_status, \App\Visa\VisaRequestInput::LEGACY_PAYMENT_STATUSES, true))];
    if ($item->payment_status === 'cash_customer') {
        $plain['cash_location'] = $item->cash_location === null ? __('visa_request_ui.cash_location_unknown') : __('visa_request_ui.cash_locations.'.$item->cash_location);
    }
    $plain += [
        'customer_type' => $legacy(__('visa_request_ui.customer_types.'.$item->customer_type), in_array($item->customer_type, \App\Visa\VisaRequestInput::LEGACY_CUSTOMER_TYPES, true)),
        'customer_name' => $item->customer_name, 'phone' => $item->phone, 'submission_date' => $item->submission_date,
        'currency_code' => $item->currency_code, 'sale_amount' => $item->sale_amount, 'cost_amount' => $item->cost_amount,
    ];
    $creator = (($locale === 'ar' ? $item->creator_name_ar : $item->creator_name_en) ?: ($item->creator_name_ar ?: $item->creator_name_en)) ?: __('visa_request_ui.unknown_actor');
@endphp
<section class="card" aria-labelledby="request-details-title">
    <div class="card-header"><h2 id="request-details-title" class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.details') }}</h2></div>
    <div class="card-body">
        <dl class="visa-request-choices">
            <div class="visa-request-choice"><dt>{{ __('visa_review_ui.creator') }}</dt><dd dir="auto">{{ $creator }}</dd></div>
            <div class="visa-request-choice"><dt>{{ __('visa_request_ui.choose_mode') }}</dt><dd>{{ __('visa_request_ui.modes.'.$item->request_mode) }}</dd></div>
            @foreach($catalog as $kind => [$ar, $en])
                <div class="visa-request-choice"><dt>{{ __('visa_request_ui.kinds.'.$kind) }}</dt><dd>@include('visa.requests._names', ['ar' => $ar, 'en' => $en])</dd></div>
            @endforeach
            @if($item->custom_supplier_name !== null)<div class="visa-request-choice"><dt>{{ __('visa_request_ui.fields.custom_supplier_name') }}</dt><dd dir="auto">{{ $item->custom_supplier_name }}</dd></div>@endif
            @if((int) $item->requires_transport_route_snapshot === 1)
                @foreach(['transport_from', 'transport_to'] as $field)<div class="visa-request-choice"><dt>{{ __('visa_request_ui.fields.'.$field) }}</dt><dd dir="auto">{{ $item->{$field} }}</dd></div>@endforeach
            @endif
            @foreach($plain as $field => $shown)
                <div class="visa-request-choice"><dt>{{ __('visa_request_ui.fields.'.$field) }}</dt><dd dir="auto">{{ $shown ?? __('visa_request_ui.no_value') }}</dd></div>
            @endforeach
            <div class="visa-request-choice visa-request-wide"><dt>{{ __('visa_request_ui.fields.initial_notes') }}</dt><dd class="visa-request-notes" dir="auto">{{ $item->initial_notes }}</dd></div>
        </dl>
    </div>
</section>
