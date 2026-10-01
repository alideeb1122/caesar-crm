@extends('identity.onboarding.layout')
@section('scripts')
<script src="{{ asset('js/onboarding-email-token.js') }}" defer></script>
@endsection
@section('content')
<h1>{{ __('onboarding.email') }}</h1>
<p id="token-help">{{ __('onboarding.token_help') }}</p>
<form method="post" action="{{ route('onboarding.email.verify', ['lang' => $locale]) }}">
    @csrf
    <label for="token">{{ __('onboarding.token') }}</label>
    <input id="token" name="token" type="text" dir="ltr" autocomplete="off" maxlength="128" aria-describedby="token-help" required>
    <button type="submit">{{ __('onboarding.verify_email') }}</button>
</form>
<p><a href="{{ route('onboarding.login', ['lang' => $locale]) }}">{{ __('onboarding.signin') }}</a></p>
@endsection
