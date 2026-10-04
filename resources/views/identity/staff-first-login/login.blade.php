@extends('identity.staff-first-login.layout')
@section('content')
<h1 class="icon-label"><x-owner-icon name="employees" />{{ __('staff_first_login.title') }}</h1>
<p>{{ __('staff_first_login.instructions') }}</p>
<form method="post" action="{{ route('staff-first-login.login', ['lang' => $locale]) }}" data-busy-form>
    @csrf
    <label for="account_code">{{ __('staff_first_login.account_code') }}</label>
    <input id="account_code" name="account_code" type="text" dir="ltr" autocomplete="username" maxlength="64" required>
    <label for="password">{{ __('staff_first_login.password') }}</label>
    <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required>
    <x-submit-button :label="__('staff_first_login.continue')" :busy-label="__('staff_first_login.checking')" icon="arrow" />
</form>
@endsection
