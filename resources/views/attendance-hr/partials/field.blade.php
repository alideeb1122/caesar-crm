@php
    // One labelled field of an HR form; a returned submission of the same intent keeps its value and shows its error inline.
    $id = 'attendance-hr-'.$form['command'].'-'.$name;
    $invalid = $form['old'] !== [] && $commandErrors->has($name);
    $value = $form['old'] !== [] ? ($form['old'][$name] ?? '') : ($value ?? '');
    $describedBy = trim(($help ?? null ? $id.'-help ' : '').($invalid ? $id.'-error' : ''));
@endphp
<div class="mb-4">
    <label class="form-label" for="{{ $id }}">{{ $label }}</label>
    @if(($kind ?? 'time') === 'reason')
        <textarea class="form-control{{ $invalid ? ' is-invalid' : '' }}" id="{{ $id }}" name="{{ $name }}" rows="3" maxlength="1000" required dir="auto"
            @if($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if($invalid) aria-invalid="true" @endif>{{ $value }}</textarea>
    @else
        <input class="form-control{{ $invalid ? ' is-invalid' : '' }}" id="{{ $id }}" type="datetime-local" step="1" name="{{ $name }}" value="{{ $value }}" dir="ltr"
            @if($required ?? true) required @endif @if($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if($invalid) aria-invalid="true" @endif>
    @endif
    @if($help ?? null)<div class="form-text" id="{{ $id }}-help">{{ $help }}</div>@endif
    @if($invalid)<div class="invalid-feedback" id="{{ $id }}-error">{{ $commandErrors->first($name) }}</div>@endif
</div>
