{{-- Shared identity shell. Wrappers supply $authTitle, $authLanguageUrl, optional $authBodyClass and the auth_head/auth_notice/auth_actions sections. --}}
@php($otherLocale = $locale === 'ar' ? 'en' : 'ar')
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @yield('auth_head')
    <title>{{ $authTitle }} | Caesar CRM</title>
    <x-reference-styles />
    <script src="{{ asset('js/reference-navigation.js').'?v='.substr(hash_file('sha256', public_path('js/reference-navigation.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/form-feedback.js').'?v='.substr(hash_file('sha256', public_path('js/form-feedback.js')), 0, 12) }}" defer></script>
    @yield('scripts')
</head>
<body class="reference-auth {{ $authBodyClass ?? '' }}">
<a class="skip" href="#content">{{ __('caesar_ui.skip') }}</a>
<div class="auth">
    <div class="auth-form-side">
        <header class="auth-toolbar">
            {{-- Logo is a CSS background: setup pages that show secrets deliberately render no <img>. --}}
            <span class="auth-brand"><span class="auth-logo" role="img" aria-label="{{ __('caesar_ui.brand') }}"></span><span class="auth-product" dir="ltr">CRM</span></span>
            <a class="language" href="{{ $authLanguageUrl }}" lang="{{ $otherLocale }}" hreflang="{{ $otherLocale }}"><span>{{ $locale === 'ar' ? 'English' : 'العربية' }}</span></a>
        </header>
        <main id="content" class="auth-form" tabindex="-1">
            <p class="auth-eyebrow">{{ __('caesar_ui.eyebrow') }}</p>
            @yield('auth_notice')
            @if ($errors->any())
                <div class="errors" role="alert" tabindex="-1"><x-owner-icon name="error" /><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            @if (session('status'))
                <p class="status icon-label" role="status"><x-owner-icon name="success" />{{ session('status') }}</p>
            @endif
            @yield('content')
            @yield('auth_actions')
        </main>
        <footer class="auth-footer"><span>{{ __('caesar_ui.copyright', ['year' => now()->year]) }}</span><span>{{ __('caesar_ui.tagline') }}</span></footer>
    </div>
    <aside class="auth-visual" aria-hidden="true">
        <div class="visual-heading">
            <p class="visual-eyebrow">{{ __('caesar_ui.visual_eyebrow') }}</p>
            <p class="visual-title"><span>{{ __('caesar_ui.visual_title_lead') }}</span> <span>{{ __('caesar_ui.visual_title_rest') }}</span></p>
        </div>
        <div class="glass-caption"><x-owner-icon name="reservations" /><p>{{ __('caesar_ui.visual_caption') }} <small>{{ __('caesar_ui.visual_caption_hint') }}</small></p></div>
    </aside>
</div>
</body>
</html>
