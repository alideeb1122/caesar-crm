@extends('identity.onboarding.layout')
@section('content')
@if($phase === 'password')
    <h1>{{ __('onboarding.change_password') }}</h1>
    <form method="post" action="{{ route('onboarding.password', ['lang' => $locale]) }}" data-busy-form>
        @csrf
        <label for="temporary_password">{{ __('onboarding.temporary_password') }}</label>
        <input id="temporary_password" name="temporary_password" type="password" autocomplete="current-password" maxlength="1024" required>
        <label for="password">{{ __('onboarding.new_password') }}</label>
        <input id="password" name="password" type="password" autocomplete="new-password" minlength="15" maxlength="1024" required>
        <x-vuexy-submit :label="__('onboarding.change_password')" :busy-label="__('staff_first_login.saving')" />
    </form>
@elseif($phase === 'email')
    <h1>{{ __('onboarding.email') }}</h1>
    <p>{{ __('onboarding.email_help') }}</p>
    <form method="post" action="{{ route('onboarding.email.request', ['lang' => $locale]) }}" data-busy-form>
        @csrf
        <x-vuexy-submit :label="__('onboarding.request_email')" :busy-label="__('staff_first_login.requesting_email')" icon="mail" />
    </form>
    <p><a href="{{ route('onboarding.email.verify', ['lang' => $locale]) }}">{{ __('onboarding.verify_email') }}</a></p>
@elseif($phase === 'complete')
    <h1>{{ __('onboarding.complete') }}</h1>
    <p>{{ __('onboarding.complete_help') }}</p>
    <form method="post" action="{{ route('onboarding.activate', ['lang' => $locale]) }}" data-busy-form>
        @csrf
        <x-vuexy-submit :label="__('onboarding.activate')" :busy-label="__('staff_first_login.activating')" />
    </form>
@endif
@endsection
