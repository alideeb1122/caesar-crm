@php($otherLocale = $locale === 'ar' ? 'en' : 'ar')
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}" class="layout-wide customizer-hide" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @yield('auth_head')
    <title>{{ $authTitle }} | {{ __('caesar_ui.brand') }}</title>
    @foreach(['core.css', 'page-auth.css', 'icons.css'] as $sheet)
        <link rel="stylesheet" href="{{ asset('ui/vuexy/'.$sheet).'?v='.substr(hash_file('sha256', public_path('ui/vuexy/'.$sheet)), 0, 12) }}">
    @endforeach
    <link rel="stylesheet" href="{{ asset('css/vuexy-auth.css').'?v='.substr(hash_file('sha256', public_path('css/vuexy-auth.css')), 0, 12) }}">
    {{-- CRM-ICONS-21: the same heavier glyph strokes as the workspace. --}}
    <link rel="stylesheet" href="{{ asset('css/workspace-icons.css').'?v='.substr(hash_file('sha256', public_path('css/workspace-icons.css')), 0, 12) }}">
    {{-- CRM-MOTION-21: the V5 login loading scene; motion-scenes.js shows it only after a marked form really submits. --}}
    <link rel="stylesheet" href="{{ asset('css/motion-scenes.css').'?v='.substr(hash_file('sha256', public_path('css/motion-scenes.css')), 0, 12) }}">
    <script src="{{ asset('js/motion-scenes.js').'?v='.substr(hash_file('sha256', public_path('js/motion-scenes.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/vuexy-auth.js').'?v='.substr(hash_file('sha256', public_path('js/vuexy-auth.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/reference-navigation.js').'?v='.substr(hash_file('sha256', public_path('js/reference-navigation.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/form-feedback.js').'?v='.substr(hash_file('sha256', public_path('js/form-feedback.js')), 0, 12) }}" defer></script>
    @yield('scripts')
</head>
<body class="vuexy-auth {{ $authBodyClass ?? '' }}">
<a class="skip" href="#content">{{ __('caesar_ui.skip') }}</a>
<div class="authentication-wrapper authentication-cover">
    <a href="{{ route('login', ['lang' => $locale]) }}" class="app-brand auth-cover-brand" aria-label="{{ __('caesar_ui.brand') }}">
        <span class="caesar-logo" role="img" aria-label="{{ __('caesar_ui.brand') }}"></span>
        <span class="app-brand-text fw-semibold">{{ __('caesar_ui.brand') }}</span>
    </a>
    <div class="authentication-inner row m-0">
        <div class="d-flex col-12 col-xl-4 align-items-center authentication-bg p-sm-12 p-6">
            <div class="w-px-400 mx-auto mt-12 pt-5 auth-form-content">
                <div class="d-flex justify-content-end mb-6">
                    <a class="btn btn-outline-secondary btn-sm" href="{{ $authLanguageUrl }}" lang="{{ $otherLocale }}" hreflang="{{ $otherLocale }}">{{ $locale === 'ar' ? 'English' : 'العربية' }}</a>
                </div>
                <main id="content" tabindex="-1">
                    @yield('auth_notice')
                    @if ($errors->any())
                        <div class="alert alert-danger errors" role="alert" tabindex="-1" data-error-summary>
                            <i class="ti tabler-alert-circle" aria-hidden="true"></i>
                            <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                        </div>
                    @endif
                    @if (session('status'))
                        <div class="alert alert-success status" role="status"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ session('status') }}</div>
                    @endif
                    @yield('content')
                    @yield('auth_actions')
                </main>
                <footer class="auth-footer mt-8 text-body-secondary small">{{ __('caesar_ui.copyright', ['year' => now()->year]) }}</footer>
            </div>
        </div>
        <aside class="d-none d-xl-flex col-xl-8 p-0" aria-hidden="true">
            <div class="auth-cover-bg d-flex justify-content-center align-items-center">
                <img src="{{ asset('ui/vuexy/auth-login.png') }}" alt="" width="680" height="680" class="my-5 auth-illustration">
                <img src="{{ asset('ui/vuexy/auth-background.png') }}" alt="" width="1440" height="500" class="platform-bg">
            </div>
        </aside>
    </div>
</div>
<div class="motion-loading-screen" data-motion-loading-screen role="status" aria-live="polite" hidden>
    <div class="motion-scene" data-motion-scene="login" aria-hidden="true"></div>
    <h2>{{ __('motion.login.title') }}</h2>
    <p>{{ __('motion.login.text') }}</p>
</div>
</body>
</html>
