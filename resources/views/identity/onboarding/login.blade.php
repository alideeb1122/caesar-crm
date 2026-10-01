@extends('identity.onboarding.layout')
@section('content')
<h1>{{ __('onboarding.title') }}</h1>
<form method="post" action="{{ route('onboarding.login', ['lang' => $locale]) }}">
    @csrf
    <label for="account_code">{{ __('onboarding.account_code') }}</label>
    <input id="account_code" name="account_code" type="text" dir="ltr" autocomplete="username" maxlength="64" required>
    <label for="password">{{ __('onboarding.password') }}</label>
    <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required>
    <button type="submit">{{ __('onboarding.signin') }}</button>
</form>
@endsection
