{{-- One recorded change value, display only and escaped: the operational status by its translated name, every entry field as in entry reviews. --}}
@if(($files ?? null) !== null)
    {{-- A file set: its recorded file rows (names, scan state, scoped download), never raw IDs. --}}
    @include('visa.requests._file_items', ['files' => $files, 'publicId' => $item->public_id, 'keep' => null])
@else
@if($field === 'status')
    @if(is_string($value) && \Illuminate\Support\Facades\Lang::has('visa_request_ui.statuses.'.$value)){{ __('visa_request_ui.statuses.'.$value) }}@else<span dir="auto">{{ is_scalar($value) ? $value : '—' }}</span>@endif
@else
    @include('visa.reviews._value', ['field' => $field, 'value' => $value, 'names' => $names ?? null])
@endif
@endif
