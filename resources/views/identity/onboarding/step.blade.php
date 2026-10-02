@extends('identity.onboarding.layout')
@section('content')
@if($phase === 'password')
    <h1>{{ __('onboarding.change_password') }}</h1>
    <form method="post" action="{{ route('onboarding.password', ['lang' => $locale]) }}">
        @csrf
        <label for="temporary_password">{{ __('onboarding.temporary_password') }}</label>
        <input id="temporary_password" name="temporary_password" type="password" autocomplete="current-password" maxlength="1024" required>
        <label for="password">{{ __('onboarding.new_password') }}</label>
        <input id="password" name="password" type="password" autocomplete="new-password" minlength="15" maxlength="1024" required>
        <button type="submit">{{ __('onboarding.change_password') }}</button>
    </form>
@elseif($phase === 'email')
    <h1>{{ __('onboarding.email') }}</h1>
    <p>{{ __('onboarding.email_help') }}</p>
    <form method="post" action="{{ route('onboarding.email.request', ['lang' => $locale]) }}">
        @csrf
        <button type="submit">{{ __('onboarding.request_email') }}</button>
    </form>
    <p><a href="{{ route('onboarding.email.verify', ['lang' => $locale]) }}">{{ __('onboarding.verify_email') }}</a></p>
@elseif(in_array($phase, ['totp_none', 'totp_pending', 'totp_expired'], true))
    <h1>{{ __('onboarding.totp_title') }}</h1>
    @if($phase === 'totp_expired')<p role="alert">{{ __('onboarding.key_expired') }}</p>@endif
    @if($phase === 'totp_pending')
        <p>{{ __('onboarding.restart_help') }}</p>
        <form method="post" action="{{ route('onboarding.totp.confirm', ['lang' => $locale]) }}">
            @csrf
            @include('identity.onboarding.code-field')
            <button type="submit">{{ __('onboarding.confirm') }}</button>
        </form>
    @endif
    <form method="post" action="{{ route('onboarding.totp.begin', ['lang' => $locale]) }}">
        @csrf
        <button class="secondary" type="submit">{{ __($phase === 'totp_pending' ? 'onboarding.restart' : 'onboarding.begin') }}</button>
    </form>
@elseif($phase === 'totp_confirmed')
    <h1>{{ __('onboarding.lost_codes') }}</h1>
    <p>{{ __('onboarding.reissue_help') }}</p>
    <form method="post" action="{{ route('onboarding.totp.reissue', ['lang' => $locale]) }}">
        @csrf
        <label for="password">{{ __('onboarding.password') }}</label>
        <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required>
        @include('identity.onboarding.code-field')
        <button type="submit">{{ __('onboarding.reissue') }}</button>
    </form>
@elseif($phase === 'complete')
    <h1>{{ __('onboarding.complete') }}</h1>
    <p>{{ __('onboarding.complete_help') }}</p>
    <form method="post" action="{{ route('onboarding.activate', ['lang' => $locale]) }}">
        @csrf
        <button type="submit">{{ __('onboarding.activate') }}</button>
    </form>
@elseif($phase === 'totp_locked')
    <h1>{{ __('onboarding.totp_title') }}</h1>
    <p role="alert">{{ __('totp.locked') }}</p>
@else
    <h1>{{ __('onboarding.totp_title') }}</h1>
    <p role="alert">{{ __('onboarding.unavailable') }}</p>
@endif
@endsection
