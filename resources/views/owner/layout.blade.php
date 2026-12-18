@extends('layouts.workspace')
@php
    $workspaceRole = 'owner';
    $workspaceUser = $owner;
    $workspaceName = \App\Identity\AccountName::display($owner->display_name_ar, $owner->display_name_en, $locale);
    // The shared ticket screens (S-06-O1) pass their own catalog title and language URL, as they do in the staff shell.
    $workspaceTitle = $pageTitle ?? $catalogTitle ?? ($current === 'departments' ? __('owner_departments.title') : ($current === 'sessions' ? __('owner.sessions') : __('owner_preview.'.($current === 'overview' ? 'title' : $current))));
    $argoAccessPage = $current === 'argo-access';
    $workspaceArea = $argoAccessPage ? __('argo_space.title') : __('ui_reference.owner_workspace');
    $workspaceHomeUrl = $argoAccessPage ? route('owner.argo-space', ['lang' => $locale]) : $overviewUrl;
    if ($argoAccessPage) {
        $workspaceTheme = 'argo';
    }
    // The default switch keeps the current route and its query (filters, page), changing only the language.
    $workspaceLanguageUrl = $languageUrl ?? $catalogLanguageUrl ?? route(request()->route()->getName(), [...array_diff_key(request()->query(), request()->route()->parameters()), ...request()->route()->parameters(), 'lang' => $locale === 'ar' ? 'en' : 'ar']);
    // Connected ticket and ground areas search their own records; individual screens may override that destination.
    $workspaceRequestSearch = $shellSearch ?? match ($current) {
        'calendar', 'attendance', 'argo-access' => null,
        'reservations' => ['action' => route('owner.reservation-tickets.index'), 'label' => 'reservation_ticket_ui.search_label', 'submit' => 'reservation_ticket_ui.apply', 'max' => 100],
        'transport' => ['action' => route('owner.reservation-ground.index'), 'label' => 'reservation_ground_ui.search_label', 'submit' => 'reservation_ground_ui.apply', 'max' => 100],
        default => ['action' => route('owner.page', ['page' => 'visa'])],
    };
@endphp
@section('workspace_menu')
    @if($argoAccessPage)
        @include('argo-space.menu')
    @else
        @include('owner.partials.workspace-menu')
    @endif
@endsection
@section('workspace_tools')
    @include('owner.partials.notification-menu')
@endsection
@push('workspace_styles')
    @if($argoAccessPage)
        <link rel="stylesheet" href="{{ asset('css/argo.css').'?v='.substr(hash_file('sha256', public_path('css/argo.css')), 0, 12) }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/owner-notification-menu.css').'?v='.substr(hash_file('sha256', public_path('css/owner-notification-menu.css')), 0, 12) }}">
    @if($current === 'overview')
        <link rel="stylesheet" href="{{ asset('css/owner-loading.css').'?v='.substr(hash_file('sha256', public_path('css/owner-loading.css')), 0, 12) }}">
        <link rel="stylesheet" href="{{ asset('css/owner-overview-shell.css').'?v='.substr(hash_file('sha256', public_path('css/owner-overview-shell.css')), 0, 12) }}">
    @endif
@endpush
@push('workspace_scripts')
    @if($current === 'overview' && ($dashboard['state'] ?? null) === 'ready')
        <script src="{{ asset('js/owner-overview-prepare.js').'?v='.substr(hash_file('sha256', public_path('js/owner-overview-prepare.js')), 0, 12) }}"></script>
    @endif
    <script defer src="{{ asset('js/owner-notification-menu.js').'?v='.substr(hash_file('sha256', public_path('js/owner-notification-menu.js')), 0, 12) }}"></script>
@endpush
