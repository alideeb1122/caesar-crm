{{-- One recorded entry value, display only and escaped. Catalog IDs are shown by name ($names = [ar, en]), never as raw IDs. --}}
@php
    $labels = ['request_mode' => 'modes', 'payment_status' => 'payment_statuses', 'customer_type' => 'customer_types', 'cash_location' => 'cash_locations', 'cash_method' => 'cash_method_options', 'cash_channel' => 'cash_channels'];
@endphp
@if(($files ?? null) !== null)
    {{-- A file set: its recorded file rows (names, scan state, scoped download), never raw IDs. --}}
    @include('visa.requests._file_items', ['files' => $files, 'publicId' => $item->public_id, 'keep' => null])
@else
@if($value === null || $value === '' || $value === [])
    <span class="text-body-secondary">{{ __('visa_review_ui.empty_value') }}</span>
@elseif($field === 'passports')
    <ol class="mb-0 visa-request-travelers">@foreach((array) $value as $passport)<li dir="ltr">{{ $passport }}</li>@endforeach</ol>
@elseif(isset(\App\Visa\HeadVisaReviews::CATALOG[$field]))
    @if(($names ?? null) !== null)@include('visa.requests._names', ['ar' => $names[0], 'en' => $names[1]])@if($names[2] ?? false)<span class="d-block small text-body-secondary">{{ __('visa_review_ui.current_catalog_name') }}</span>@endif @else<span class="text-body-secondary">—</span>@endif
@elseif(isset($labels[$field]) && is_string($value) && \Illuminate\Support\Facades\Lang::has('visa_request_ui.'.$labels[$field].'.'.$value))
    {{ __('visa_request_ui.'.$labels[$field].'.'.$value) }}
@elseif($field === 'initial_notes')
    <span class="visa-request-notes" dir="auto">{{ $value }}</span>
@else
    <span dir="auto">{{ is_scalar($value) ? $value : '—' }}</span>
@endif
@endif
