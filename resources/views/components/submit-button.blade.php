@props(['label', 'busyLabel', 'icon' => 'save'])
<button type="submit" {{ $attributes->class(['submit-button']) }} data-submit-button data-busy-label="{{ $busyLabel }}">
    <x-owner-icon :name="$icon" data-submit-icon />
    <span class="submit-spinner" data-submit-spinner aria-hidden="true" hidden></span>
    <span data-submit-label>{{ $label }}</span>
</button>
<span class="sr-only" data-submit-status role="status" aria-live="polite"></span>
