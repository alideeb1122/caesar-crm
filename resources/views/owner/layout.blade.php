<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $pageTitle ?? ($current === 'departments' ? __('owner_departments.title') : ($current === 'sessions' ? __('owner.sessions') : __('owner_preview.'.($current === 'overview' ? 'title' : $current)))) }} | Caesar CRM</title>
    <x-reference-styles />
    <script src="{{ asset('js/reference-navigation.js').'?v='.substr(hash_file('sha256', public_path('js/reference-navigation.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/owner-session.js').'?v='.substr(hash_file('sha256', public_path('js/owner-session.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/form-feedback.js').'?v='.substr(hash_file('sha256', public_path('js/form-feedback.js')), 0, 12) }}" defer></script>
</head>
<body class="reference-runtime">
<a class="skip" href="#content">{{ __('owner_preview.skip') }}</a>
<div class="workspace">
    <nav class="rail" aria-label="{{ __('owner_preview.navigation') }}">
        <a class="brand" href="{{ $overviewUrl }}"><img src="{{ asset('ui-reference/assets/logo.webp') }}" width="50" height="48" alt="{{ __('owner_preview.brand') }}"><span>CRM</span></a>
        <hr>
        <div class="rail-options">@include('owner.partials.reference-navigation')</div>
        <details class="rail-more">
            <summary class="icon-button" aria-label="{{ __('owner_preview.menu') }}"><x-reference-icon name="bars" /><span>{{ __('owner_preview.menu') }}</span></summary>
            <div class="rail-more-panel">@include('owner.partials.reference-navigation')
                <form method="post" data-busy-form action="{{ route('owner.logout', ['lang' => $locale]) }}">@csrf<x-submit-button :label="__('owner.logout')" :busy-label="__('owner_ui.logging_out')" icon="logout" /></form>
            </div>
        </details>
        <div class="spacer"></div>
        <form class="rail-logout" method="post" data-busy-form action="{{ route('owner.logout', ['lang' => $locale]) }}">
            @csrf
            <button class="icon-button" id="signout" type="submit" aria-label="{{ __('owner.logout') }}" title="{{ __('owner.logout') }}" data-submit-button data-busy-label="{{ __('owner_ui.logging_out') }}"><x-reference-icon name="sign-out-alt" data-submit-icon /><span class="submit-spinner" data-submit-spinner aria-hidden="true" hidden></span><span class="sr-only" data-submit-label>{{ __('owner.logout') }}</span></button>
            <span class="sr-only" data-submit-status role="status" aria-live="polite"></span>
        </form>
    </nav>
    <span id="rail-tip" role="tooltip"></span>
    <header class="topbar">
        <div class="topbar-title"><strong>{{ __('ui_reference.owner_workspace') }}</strong></div>
        <div class="topbar-actions">
            <a class="language" href="{{ $languageUrl ?? route(request()->route()->getName(), [...request()->route()->parameters(), 'lang' => $locale === 'ar' ? 'en' : 'ar']) }}" lang="{{ $locale === 'ar' ? 'en' : 'ar' }}">{{ $locale === 'ar' ? 'English' : 'العربية' }}</a>
            <a class="icon-button notification-bell" href="{{ $workspaceUrls['notifications'] }}" aria-label="{{ __('owner_ui.notification_unavailable') }}" title="{{ __('owner_preview.notifications') }}" @if($current === 'notifications') aria-current="page" @endif><x-reference-icon name="bell" /></a>
            @php($ownerName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar))
            <span class="avatar" title="{{ $ownerName }} · {{ $owner->account_code }}"><span aria-hidden="true">{{ mb_substr($ownerName, 0, 1) }}</span><span class="sr-only">{{ __('caesar_ui.signed_in_as').' '.$ownerName.' · '.$owner->account_code }}</span></span>
        </div>
    </header>
    <main class="owner-content" id="content" tabindex="-1">
        <section id="idle-warning" class="idle-warning" role="alert" hidden
            data-status-url="{{ route('owner.session-status') }}" data-activity-url="{{ route('owner.activity') }}"
            data-login-url="{{ route('login', ['lang' => $locale]) }}" data-error-message="{{ __('owner.status_failed') }}">
            <p>{{ __('owner.idle_warning') }}</p><button class="button" id="stay-active" type="button">{{ __('owner.stay_active') }}</button><p id="session-feedback" role="status"></p>
        </section>
        @if($errors->any())<div class="notice notice-error" role="alert"><x-owner-icon name="error" /><div><strong>{{ __('owner_ui.check_fields') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div></div>@endif
        @if(session('status'))<div class="notice notice-success" role="status"><x-owner-icon name="success" /><p>{{ session('status') }}</p></div>@endif
        @yield('content')
    </main>
</div>
</body>
</html>
