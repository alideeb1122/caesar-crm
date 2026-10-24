{{--
    One in-place searchable choice (WAI-ARIA combobox + listbox). The visible input has no name: only the hidden
    request-{field} input in the POST form carries the chosen ID, and the script clears it as soon as the text changes.
--}}
<div class="visa-request-combo" data-combo="{{ $kind }}" data-field="{{ $field }}" data-min="{{ $kind === 'supplier' ? 2 : 0 }}" @if($kind === 'service') data-route="{{ $row && (int) $row->requires_transport_route === 1 ? '1' : '0' }}" @endif>
    {{-- $supplierRequired: the new-request form, where a supplier (catalog or other name) is required; corrections keep history. --}}
    <label class="form-label" for="choice-{{ $kind }}">{{ __('visa_request_ui.kinds.'.$kind) }}@if($kind === 'supplier') <span class="badge {{ ($supplierRequired ?? false) ? 'bg-label-primary' : 'bg-label-secondary' }}">{{ __(($supplierRequired ?? false) ? 'visa_request_ui.supplier_or_other' : 'visa_request_ui.optional') }}</span>@endif</label>
    <div class="input-group input-group-merge">
        <span class="input-group-text"><i class="ti tabler-search" aria-hidden="true"></i></span>
        <input class="form-control" type="text" id="choice-{{ $kind }}" value="{{ $row ? $row->name_ar.(($row->name_en ?? '') !== '' ? ' — '.$row->name_en : '') : '' }}" maxlength="120"
            role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="choice-{{ $kind }}-list" aria-describedby="choice-{{ $kind }}-status" autocomplete="off" dir="auto" data-combo-input>
    </div>
    <p class="form-text mb-0" id="choice-{{ $kind }}-status" aria-live="polite" data-combo-status>{{ $kind === 'supplier' ? __('visa_request_ui.lookup_short') : '' }}</p>
    @if($row && $row->status !== 'active')<p class="text-danger small mb-0" data-combo-inactive><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_request_ui.inactive_choice') }}</p>@endif
    <ul class="list-group visa-request-listbox" id="choice-{{ $kind }}-list" role="listbox" aria-label="{{ __('visa_request_ui.kinds.'.$kind) }}" hidden data-combo-list></ul>
    <button type="button" class="btn btn-sm btn-outline-primary mt-2" hidden data-combo-more>{{ __('visa_request_ui.lookup_more') }}</button>
</div>
