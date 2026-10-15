<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}" class="layout-menu-fixed layout-compact" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $workspaceTitle }} | {{ __('caesar_ui.brand') }}</title>
    @foreach(['ui/vuexy/core.css', 'ui/vuexy/icons.css', 'css/vuexy-workspace.css'] as $sheet)
        <link rel="stylesheet" href="{{ asset($sheet).'?v='.substr(hash_file('sha256', public_path($sheet)), 0, 12) }}">
    @endforeach
    @foreach(['owner-session.js', 'form-feedback.js'] as $script)
        <script src="{{ asset('js/'.$script).'?v='.substr(hash_file('sha256', public_path('js/'.$script)), 0, 12) }}" defer></script>
    @endforeach
</head>
<body class="vuexy-workspace">
<a class="skip" href="#content">{{ __('caesar_ui.skip') }}</a>
<div class="layout-wrapper layout-content-navbar">
    <div class="layout-container">
        <aside id="layout-menu" class="layout-menu menu-vertical menu" aria-label="{{ __('owner_preview.navigation') }}">
            <a class="app-brand app-brand-link" href="{{ $workspaceHomeUrl }}">
                <img src="{{ asset('ui/vuexy/brand/logo.webp') }}" width="44" height="52" alt="{{ __('caesar_ui.brand') }}">
                <span class="app-brand-text">{{ __('caesar_ui.brand') }}</span>
            </a>
            <nav aria-label="{{ __('owner_preview.navigation') }}">@yield('workspace_menu')</nav>
        </aside>
        <div class="layout-page">
            <header class="layout-navbar navbar container-xxl">
                <a class="navbar-title" href="{{ $workspaceHomeUrl }}">{{ $workspaceArea }}</a>
                <div class="navbar-actions">
                    @yield('workspace_tools')
                    <a class="btn btn-outline-secondary" href="{{ $workspaceLanguageUrl }}" lang="{{ $locale === 'ar' ? 'en' : 'ar' }}">{{ $locale === 'ar' ? 'English' : 'العربية' }}</a>
                    <div class="workspace-identity"><strong>{{ $workspaceName }}</strong><span dir="ltr">{{ $workspaceUser->account_code }}</span></div>
                    <form id="workspace-logout" method="post" data-busy-form action="{{ route($workspaceRole.'.logout', ['lang' => $locale]) }}">@csrf<x-vuexy-submit :label="__('owner.logout')" :busy-label="__('owner_ui.logging_out')" icon="logout" /></form>
                </div>
            </header>
            <details class="workspace-mobile-menu container-xxl">
                <summary><i class="ti tabler-menu-2" aria-hidden="true"></i>{{ __('owner_preview.menu') }}<i class="ti tabler-chevron-down" aria-hidden="true"></i></summary>
                <nav aria-label="{{ __('owner_preview.navigation') }}">@yield('workspace_menu')</nav>
            </details>
            <div class="content-wrapper">
                <main class="container-xxl flex-grow-1 container-p-y" id="content" tabindex="-1">
                    <section id="idle-warning" class="alert alert-warning" role="alert" hidden
                        data-status-url="{{ route($workspaceRole.'.session-status') }}" data-activity-url="{{ route($workspaceRole.'.activity') }}"
                        data-login-url="{{ route('login', ['lang' => $locale]) }}" data-error-message="{{ __('owner.status_failed') }}">
                        <p>{{ __('owner.idle_warning') }}</p><button class="btn btn-primary" id="stay-active" type="button">{{ __('owner.stay_active') }}</button><p id="session-feedback" role="status"></p>
                    </section>
                    @if($errors->any())<div class="alert alert-danger" role="alert" tabindex="-1" data-error-summary><strong>{{ __('owner_ui.check_fields') }}</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                    @if(session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif
                    @yield('content')
                </main>
                <footer class="content-footer container-xxl"><small>{{ __('caesar_ui.copyright', ['year' => now()->year]) }}</small></footer>
            </div>
        </div>
    </div>
</div>
</body>
</html>
