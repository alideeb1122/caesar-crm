@extends('identity.staff-first-login.layout')
@section('scripts')
<script src="{{ asset('js/onboarding-email-token.js') }}?v={{ hash_file('sha256', public_path('js/onboarding-email-token.js')) }}" defer></script>
@endsection
@section('content')
<h1 class="icon-label"><x-owner-icon name="mail" />{{ __('staff_first_login.email') }}</h1>
<p id="token-help">{{ __('staff_first_login.token_help') }}</p>
<p>{{ __('staff_first_login.email_browser') }}</p>
<form method="post" action="{{ route('staff-first-login.email.verify', ['lang' => $locale]) }}" data-busy-form>
    @csrf
    <label for="token">{{ __('staff_first_login.token') }}</label>
    <input id="token" name="token" type="password" dir="ltr" autocomplete="off" maxlength="128" aria-describedby="token-help" required>
    <x-submit-button :label="__('staff_first_login.verify_email')" :busy-label="__('staff_first_login.verifying_email')" icon="success" />
</form>
<p><a class="icon-label" href="{{ route('staff-first-login.step', ['lang' => $locale]) }}"><x-owner-icon name="arrow" />{{ __('staff_first_login.back_to_setup') }}</a></p>
@endsection
