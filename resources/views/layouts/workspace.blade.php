<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}" class="layout-navbar-fixed layout-menu-fixed layout-compact no-js{{ isset($workspaceRequestSearch) ? ' workspace-has-request-search' : '' }}" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $workspaceTitle }} | {{ __('caesar_ui.brand') }}</title>
    {{-- CRM-UI-DEC15: the shared surface and microinteractions load after the workspace sheet and before any page or theme sheet. --}}
    {{-- CRM-MOTION-21: the V5 scenes and the shell motion follow the shared surface; workspace-motion.js is not deferred so its
         page-transition listeners exist before the first render. --}}
    {{-- V5-PICKERS-31: the purchased Vuexy flatpickr skin, then its Caesar brand layer, before any page or theme sheet. --}}
    @foreach(['ui/vuexy/core.css', 'ui/vuexy/icons.css', 'ui/vuexy/perfect-scrollbar.css', 'css/vuexy-workspace.css', 'css/workspace-interactions.css', 'css/motion-scenes.css', 'css/workspace-motion.css', 'css/workspace-icons.css', 'ui/vuexy/flatpickr/flatpickr.css', 'css/caesar-pickers.css'] as $sheet)
        <link rel="stylesheet" href="{{ asset($sheet).'?v='.substr(hash_file('sha256', public_path($sheet)), 0, 12) }}">
    @endforeach
    <script src="{{ asset('js/workspace-motion.js').'?v='.substr(hash_file('sha256', public_path('js/workspace-motion.js')), 0, 12) }}"></script>
    <script src="{{ asset('ui/vuexy/perfect-scrollbar.js').'?v='.substr(hash_file('sha256', public_path('ui/vuexy/perfect-scrollbar.js')), 0, 12) }}"></script>
    <script type="module" src="{{ asset('js/vuexy-workspace-menu.js').'?v='.substr(hash_file('sha256', public_path('js/vuexy-workspace-menu.js')), 0, 12) }}"></script>
    {{-- sound-cues.js and workspace-interactions.js listen before the badge poller's first summary arrives. --}}
    @foreach(['owner-session.js', 'form-feedback.js', 'sound-cues.js', 'workspace-interactions.js', 'calendar-notification-badge.js', 'motion-scenes.js'] as $script)
        <script src="{{ asset('js/'.$script).'?v='.substr(hash_file('sha256', public_path('js/'.$script)), 0, 12) }}" defer></script>
    @endforeach
    {{-- V5-PICKERS-31: flatpickr first, then the enhancer that upgrades every native date and time control on any role's page. --}}
    <script src="{{ asset('ui/vuexy/flatpickr/flatpickr.js').'?v='.substr(hash_file('sha256', public_path('ui/vuexy/flatpickr/flatpickr.js')), 0, 12) }}" defer></script>
    <script src="{{ asset('js/caesar-pickers.js').'?v='.substr(hash_file('sha256', public_path('js/caesar-pickers.js')), 0, 12) }}"
            data-picker-strings
            @foreach(__('pickers') as $key => $label)
                data-{{ $key }}="{{ is_array($label) ? implode('|', $label) : $label }}"
            @endforeach
            defer></script>
    @if($canSwitchSpace)
        <link rel="stylesheet" href="{{ asset('css/argo-space.css').'?v='.substr(hash_file('sha256', public_path('css/argo-space.css')), 0, 12) }}">
    @endif
    @stack('workspace_styles')
    @stack('workspace_scripts')
</head>
@php
    // The one-time outcome of the submitted action that redirected here (flashed, so never repeated on reload). Errors
    // handed to a GET view directly, such as an invalid filter, are not an action outcome and stay silent.
    $soundOutcome = match (true) {
        session()->has('errors') && session('errors')->any(), session()->has('notification_error'), session()->has('export_error') => 'error',
        session()->has('status') => 'success',
        default => null,
    };
    // CRM-MOTION-21: the licensed Lordicon files present in public/ui/lordicon; workspace-motion.js upgrades only these glyphs.
    $lordicons = implode(' ', array_map(fn (string $file): string => basename($file, '.json'), glob(public_path('ui/lordicon/*.json')) ?: []));
@endphp
<body class="vuexy-workspace{{ ($workspaceRole ?? '') === 'owner' && ($current ?? '') === 'overview' ? ' owner-overview-page' : '' }}{{ ($workspaceTheme ?? null) === 'argo' ? ' workspace-theme-argo' : '' }}" @if($soundOutcome) data-sound-outcome="{{ $soundOutcome }}" @endif @if($lordicons !== '') data-lordicons="{{ $lordicons }}" @endif>
<a class="skip" href="#content">{{ __('caesar_ui.skip') }}</a>
@if(($workspaceRole ?? '') === 'owner' && ($current ?? '') === 'overview')@include('owner.partials.loading')@endif
<div class="layout-wrapper layout-content-navbar">
    <div class="layout-container">
        <aside id="layout-menu" class="layout-menu menu-vertical menu" role="navigation" aria-label="{{ __('owner_preview.navigation') }}">
            <div class="app-brand demo">
                @if($canSwitchSpace)
                    @include('argo-space.switch')
                @else
                    <a class="app-brand-link" href="{{ $workspaceHomeUrl }}">
                        <img class="caesar-logo" src="{{ asset('ui/vuexy/brand/emblem.webp') }}" width="45" height="48" alt="{{ __('caesar_ui.brand') }}">
                        <span class="app-brand-text demo menu-text fw-bold ms-3">{{ __('caesar_ui.brand') }}</span>
                    </a>
                @endif
                <button type="button" class="layout-menu-toggle menu-link text-large ms-auto" aria-label="{{ __('ui_reference.toggle_menu') }}" aria-controls="layout-menu" aria-expanded="true" hidden>
                    <i class="ti menu-toggle-icon d-none d-xl-block" aria-hidden="true"></i><i class="ti tabler-x d-xl-none" aria-hidden="true"></i>
                </button>
            </div>
            {{-- Menu filter lives with the menu it filters, never beside the top-bar request search; revealed by JS only. --}}
            <div class="workspace-search" role="search" hidden>
                <i class="ti tabler-search" aria-hidden="true"></i>
                <input class="form-control form-control-sm" id="workspace-menu-search" type="search" autocomplete="off" placeholder="{{ __('ui_reference.filter_menu') }}" aria-label="{{ __('ui_reference.filter_menu') }}">
                <div id="workspace-search-results" class="workspace-search-results" aria-live="polite" hidden><ul class="list-unstyled mb-0" aria-label="{{ __('ui_reference.menu_results') }}"></ul><p class="mb-0 p-3" data-search-empty hidden>{{ __('ui_reference.no_menu_results') }}</p></div>
            </div>
            <div class="menu-inner-shadow"></div>
            @yield('workspace_menu')
        </aside>
        <div class="layout-page">
            <header id="layout-navbar" class="layout-navbar container-xxl navbar navbar-expand-xl navbar-detached align-items-center bg-navbar-theme" aria-label="{{ $workspaceArea }}">
                <button type="button" class="layout-menu-toggle workspace-drawer-toggle btn btn-icon btn-text-secondary d-xl-none" aria-label="{{ __('ui_reference.open_menu') }}" aria-controls="layout-menu" aria-expanded="false" hidden><i class="ti tabler-menu-2" aria-hidden="true"></i></button>
                <div class="navbar-nav-right d-flex align-items-center justify-content-between w-100 {{ isset($workspaceRequestSearch) ? 'has-request-search' : '' }}">
                    @isset($workspaceRequestSearch)
                        {{-- A plain GET to the reader's own scoped list, separate from the menu filter; nothing is sent until submitted. --}}
                        <form class="workspace-request-search" method="get" action="{{ $workspaceRequestSearch['action'] }}" role="search" aria-label="{{ __($workspaceRequestSearch['label'] ?? 'visa_workspace.search_label') }}">
                            <input type="hidden" name="lang" value="{{ $locale }}">
                            <label class="visually-hidden" for="workspace-request-q">{{ __($workspaceRequestSearch['label'] ?? 'visa_workspace.search_label') }}</label>
                            {{-- Typed text keeps its own direction (dir=auto) but always aligns to the page's start; the magnifier sits at the end. --}}
                            <input class="form-control" id="workspace-request-q" type="search" name="q" maxlength="{{ $workspaceRequestSearch['max'] ?? 120 }}" autocomplete="off" dir="auto" placeholder="{{ __($workspaceRequestSearch['label'] ?? 'visa_workspace.search_placeholder') }}">
                            {{-- The only (default) submit button carries the list view, so Enter submits it too without another hidden field. --}}
                            <button class="btn btn-icon workspace-request-submit" type="submit" @isset($workspaceRequestSearch['view']) name="view" value="{{ $workspaceRequestSearch['view'] }}" @endisset aria-label="{{ __($workspaceRequestSearch['submit'] ?? 'visa_workspace.search_submit') }}" title="{{ __($workspaceRequestSearch['submit'] ?? 'visa_workspace.search_submit') }}"><i class="ti tabler-search" aria-hidden="true"></i></button>
                        </form>
                    @endisset
                    <span class="workspace-area text-body-secondary small">{{ $workspaceArea }}</span>
                    <div class="navbar-actions d-flex align-items-center gap-3">
                    @yield('workspace_tools')
                    <a class="workspace-language" href="{{ $workspaceLanguageUrl }}" lang="{{ $locale === 'ar' ? 'en' : 'ar' }}" hreflang="{{ $locale === 'ar' ? 'en' : 'ar' }}">{{ $locale === 'ar' ? 'English' : 'العربية' }}</a>
                    <details class="workspace-account">
                        <summary><span class="visually-hidden">{{ __('ui_reference.account_menu') }}</span><span class="avatar" aria-hidden="true"><span class="avatar-initial rounded-circle"><i class="ti tabler-user"></i></span></span><span class="workspace-identity"><strong>{{ $workspaceName }}</strong></span></summary>
                        <div class="workspace-account-panel card p-4"><p class="fw-medium mb-1">{{ $workspaceName }}</p><p class="text-body-secondary small" dir="ltr">{{ $workspaceUser->account_code }}</p>
                            <a class="btn btn-label-secondary w-100 mb-3" href="{{ route($workspaceRole.'.password', ['lang' => $locale]) }}" @if(request()->routeIs($workspaceRole.'.password')) aria-current="page" @endif><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('account_password.title') }}</a>
                            {{-- Revealed by sound-cues.js only; this browser's own choice, off until the user turns it on. --}}
                            <button type="button" class="btn btn-label-secondary workspace-sound-toggle" aria-pressed="false" aria-describedby="workspace-sound-help" hidden data-sound-cues
                                data-sound-account="{{ $workspaceRole }}-{{ $workspaceUser->account_code }}"
                                data-sound-announcement="{{ asset('audio/mixkit/mixkit-clear-announce-tones-2861.wav') }}" data-sound-success="{{ asset('audio/mixkit/mixkit-positive-notification-951.wav') }}" data-sound-error="{{ asset('audio/mixkit/mixkit-click-error-1110.wav') }}"
                                data-sound-on="{{ __('sound_cues.on') }}" data-sound-off="{{ __('sound_cues.off') }}" data-sound-blocked="{{ __('sound_cues.blocked') }}" data-sound-unavailable="{{ __('sound_cues.unavailable') }}">
                                <i class="ti tabler-volume-3" aria-hidden="true" data-sound-icon></i><span>{{ __('sound_cues.label') }}:</span> <span data-sound-state>{{ __('sound_cues.off') }}</span>
                            </button>
                            <p class="text-body-secondary workspace-sound-status" data-sound-status></p>
                            <p class="visually-hidden" id="workspace-sound-help">{{ __('sound_cues.help') }}</p><form id="workspace-logout" method="post" data-busy-form action="{{ route($workspaceRole.'.logout', ['lang' => $locale]) }}">@csrf<x-vuexy-submit :label="__('owner.logout')" :busy-label="__('owner_ui.logging_out')" icon="logout" /></form></div>
                    </details>
                    </div>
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
                    @if($errors->any() && empty($hasLinkedErrorSummary))<div class="alert alert-danger" role="alert" tabindex="-1" data-error-summary><strong>{{ __('owner_ui.check_fields') }}</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                    @if(($workspaceRole ?? '') === 'owner' && request()->attributes->get('meet_reauth') && !request()->routeIs('owner.calendar.google-meet.show'))
                        <div class="alert alert-warning d-flex flex-wrap gap-2 align-items-center" role="alert" data-meet-reauth>
                            <i class="ti tabler-alert-triangle" aria-hidden="true"></i>
                            <strong>{{ __('google_meet.reauth_warning') }}</strong>
                            <a class="btn btn-sm btn-primary ms-auto" href="{{ route('owner.calendar.google-meet.show', ['lang'=>$locale]) }}">{{ __('google_meet.reconnect') }}</a>
                        </div>
                    @endif
                    @if(session('status'))<div class="alert alert-success" role="status" data-status-dismiss data-dismiss-label="{{ __('caesar_ui.dismiss') }}">{{ session('status') }}</div>@endif
                    @yield('content')
                </main>
                <footer class="content-footer footer bg-footer-theme"><div class="container-xxl py-4"><small>{{ __('caesar_ui.copyright', ['year' => now()->year]) }}</small>
                    @if($lordicons !== '')
                        <small class="ms-2" dir="ltr"><a href="https://lordicon.com/" rel="noopener noreferrer">Animated icons by Lordicon.com</a></small>
                    @endif
                </div></footer>
                <div class="content-backdrop fade"></div>
            </div>
        </div>
    </div>
    <button type="button" class="layout-overlay layout-menu-toggle" aria-label="{{ __('ui_reference.close_menu') }}" tabindex="-1" hidden></button>
</div>
{{-- CRM-MOTION-21: the V5 offline state, shown by workspace-motion.js only while the browser reports no connection. --}}
<section class="motion-offline" data-motion-offline role="status" aria-live="polite" hidden>
    <div class="motion-scene" data-motion-scene="offline" aria-hidden="true"></div>
    <div>
        <strong>{{ __('motion.offline.title') }}</strong>
        <p class="small text-body-secondary">{{ __('motion.offline.text') }}</p>
        <button type="button" class="btn btn-sm btn-primary" data-motion-recheck>{{ __('motion.offline.action') }}</button>
        <span class="small d-block mt-1" data-motion-offline-status data-still="{{ __('motion.offline.still') }}"></span>
    </div>
</section>
</body>
</html>
