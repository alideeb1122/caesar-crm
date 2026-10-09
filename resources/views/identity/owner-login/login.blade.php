@extends('identity.owner-login.layout')
@section('content')
<h1>{{ __('login.title') }}</h1>
<p>{{ __('login.intro') }}</p>
<form method="post" action="{{ route('login', ['lang' => $locale]) }}">
    @csrf
    <label for="account_code">{{ __('login.account_code') }}</label>
    <input id="account_code" name="account_code" dir="ltr" autocomplete="username" maxlength="64" value="{{ $accountCode }}" required>
    <label for="password">{{ __('login.password') }}</label>
    <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required>
    <label class="remember"><input name="remember" type="checkbox" value="1"> {{ __('login.remember') }}</label>
    <button type="submit">{{ __('login.continue') }}</button>
</form>
<p><a href="{{ route('onboarding.login', ['lang' => $locale]) }}">{{ __('login.first_activation') }}</a></p>
<p><a href="{{ route('staff-first-login.login', ['lang' => $locale]) }}">{{ __('staff_first_login.title') }}</a></p>
<p><a href="{{ route('staff.login', ['lang' => $locale]) }}">{{ __('staff.login_title') }}</a></p>
@endsection
