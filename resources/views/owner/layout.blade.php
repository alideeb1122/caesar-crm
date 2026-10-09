<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $pageTitle ?? ($current === 'departments' ? __('owner_departments.title') : ($current === 'sessions' ? __('owner.sessions') : __('owner_preview.'.($current === 'overview' ? 'title' : $current)))) }} | Caesar CRM</title>
    <link rel="stylesheet" href="{{ asset('css/owner-preview.css').'?v='.substr(hash_file('sha256', public_path('css/owner-preview.css')), 0, 12) }}">
    <link rel="stylesheet" href="{{ asset('css/caesar-ui.css').'?v='.substr(hash_file('sha256', public_path('css/caesar-ui.css')), 0, 12) }}">
    <script src="{{ asset('js/owner-navigation.js').'?v='.substr(hash_file('sha256', public_path('js/owner-navigation.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/owner-session.js').'?v='.substr(hash_file('sha256', public_path('js/owner-session.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/form-feedback.js').'?v='.substr(hash_file('sha256', public_path('js/form-feedback.js')), 0, 12) }}" defer></script>
</head>
<body class="runtime caesar-owner">
    <a class="skip" href="#content">{{ __('owner_preview.skip') }}</a>
    <header class="topbar">
        <div class="brand"><img class="brand-logo" src="{{ asset('ui/logo.webp') }}" alt=""><span class="brand-name">{{ __('owner_preview.brand') }} <span dir="ltr">CRM</span></span></div>
        <div class="header-tools">
            @isset($owner)
                @php($ownerName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar))
                <p class="topbar-identity"><span class="sr-only">{{ __('caesar_ui.signed_in_as') }}</span><strong>{{ $ownerName }}</strong> <span dir="ltr">{{ $owner->account_code }}</span></p>
            @endisset
            @include('owner.partials.header-tools', ['languageUrl' => $languageUrl ?? route(request()->route()->getName(), [...request()->route()->parameters(), 'lang' => $locale === 'ar' ? 'en' : 'ar'])])
            <form method="post" data-busy-form action="{{ route('owner.logout', ['lang' => $locale]) }}">@csrf<x-submit-button :label="__('owner.logout')" :busy-label="__('owner_ui.logging_out')" icon="logout" /></form>
        </div>
    </header>
    <details class="mobile-navigation">
        <summary><span class="burger" aria-hidden="true"></span>{{ __('owner_preview.menu') }}<span class="mobile-current">{{ __($current === 'departments' ? 'owner_departments.title' : ($current === 'sessions' ? 'owner.sessions' : 'owner_preview.'.$current)) }}</span></summary>
        <div class="mobile-navigation-panel">@include('owner.partials.navigation')</div>
    </details>
    <div class="shell">
        <aside class="sidebar">
            <button class="rail-toggle" type="button" aria-label="{{ __('owner_ui.navigation_toggle') }}" aria-expanded="false" aria-controls="desktop-menu"><x-owner-icon name="menu" /></button>
            <p class="workspace">{{ __('owner_preview.workspace') }}</p>
            <p class="owner-role">{{ __('owner_preview.role') }}</p>
            <div class="desktop-navigation"><div id="desktop-menu">@include('owner.partials.navigation')</div></div>
        </aside>
        <main id="content" tabindex="-1">
            <section id="idle-warning" class="idle-warning" role="alert" hidden
                data-status-url="{{ route('owner.session-status') }}" data-activity-url="{{ route('owner.activity') }}"
                data-login-url="{{ route('login', ['lang' => $locale]) }}" data-error-message="{{ __('owner.status_failed') }}">
                <p>{{ __('owner.idle_warning') }}</p>
                <button id="stay-active" type="button">{{ __('owner.stay_active') }}</button>
                <p id="session-feedback" role="status"></p>
            </section>
            @if($errors->any())<div class="notice notice-error" role="alert"><x-owner-icon name="error" /><div><strong>{{ __('owner_ui.check_fields') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div></div>@endif
            @if(session('status'))<div class="notice notice-success" role="status"><x-owner-icon name="success" /><p>{{ session('status') }}</p></div>@endif
            @yield('content')
        </main>
    </div>
</body>
</html>
