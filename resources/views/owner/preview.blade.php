<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('owner_preview.'.($current === 'overview' ? 'title' : $current)) }} | Caesar CRM</title>
    <link rel="stylesheet" href="{{ asset('css/owner-preview.css').'?v='.substr(hash_file('sha256', public_path('css/owner-preview.css')), 0, 12) }}">
    <script src="{{ asset('js/owner-navigation.js').'?v='.substr(hash_file('sha256', public_path('js/owner-navigation.js')), 0, 12) }}" defer></script>
</head>
<body>
    @php
        $overviewUrl = route('preview.owner', ['lang' => $locale, 'state' => $state]);
        $workspaceUrls = [];
        foreach (array_merge(...array_values(config('owner_workspace'))) as $pageKey) {
            $workspaceUrls[$pageKey] = route('preview.owner', ['lang' => $locale, 'state' => $state, 'page' => $pageKey]);
        }
    @endphp
    <a class="skip" href="#content">{{ __('owner_preview.skip') }}</a>
    <header class="topbar">
        <div class="brand">{{ __('owner_preview.brand') }} <span dir="ltr">CRM</span></div>
        <div class="header-tools">
            @include('owner.partials.header-tools', ['languageUrl' => route('preview.owner', ['lang' => $locale === 'ar' ? 'en' : 'ar', 'state' => $state, 'page' => $current])])
            <span class="preview-label">{{ __('owner_preview.preview') }}</span>
        </div>
    </header>
    <details class="mobile-navigation">
        <summary><span class="burger" aria-hidden="true"></span>{{ __('owner_preview.menu') }}<span class="mobile-current">{{ __('owner_preview.'.$current) }}</span></summary>
        <div class="mobile-navigation-panel">
            @include('owner.partials.navigation')
            <p class="sidebar-note">{{ __('owner_workspace.no_actions') }}</p>
        </div>
    </details>
    <div class="shell">
        <aside class="sidebar">
            <button class="rail-toggle" type="button" aria-label="{{ __('owner_ui.navigation_toggle') }}" aria-expanded="false" aria-controls="desktop-menu"><x-owner-icon name="menu" /></button>
            <p class="workspace">{{ __('owner_preview.workspace') }}</p>
            <p class="owner-role">{{ __('owner_preview.role') }}</p>
            <div class="desktop-navigation"><div id="desktop-menu">@include('owner.partials.navigation')</div></div>
            <p class="sidebar-note">{{ __('owner_workspace.no_actions') }}</p>
        </aside>
        <main id="content" tabindex="-1">
            <div class="notice" role="note">{{ __('owner_preview.notice') }}</div>
            <details class="preview-tools"><summary>{{ __('owner_preview.states') }}</summary>
            <nav class="state-tools" aria-label="{{ __('owner_preview.states') }}">
                <span>{{ __('owner_preview.states') }}</span>
                <div class="state-links">
                    @foreach (['empty', 'loading', 'failure', 'denied'] as $example)
                        <a href="{{ route('preview.owner', ['lang' => $locale, 'state' => $example, 'page' => $current]) }}" @if($state === $example) aria-current="page" @endif>{{ __('owner_preview.'.$example) }}</a>
                    @endforeach
                </div>
            </nav>
            <p class="state-note">{{ __('owner_preview.state_note') }}</p>
            </details>
            @if ($current !== 'overview')
                @include('owner.partials.workspace')
            @else
            @include('owner.partials.welcome')
            @if ($state === 'denied')
                <section class="panel denied" aria-labelledby="denied-title">
                    <h2 id="denied-title">{{ __('owner_preview.denied_title') }}</h2>
                    <p>{{ __('owner_preview.denied_hint') }}</p>
                </section>
            @else
                @include('owner.partials.executive')
            @endif
            @endif
            <footer>{{ __('owner_preview.footer') }}</footer>
        </main>
    </div>
</body>
</html>
