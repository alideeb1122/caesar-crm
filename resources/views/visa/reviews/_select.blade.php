{{--
    Field selection, notes and reason for a return or a reject. $prefix keeps IDs unique per form; after a failed post the
    form's own old reason, selection and notes are redrawn. Attachments are deliberately not offered (not correctable yet).
--}}
@php
    $mine = ($old['command'] ?? null) === $command;
    $selected = $mine ? $old['select'] : [];
    // Change review passes its own fields (with the status) and their labels; entry review uses the defaults.
    $selectFields ??= \App\Visa\VisaRequestInput::FIELDS;
    $label = $selectLabel ?? fn (string $field): string => __('visa_request_ui.fields.'.($field === 'passports' ? 'passport_lines' : $field));
@endphp
<fieldset class="mb-4" aria-describedby="{{ $prefix }}-fields-error">
    <legend class="form-label fs-6">{{ __('visa_review_ui.select_fields') }}</legend>
    <div class="visa-request-choices mb-2">
        @foreach($selectFields as $field)
            <div class="visa-request-choice">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="select[]" value="{{ $field }}" id="{{ $prefix }}-select-{{ $field }}" @checked(in_array($field, $selected, true))>
                    <label class="form-check-label" for="{{ $prefix }}-select-{{ $field }}">{{ $label($field) }}</label>
                </div>
                <label class="visually-hidden" for="{{ $prefix }}-note-{{ $field }}">{{ __('visa_review_ui.field_note', ['field' => $label($field)]) }}</label>
                <textarea class="form-control form-control-sm mt-1 @if($mine && $errors->has('fields.'.$field)) is-invalid @endif" rows="1" name="notes[{{ $field }}]" id="{{ $prefix }}-note-{{ $field }}" dir="auto" placeholder="{{ __('visa_review_ui.note') }}">{{ $mine ? ($old['notes'][$field] ?? '') : '' }}</textarea>
                @if($mine && $errors->has('fields.'.$field))<p class="invalid-feedback d-block mb-0">@foreach($errors->get('fields.'.$field) as $message)<span class="d-block">{{ $message }}</span>@endforeach</p>@endif
            </div>
        @endforeach
    </div>
    <p id="{{ $prefix }}-fields-error" class="invalid-feedback d-block" @if(! ($mine && $errors->has('fields'))) hidden @endif>@if($mine)@foreach($errors->get('fields') as $message)<span class="d-block">{{ $message }}</span>@endforeach @endif</p>
    <p class="form-text mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_review_ui.attachments_not_correctable') }}</p>
</fieldset>
<div class="mb-4">
    <label class="form-label" for="{{ $prefix }}-reason">{{ __('visa_review_ui.reason') }}</label>
    <textarea class="form-control @if($mine && $errors->has('reason')) is-invalid @endif" id="{{ $prefix }}-reason" name="reason" rows="3" required dir="auto" aria-describedby="{{ $prefix }}-reason-error">{{ $mine ? ($old['reason'] ?? '') : '' }}</textarea>
    <p id="{{ $prefix }}-reason-error" class="invalid-feedback d-block" @if(! ($mine && $errors->has('reason'))) hidden @endif>@if($mine)@foreach($errors->get('reason') as $message)<span class="d-block">{{ $message }}</span>@endforeach @endif</p>
</div>
