@extends('identity.owner-login.layout')
@section('content')
<h1 class="icon-label"><x-owner-icon name="employees" />{{ __('staff.login_title') }}</h1>
<p>{{ __('staff.login_help') }}</p>
<form method="post" data-busy-form action="{{ route('staff.login', ['lang' => $locale]) }}">
    @csrf
    <label class="field" for="account_code"><span>{{ __('login.account_code') }}</span><div class="input-wrap"><x-reference-icon name="user" /><input id="account_code" name="account_code" dir="ltr" autocomplete="username" maxlength="64" value="{{ $accountCode }}" required></div></label>
    <label class="field" for="password"><span>{{ __('login.password') }}</span><div class="input-wrap"><x-reference-icon name="lock" /><input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required><x-reference-password /></div></label>
    <label class="remember"><input name="remember" type="checkbox" value="1"> {{ __('login.remember') }}</label>
    <x-submit-button :label="__('login.continue')" :busy-label="__('staff_first_login.checking')" />
</form>
<p><a href="{{ route('staff-first-login.login', ['lang' => $locale]) }}">{{ __('staff_first_login.title') }}</a></p>
<p><a href="{{ route('login', ['lang' => $locale]) }}">{{ __('staff.owner_login') }}</a></p>
@endsection
