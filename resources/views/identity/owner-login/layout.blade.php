@extends('layouts.auth', [
    'authTitle' => __('login.title'),
    'authLanguageUrl' => route(request()->route()->getName(), ['lang' => $locale === 'ar' ? 'en' : 'ar']),
])
@section('auth_head')
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <link rel="stylesheet" href="{{ asset('css/onboarding.css') }}">
@endsection
