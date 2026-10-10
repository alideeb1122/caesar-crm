@props(['id' => 'password'])
<button class="icon-button" type="button" data-password-toggle="{{ $id }}" aria-controls="{{ $id }}" aria-label="{{ __('ui_reference.show_password') }}" data-show-label="{{ __('ui_reference.show_password') }}" data-hide-label="{{ __('ui_reference.hide_password') }}" aria-pressed="false" hidden><x-reference-icon name="eye" /></button>
