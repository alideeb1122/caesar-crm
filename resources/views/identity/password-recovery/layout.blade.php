@extends('layouts.auth', [
    'authTitle' => $recoveryTitle ?? __('password_recovery.title'),
    'authBodyClass' => 'password-recovery',
    'authLanguageUrl' => route($recoveryRoute, ['lang' => $locale === 'ar' ? 'en' : 'ar']),
])
@section('auth_head')
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
@endsection
@section('scripts')
<link rel="stylesheet" href="{{ asset('css/password-recovery.css').'?v='.substr(hash_file('sha256', public_path('css/password-recovery.css')), 0, 12) }}">
<script src="{{ asset('js/password-recovery.js').'?v='.substr(hash_file('sha256', public_path('js/password-recovery.js')), 0, 12) }}" defer></script>
@endsection
