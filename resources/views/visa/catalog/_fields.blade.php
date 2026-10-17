{{-- Shared create/edit fields. $value(field, default) returns safe old input first; every error is tied to its field. --}}
@php
    $describe = fn (string $field, ?string $help = null) => trim(($help ? $prefix.'-'.$field.'-help ' : '').($errors->has($field) ? $prefix.'-'.$field.'-error' : ''));
@endphp
@foreach(['name_ar' => 'rtl', 'name_en' => 'ltr'] as $field => $fieldDirection)
    <div class="mb-5">
        <label class="form-label" for="{{ $prefix }}-{{ $field }}">{{ __('visa_catalog.'.$field) }}</label>
        <input class="form-control @error($field) is-invalid @enderror" id="{{ $prefix }}-{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" dir="{{ $fieldDirection }}" lang="{{ $field === 'name_ar' ? 'ar' : 'en' }}" maxlength="120" autocomplete="off" @if($field === 'name_ar') required @endif
            aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}" @if($describe($field, $field === 'name_en' ? 'help' : null) !== '') aria-describedby="{{ $describe($field, $field === 'name_en' ? 'help' : null) }}" @endif>
        @if($field === 'name_en')<p id="{{ $prefix }}-name_en-help" class="form-text">{{ __('visa_catalog.name_en_help') }}</p>@endif
        @error($field)<p id="{{ $prefix }}-{{ $field }}-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
    </div>
@endforeach
<div class="mb-5">
    <label class="form-label" for="{{ $prefix }}-status">{{ __('visa_catalog.status') }}</label>
    <select class="form-select @error('status') is-invalid @enderror" id="{{ $prefix }}-status" name="status" required aria-invalid="{{ $errors->has('status') ? 'true' : 'false' }}" @if($describe('status', $parentInactive ? 'help' : null) !== '') aria-describedby="{{ $describe('status', $parentInactive ? 'help' : null) }}" @endif>
        @foreach(['active', 'inactive'] as $status)
            <option value="{{ $status }}" @selected((string) $value('status', $parentInactive ? 'inactive' : 'active') === $status)>{{ __('visa_catalog.statuses.'.$status) }}</option>
        @endforeach
    </select>
    @if($parentInactive)<p id="{{ $prefix }}-status-help" class="form-text text-warning">{{ __('visa_catalog.country_inactive_help') }}</p>@endif
    @error('status')<p id="{{ $prefix }}-status-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
</div>
<div class="mb-5">
    <label class="form-label" for="{{ $prefix }}-display_order">{{ __('visa_catalog.display_order') }}</label>
    <input class="form-control @error('display_order') is-invalid @enderror" id="{{ $prefix }}-display_order" name="display_order" type="number" inputmode="numeric" min="0" max="65535" step="1" required dir="ltr" value="{{ $value('display_order', '0') }}"
        aria-invalid="{{ $errors->has('display_order') ? 'true' : 'false' }}" aria-describedby="{{ $describe('display_order', 'help') }}">
    <p id="{{ $prefix }}-display_order-help" class="form-text">{{ __('visa_catalog.order_help') }}</p>
    @error('display_order')<p id="{{ $prefix }}-display_order-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
</div>
@if($kind === 'service')
    {{-- No default: the backend requires an explicit 0/1 choice. --}}
    <fieldset class="mb-5" aria-describedby="{{ $describe('requires_transport_route', 'help') }}" @if($errors->has('requires_transport_route')) aria-invalid="true" @endif>
        <legend class="form-label fs-6">{{ __('visa_catalog.requires_transport_route') }}</legend>
        <p id="{{ $prefix }}-requires_transport_route-help" class="form-text mt-0">{{ __('visa_catalog.route_help') }}</p>
        @foreach(['1', '0'] as $choice)
            <div class="form-check">
                <input class="form-check-input @error('requires_transport_route') is-invalid @enderror" type="radio" id="{{ $prefix }}-route-{{ $choice }}" name="requires_transport_route" value="{{ $choice }}" required @checked((string) $value('requires_transport_route') === $choice)>
                <label class="form-check-label" for="{{ $prefix }}-route-{{ $choice }}"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_catalog.route_values.'.$choice) }}</label>
            </div>
        @endforeach
        @error('requires_transport_route')<p id="{{ $prefix }}-requires_transport_route-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
    </fieldset>
@endif
