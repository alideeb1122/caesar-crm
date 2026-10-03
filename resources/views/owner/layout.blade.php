<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $current === 'sessions' ? __('owner.sessions') : __('owner_preview.'.($current === 'overview' ? 'title' : $current)) }} | Caesar CRM</title>
    <link rel="stylesheet" href="{{ asset('css/owner-preview.css') }}">
    <script src="{{ asset('js/owner-navigation.js') }}" defer></script>
    <script src="{{ asset('js/owner-session.js') }}" defer></script>
</head>
<body class="runtime">
    @php
        $overviewUrl = route('owner.home', ['lang' => $locale]);
        $sessionsUrl = route('owner.sessions', ['lang' => $locale]);
        $workspaceUrls = [];
        foreach (array_merge(...array_values(config('owner_workspace'))) as $pageKey) {
            $workspaceUrls[$pageKey] = route('owner.page', ['page' => $pageKey, 'lang' => $locale]);
        }
    @endphp
    <a class="skip" href="#content">{{ __('owner_preview.skip') }}</a>
    <header class="topbar">
        <div class="brand">{{ __('owner_preview.brand') }} <span dir="ltr">CRM</span></div>
        <div class="header-tools">
            <a class="header-link" href="{{ $workspaceUrls['notifications'] }}">{{ __('owner_preview.notifications') }}</a>
            <nav class="languages" aria-label="{{ __('login.language') }}">
                @foreach(['ar' => 'العربية', 'en' => 'English'] as $language => $label)
                    <a href="{{ route(request()->route()->getName(), [...request()->route()->parameters(), 'lang' => $language]) }}" lang="{{ $language }}" @if($locale === $language) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <form method="post" action="{{ route('owner.logout', ['lang' => $locale]) }}">@csrf<button type="submit">{{ __('owner.logout') }}</button></form>
        </div>
    </header>
    <details class="mobile-navigation">
        <summary><span class="burger" aria-hidden="true"></span>{{ __('owner_preview.menu') }}<span class="mobile-current">{{ __($current === 'sessions' ? 'owner.sessions' : 'owner_preview.'.$current) }}</span></summary>
        <div class="mobile-navigation-panel">@include('owner.partials.navigation')</div>
    </details>
    <div class="shell">
        <aside class="sidebar">
            <p class="workspace">{{ __('owner_preview.workspace') }}</p>
            <p class="owner-role">{{ __('owner_preview.role') }}</p>
            <div class="desktop-navigation">@include('owner.partials.navigation')</div>
        </aside>
        <main id="content" tabindex="-1">
            <section id="idle-warning" class="idle-warning" role="alert" hidden
                data-status-url="{{ route('owner.session-status') }}" data-activity-url="{{ route('owner.activity') }}"
                data-login-url="{{ route('login', ['lang' => $locale]) }}" data-error-message="{{ __('owner.status_failed') }}">
                <p>{{ __('owner.idle_warning') }}</p>
                <button id="stay-active" type="button">{{ __('owner.stay_active') }}</button>
                <p id="session-feedback" role="status"></p>
            </section>
            @if($errors->any())<div class="notice" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
            @if(session('status'))<p class="notice" role="status">{{ session('status') }}</p>@endif
            @yield('content')
        </main>
    </div>
</body>
</html>
