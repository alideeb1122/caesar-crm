@extends('layouts.auth', [
    'authTitle' => __('staff_first_login.title'),
    'authBodyClass' => 'staff-first-login',
    'authLanguageUrl' => route(request()->routeIs('staff-first-login.step') ? 'staff-first-login.step' : (request()->routeIs('staff-first-login.email.verify') ? 'staff-first-login.email.verify' : 'staff-first-login.login'), ['lang' => $locale === 'ar' ? 'en' : 'ar']),
])
@section('auth_head')
    <link rel="stylesheet" href="{{ asset('css/onboarding.css') }}?v={{ hash_file('sha256', public_path('css/onboarding.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/staff-first-login.css') }}?v={{ hash_file('sha256', public_path('css/staff-first-login.css')) }}">
@endsection
@section('auth_notice')
    <p class="notice">{{ __('staff_first_login.notice') }}</p>
@endsection
@section('auth_actions')
    @if (request()->routeIs('staff-first-login.step'))
        <footer class="footer-action"><form method="post" action="{{ route('staff-first-login.logout', ['lang' => $locale]) }}" data-busy-form>@csrf
            <x-submit-button :label="__('staff_first_login.logout')" :busy-label="__('staff_first_login.logging_out')" icon="logout" class="secondary" />
        </form></footer>
    @endif
@endsection
