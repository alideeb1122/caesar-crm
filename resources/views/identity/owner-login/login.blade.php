@extends('identity.owner-login.layout')
@section('content')
<h1>{{ __('vuexy.welcome') }}</h1>
<p>{{ __('vuexy.intro') }}</p>
<form method="post" data-busy-form action="{{ route('login', ['lang' => $locale]) }}">
    @csrf
    <div class="field"><label for="account_code">{{ __('login.account_code') }}</label><div class="input-wrap"><i class="ti tabler-user" aria-hidden="true"></i><input id="account_code" name="account_code" dir="ltr" autocomplete="username" maxlength="64" value="{{ $accountCode }}" required autofocus></div></div>
    <div class="field"><label for="password">{{ __('login.password') }}</label><div class="input-wrap"><i class="ti tabler-lock" aria-hidden="true"></i><input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required aria-describedby="password-autofill-hint"><button class="icon-button" type="button" data-password-toggle="password" aria-controls="password" aria-label="{{ __('ui_reference.show_password') }}" data-show-label="{{ __('ui_reference.show_password') }}" data-hide-label="{{ __('ui_reference.hide_password') }}" aria-pressed="false" hidden><i class="ti tabler-eye" aria-hidden="true"></i></button></div><p class="small text-body-secondary" id="password-autofill-hint">{{ __('login.autofill_hint') }}</p></div>
    <label class="remember"><input name="remember" type="checkbox" value="1"> {{ __('login.remember') }}</label>
    <x-vuexy-submit :label="__('vuexy.sign_in')" :busy-label="__('staff_first_login.checking')" :icon="$locale === 'ar' ? 'arrow-left' : 'arrow-right'" />
</form>
<p><a href="{{ route('password.forgot', ['lang' => $locale]) }}">{{ __('password_recovery.forgot_link') }}</a></p>
<p class="small text-body-secondary">{{ __('vuexy.setup_hint') }}</p>
@endsection
