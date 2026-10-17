@extends('layouts.auth', [
    'authTitle' => __('onboarding.title'),
    'authLanguageUrl' => route(request()->routeIs('onboarding.login', 'onboarding.email.verify') ? request()->route()->getName() : 'onboarding.step', ['lang' => $locale === 'ar' ? 'en' : 'ar']),
])
@section('auth_head')
    <meta name="referrer" content="no-referrer">
@endsection
@section('auth_notice')
    <p class="notice" role="note">{{ __(app()->environment('staging') ? 'onboarding.staging_notice' : 'onboarding.local_notice') }}</p>
@endsection
@section('auth_actions')
    @unless(request()->routeIs('onboarding.login'))
        <form class="footer-action" method="post" action="{{ route('onboarding.logout', ['lang' => $locale]) }}" data-busy-form>
            @csrf
            <x-vuexy-submit :label="__('onboarding.logout')" :busy-label="__('staff_first_login.logging_out')" icon="logout" class="secondary" />
        </form>
    @endunless
@endsection
