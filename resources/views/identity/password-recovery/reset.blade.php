@extends('identity.password-recovery.layout', ['recoveryRoute' => 'password.reset'])
@php($resetToken = $resetToken ?? '')
@section('content')
<h1>{{ __('password_recovery.reset_title') }}</h1>
<p>{{ __('password_recovery.reset_intro') }}</p>
@if ($resetToken === '')
    <noscript><p class="notice">{{ __('password_recovery.reset_no_js') }} <a href="{{ route('password.forgot', ['lang' => $locale]) }}">{{ __('password_recovery.request_new') }}</a></p></noscript>
@endif
<p class="notice" role="status" data-recovery-missing hidden>{{ __('password_recovery.reset_missing') }} <a href="{{ route('password.forgot', ['lang' => $locale]) }}">{{ __('password_recovery.request_new') }}</a></p>
<form method="post" data-busy-form data-recovery-reset action="{{ route('password.update', ['lang' => $locale]) }}">
    @csrf
    <input type="hidden" id="token" name="token" value="{{ $resetToken }}">
    <div class="field"><label for="password">{{ __('password_recovery.new_password') }}</label><div class="input-wrap"><i class="ti tabler-lock" aria-hidden="true"></i><input id="password" name="password" type="password" autocomplete="new-password" maxlength="1024" aria-describedby="password-help" required @error('password') aria-invalid="true" @enderror><button class="icon-button" type="button" data-password-toggle="password" aria-controls="password" aria-label="{{ __('ui_reference.show_password') }}" data-show-label="{{ __('ui_reference.show_password') }}" data-hide-label="{{ __('ui_reference.hide_password') }}" aria-pressed="false" hidden><i class="ti tabler-eye" aria-hidden="true"></i></button></div><small id="password-help" class="form-text text-body-secondary">{{ __('password_recovery.password_help') }}</small></div>
    <div class="field"><label for="password_confirmation">{{ __('password_recovery.confirm_password') }}</label><div class="input-wrap"><i class="ti tabler-lock" aria-hidden="true"></i><input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" maxlength="1024" required @error('password_confirmation') aria-invalid="true" @enderror><button class="icon-button" type="button" data-password-toggle="password_confirmation" aria-controls="password_confirmation" aria-label="{{ __('ui_reference.show_password') }}" data-show-label="{{ __('ui_reference.show_password') }}" data-hide-label="{{ __('ui_reference.hide_password') }}" aria-pressed="false" hidden><i class="ti tabler-eye" aria-hidden="true"></i></button></div></div>
    <div class="field"><label for="recovery_code">{{ __('password_recovery.recovery_code') }}</label><div class="input-wrap"><i class="ti tabler-list-check" aria-hidden="true"></i><input id="recovery_code" name="recovery_code" dir="ltr" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="128" aria-describedby="recovery-code-help" @error('recovery_code') aria-invalid="true" @enderror></div><small id="recovery-code-help" class="form-text text-body-secondary">{{ __('password_recovery.recovery_code_help') }}</small></div>
    <x-vuexy-submit :label="__('password_recovery.reset_submit')" :busy-label="__('password_recovery.reset_busy')" />
</form>
<p><a href="{{ route('password.forgot', ['lang' => $locale]) }}">{{ __('password_recovery.request_new') }}</a> · <a href="{{ route('login', ['lang' => $locale]) }}">{{ __('password_recovery.back_to_login') }}</a></p>
@endsection
