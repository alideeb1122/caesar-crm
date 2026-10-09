@extends('layouts.auth', [
    'authTitle' => __('onboarding.title'),
    'authLanguageUrl' => route(request()->routeIs('onboarding.login', 'onboarding.email.verify') ? request()->route()->getName() : 'onboarding.step', ['lang' => $locale === 'ar' ? 'en' : 'ar']),
])
@section('auth_head')
    <meta name="referrer" content="no-referrer">
    <link rel="stylesheet" href="{{ asset('css/onboarding.css') }}">
@endsection
@section('auth_notice')
    <p class="notice" role="note">{{ __(app()->environment('staging') ? 'onboarding.staging_notice' : 'onboarding.local_notice') }}</p>
@endsection
@section('auth_actions')
    @unless(request()->routeIs('onboarding.login'))
        <form class="footer-action" method="post" action="{{ route('onboarding.logout', ['lang' => $locale]) }}">
            @csrf
            <button class="secondary" type="submit">{{ __('onboarding.logout') }}</button>
        </form>
    @endunless
@endsection
