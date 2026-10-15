@props(['label', 'busyLabel', 'icon' => 'circle-check'])
<button type="submit" {{ $attributes->class(['btn', 'btn-primary', 'submit-button']) }} data-submit-button data-busy-label="{{ $busyLabel }}">
    <i class="ti tabler-{{ $icon }}" data-submit-icon aria-hidden="true"></i>
    <span class="submit-spinner" data-submit-spinner aria-hidden="true" hidden></span>
    <span data-submit-label>{{ $label }}</span>
</button>
<span class="sr-only" data-submit-status role="status" aria-live="polite"></span>
