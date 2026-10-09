<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('staff.home') }} | Caesar CRM</title>
    <link rel="stylesheet" href="{{ asset('css/owner-preview.css').'?v='.substr(hash_file('sha256', public_path('css/owner-preview.css')), 0, 12) }}">
    <link rel="stylesheet" href="{{ asset('css/caesar-ui.css').'?v='.substr(hash_file('sha256', public_path('css/caesar-ui.css')), 0, 12) }}">
    <script src="{{ asset('js/owner-session.js').'?v='.substr(hash_file('sha256', public_path('js/owner-session.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/form-feedback.js').'?v='.substr(hash_file('sha256', public_path('js/form-feedback.js')), 0, 12) }}" defer></script>
</head>
<body class="runtime caesar-owner staff-workspace">
<a class="skip" href="#content">{{ __('owner_preview.skip') }}</a>
<header class="topbar">
    <a class="brand" href="{{ route('staff.home', ['lang' => $locale]) }}"><img class="brand-logo" src="{{ asset('ui/logo.webp') }}" width="60" height="60" alt="{{ __('owner_preview.brand') }}"><span dir="ltr">CRM</span></a>
    <nav class="header-tools" aria-label="{{ __('staff.home') }}">
        <a href="{{ route('staff.home', ['lang' => $locale]) }}"><x-owner-icon name="overview" />{{ __('staff.home') }}</a>
        <a href="{{ route('staff.sessions', ['lang' => $locale]) }}"><x-owner-icon name="sessions" />{{ __('owner.sessions') }}</a>
        <a href="{{ route(request()->route()->getName(), ['lang' => $locale === 'ar' ? 'en' : 'ar']) }}"><x-owner-icon name="language" />{{ $locale === 'ar' ? 'English' : 'العربية' }}</a>
        <form method="post" data-busy-form action="{{ route('staff.logout', ['lang' => $locale]) }}">@csrf<x-submit-button :label="__('owner.logout')" :busy-label="__('owner_ui.logging_out')" icon="logout" /></form>
    </nav>
</header>
<main id="content" tabindex="-1">
    <section id="idle-warning" class="idle-warning" role="alert" hidden
        data-status-url="{{ route('staff.session-status') }}" data-activity-url="{{ route('staff.activity') }}"
        data-login-url="{{ route('staff.login', ['lang' => $locale]) }}" data-error-message="{{ __('owner.status_failed') }}">
        <p>{{ __('owner.idle_warning') }}</p><button id="stay-active" type="button">{{ __('owner.stay_active') }}</button><p id="session-feedback" role="status"></p>
    </section>
    @if($errors->any())<div class="notice notice-error" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(session('status'))<p class="notice notice-success" role="status">{{ session('status') }}</p>@endif
    @yield('content')
</main>
</body>
</html>
