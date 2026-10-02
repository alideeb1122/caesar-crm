@extends('identity.owner-login.layout')
@section('content')
<h1>{{ __('login.verify_title') }}</h1>
<p>{{ __('login.verify_help') }}</p>
<form method="post" action="{{ route('login.verify', ['lang' => $locale]) }}">
    @csrf
    <label for="code">{{ __('login.code') }}</label>
    <input id="code" name="code" dir="ltr" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required>
    <button type="submit">{{ __('login.sign_in') }}</button>
</form>
<details>
    <summary>{{ __('login.use_recovery') }}</summary>
    <p>{{ __('login.recovery_warning') }}</p>
    <form method="post" action="{{ route('login.recovery', ['lang' => $locale]) }}">
        @csrf
        <label for="recovery_code">{{ __('login.recovery_code') }}</label>
        <input id="recovery_code" name="recovery_code" dir="ltr" autocomplete="off" pattern="[a-f0-9]{32}" minlength="32" maxlength="32" required>
        <button type="submit">{{ __('login.sign_in') }}</button>
    </form>
</details>
<p><a href="{{ route('login', ['lang' => $locale]) }}">{{ __('login.restart') }}</a></p>
@endsection
