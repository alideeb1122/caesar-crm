{{--
    The recorded entry values of one request, display only, shared by the employee detail and the head review ($creator only there).
    Grouped label/value rows; every value is bidi-isolated (numbers, dates, codes and phone left-to-right, names auto) so mixed
    Arabic/English/digits keep their order. Profit is derived here with exact integer thousandths, never stored or a business rule.
--}}
@php
    $creator ??= null;
    $names = fn (string $prefix): ?array => $item->{$prefix.'_name_ar_snapshot'} === null ? null : [$item->{$prefix.'_name_ar_snapshot'}, $item->{$prefix.'_name_en_snapshot'}];
    $catalog = array_filter(['country' => $names('country'), 'type' => $names('visa_type'), 'service' => $names('service'), 'supplier' => $names('supplier')]);
    // Historical installment and agent_representative keep their own labels, marked as earlier values (D-251).
    $legacy = fn (string $label, bool $old): string => $old ? $label.' ('.__('visa_request_ui.legacy_value').')' : $label;
    $thousandths = fn (mixed $amount): ?int => is_string($amount) && preg_match('/\A([0-9]{1,15})(?:\.([0-9]{1,3}))?\z/', $amount, $part) === 1
        ? (int) $part[1] * 1000 + (int) str_pad($part[2] ?? '', 3, '0') : null;
    $decimal = fn (int $value): string => intdiv($value, 1000).'.'.str_pad((string) ($value % 1000), 3, '0', STR_PAD_LEFT);
    $sale = $thousandths($item->sale_amount);
    $cost = $thousandths($item->cost_amount);
    $profit = $sale === null || $cost === null ? null : $sale - $cost;
    $money = fn (?string $amount): ?string => $amount === null ? null : trim($amount.' '.$item->currency_code);
    $nameLabel = $item->customer_type === 'agency' ? __('visa_request_ui.customer_name_labels.agency') : __('visa_request_ui.fields.customer_name');
@endphp
<section class="card" aria-labelledby="request-details-title">
    <div class="card-header"><h2 id="request-details-title" class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.details') }}</h2></div>
    <div class="card-body visa-request-record">
        <h3 class="visa-request-group-title" id="request-group-request">{{ __('visa_request_ui.detail_groups.request') }}</h3>
        <dl class="visa-request-facts" aria-labelledby="request-group-request">
            @if($creator !== null)<div><dt>{{ __('visa_review_ui.creator') }}</dt><dd><bdi dir="auto">{{ $creator }}</bdi></dd></div>@endif
            <div><dt>{{ __('visa_request_ui.choose_mode') }}</dt><dd>{{ __('visa_request_ui.modes.'.$item->request_mode) }}</dd></div>
            @foreach($catalog as $kind => [$ar, $en])
                <div><dt>{{ __('visa_request_ui.kinds.'.$kind) }}</dt><dd>@include('visa.requests._names', ['ar' => $ar, 'en' => $en])</dd></div>
            @endforeach
            @if($item->custom_supplier_name !== null)<div><dt>{{ __('visa_request_ui.fields.custom_supplier_name') }}</dt><dd><bdi dir="auto">{{ $item->custom_supplier_name }}</bdi></dd></div>@endif
            @if((int) $item->requires_transport_route_snapshot === 1)
                @foreach(['transport_from', 'transport_to'] as $field)<div><dt><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_request_ui.fields.'.$field) }}</dt><dd><bdi dir="auto">{{ $item->{$field} }}</bdi></dd></div>@endforeach
            @endif
            <div><dt>{{ __('visa_request_ui.fields.submission_date') }}</dt><dd><bdi dir="ltr">{{ $item->submission_date }}</bdi></dd></div>
        </dl>

        <h3 class="visa-request-group-title" id="request-group-customer">{{ __('visa_request_ui.detail_groups.customer') }}</h3>
        <dl class="visa-request-facts" aria-labelledby="request-group-customer">
            <div><dt>{{ __('visa_request_ui.fields.customer_type') }}</dt><dd>{{ $legacy(__('visa_request_ui.customer_types.'.$item->customer_type), in_array($item->customer_type, \App\Visa\VisaRequestInput::LEGACY_CUSTOMER_TYPES, true)) }}</dd></div>
            <div><dt>{{ $nameLabel }}</dt><dd><bdi dir="auto">{{ $item->customer_name }}</bdi></dd></div>
            <div><dt>{{ __('visa_request_ui.fields.phone') }}</dt><dd>@if($item->phone !== null)<bdi dir="ltr">{{ $item->phone }}</bdi>@else<span class="text-body-secondary">{{ __('visa_request_ui.no_value') }}</span>@endif</dd></div>
        </dl>

        <h3 class="visa-request-group-title" id="request-group-financial">{{ __('visa_request_ui.detail_groups.financial') }}</h3>
        <dl class="visa-request-facts" aria-labelledby="request-group-financial">
            <div><dt>{{ __('visa_request_ui.fields.payment_status') }}</dt><dd>{{ $legacy(__('visa_request_ui.payment_statuses.'.$item->payment_status), in_array($item->payment_status, \App\Visa\VisaRequestInput::LEGACY_PAYMENT_STATUSES, true)) }}</dd></div>
            {{-- Cash requests saved before the location existed show an explicit unknown instead of a guess. --}}
            @if($item->payment_status === 'cash_customer')
                <div><dt>{{ __('visa_request_ui.fields.cash_location') }}</dt><dd>{{ $item->cash_location === null ? __('visa_request_ui.cash_location_unknown') : __('visa_request_ui.cash_locations.'.$item->cash_location) }}</dd></div>                {{-- S14-B: a method saved before it existed is shown as not recorded, never inferred. --}}
                <div><dt>{{ __('visa_request_ui.fields.cash_method') }}</dt><dd>{{ $item->cash_method === null ? __('visa_request_ui.cash_detail_unknown') : (\Illuminate\Support\Facades\Lang::has('visa_request_ui.cash_methods.'.$item->cash_location.'.'.$item->cash_method) ? __('visa_request_ui.cash_methods.'.$item->cash_location.'.'.$item->cash_method) : __('visa_request_ui.cash_method_options.'.$item->cash_method)) }}</dd></div>
                @if($item->cash_channel !== null)
                    <div><dt>{{ __('visa_request_ui.fields.cash_channel') }}</dt><dd>{{ __('visa_request_ui.cash_channels.'.$item->cash_channel) }}</dd></div>
                @endif
            @endif
            <div><dt>{{ __('visa_request_ui.fields.sale_amount') }}</dt><dd><bdi dir="ltr">{{ $money($item->sale_amount) }}</bdi></dd></div>
            <div><dt>{{ __('visa_request_ui.fields.cost_amount') }}</dt><dd><bdi dir="ltr">{{ $money($item->cost_amount) }}</bdi></dd></div>
            @if($profit !== null)
                <div>
                    <dt>{{ __('visa_request_ui.profit') }}</dt>
                    <dd @if($profit < 0) class="text-danger" @endif data-record-profit><bdi dir="ltr">{{ $money(($profit < 0 ? '-' : '').$decimal(abs($profit))) }}</bdi>
                        @if($profit < 0)<span class="d-block small fw-medium" role="note"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{-- Escaped sentence; only the isolated amount markup is inserted. --}}{!! str_replace(e(':amount'), '<bdi dir="ltr">'.e($money($decimal(abs($profit)))).'</bdi>', e(__('visa_request_ui.loss_warning_detail'))) !!}</span>@endif
                    </dd>
                </div>
            @endif
            {{-- S15-VISA-FIN: a refundable rejection shows its refund pair beside the original sale and cost; one approved before the pair existed says so. --}}
            @if(($item->status ?? null) === 'rejected')
                @php($toCustomer = $thousandths($item->refund_to_customer ?? null))
                @php($fromSupplier = $thousandths($item->refund_from_supplier ?? null))
                @if($toCustomer === null || $fromSupplier === null)
                    <div><dt>{{ __('visa_request_ui.refund_title') }}</dt><dd class="text-body-secondary">{{ __('visa_request_ui.refund_unknown') }}</dd></div>
                @else
                    <div><dt>{{ __('visa_request_ui.fields.refund_to_customer') }}</dt><dd><bdi dir="ltr">{{ $money($item->refund_to_customer) }}</bdi></dd></div>
                    <div><dt>{{ __('visa_request_ui.fields.refund_from_supplier') }}</dt><dd><bdi dir="ltr">{{ $money($item->refund_from_supplier) }}</bdi></dd></div>
                    @php($refundResult = $fromSupplier - $toCustomer)
                    <div><dt>{{ __('visa_request_ui.refund_result') }}</dt><dd @if($refundResult < 0) class="text-danger" @endif data-record-refund-result><bdi dir="ltr">{{ $money(($refundResult < 0 ? '-' : '').$decimal(abs($refundResult))) }}</bdi></dd></div>
                @endif
            @endif
        </dl>

        <h3 class="visa-request-group-title" id="request-group-notes">{{ __('visa_request_ui.detail_groups.notes') }}</h3>
        <p class="visa-request-notes mb-0" dir="auto" aria-labelledby="request-group-notes">{{ $item->initial_notes }}</p>
    </div>
</section>
