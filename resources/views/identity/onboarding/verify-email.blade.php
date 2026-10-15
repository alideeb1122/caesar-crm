@extends('identity.onboarding.layout')
@section('scripts')
<script src="{{ asset('js/onboarding-email-token.js').'?v='.substr(hash_file('sha256', public_path('js/onboarding-email-token.js')), 0, 12) }}" defer></script>
@endsection
@section('content')
<h1>{{ __('onboarding.email') }}</h1>
<p id="token-help">{{ __('onboarding.token_help') }}</p>
<form method="post" action="{{ route('onboarding.email.verify', ['lang' => $locale]) }}" data-busy-form>
    @csrf
    <label for="token">{{ __('onboarding.token') }}</label>
    <input id="token" name="token" type="password" dir="ltr" autocomplete="off" maxlength="128" aria-describedby="token-help" required>
    <x-vuexy-submit :label="__('onboarding.verify_email')" :busy-label="__('staff_first_login.verifying_email')" />
</form>
<p><a href="{{ route('login', ['lang' => $locale]) }}">{{ __('onboarding.signin') }}</a></p>
@endsection
