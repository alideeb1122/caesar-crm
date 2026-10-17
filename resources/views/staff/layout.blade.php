<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('staff.home') }} | Caesar CRM</title>
    <x-reference-styles />
    <script src="{{ asset('js/owner-session.js').'?v='.substr(hash_file('sha256', public_path('js/owner-session.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/form-feedback.js').'?v='.substr(hash_file('sha256', public_path('js/form-feedback.js')), 0, 12) }}" defer></script>
</head>
<body class="reference-runtime staff-workspace">
<a class="skip" href="#content">{{ __('owner_preview.skip') }}</a>
<div class="workspace">
<nav class="rail" aria-label="{{ __('owner_preview.navigation') }}">
    <a class="brand" href="{{ route('staff.home', ['lang' => $locale]) }}"><img src="{{ asset('ui-reference/assets/logo.webp') }}" width="50" height="48" alt="{{ __('owner_preview.brand') }}"></a>
    <hr>
    <div class="rail-options">
        <a class="icon-button {{ request()->routeIs('staff.home') ? 'active' : '' }}" @if(request()->routeIs('staff.home')) aria-current="page" @endif href="{{ route('staff.home', ['lang' => $locale]) }}" aria-label="{{ __('staff.home') }}" title="{{ __('staff.home') }}"><x-reference-icon name="home" /></a>
        <a class="icon-button {{ request()->routeIs('staff.sessions') ? 'active' : '' }}" @if(request()->routeIs('staff.sessions')) aria-current="page" @endif href="{{ route('staff.sessions', ['lang' => $locale]) }}" aria-label="{{ __('owner.sessions') }}" title="{{ __('owner.sessions') }}"><x-reference-icon name="laptop" /></a>
    </div>
</nav>
<header class="topbar">
    <div class="topbar-title"><strong>{{ __('staff.home') }}</strong></div>
    <div class="topbar-actions">
        <a class="language" href="{{ route(request()->route()->getName(), ['lang' => $locale === 'ar' ? 'en' : 'ar']) }}">{{ $locale === 'ar' ? 'English' : 'العربية' }}</a>
        <form method="post" data-busy-form action="{{ route('staff.logout', ['lang' => $locale]) }}">@csrf<button class="icon-button" type="submit" aria-label="{{ __('owner.logout') }}" title="{{ __('owner.logout') }}" data-submit-button data-busy-label="{{ __('owner_ui.logging_out') }}"><x-reference-icon name="sign-out-alt" data-submit-icon /><span class="submit-spinner" data-submit-spinner aria-hidden="true" hidden></span><span class="sr-only" data-submit-label>{{ __('owner.logout') }}</span></button><span class="sr-only" data-submit-status role="status" aria-live="polite"></span></form>
    </div>
</header>
<main class="owner-content" id="content" tabindex="-1">
    <section id="idle-warning" class="idle-warning" role="alert" hidden
        data-status-url="{{ route('staff.session-status') }}" data-activity-url="{{ route('staff.activity') }}"
        data-login-url="{{ route('staff.login', ['lang' => $locale]) }}" data-error-message="{{ __('owner.status_failed') }}">
        <p>{{ __('owner.idle_warning') }}</p><button class="button" id="stay-active" type="button">{{ __('owner.stay_active') }}</button><p id="session-feedback" role="status"></p>
    </section>
    @if($errors->any())<div class="notice notice-error" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(session('status'))<p class="notice notice-success" role="status">{{ session('status') }}</p>@endif
    @yield('content')
</main>
</div>
</body>
</html>
