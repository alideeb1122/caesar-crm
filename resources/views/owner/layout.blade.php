@extends('layouts.workspace')
@php
    $workspaceRole = 'owner';
    $workspaceUser = $owner;
    $workspaceName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar);
    // The shared ticket screens (S-06-O1) pass their own catalog title and language URL, as they do in the staff shell.
    $workspaceTitle = $pageTitle ?? $catalogTitle ?? ($current === 'departments' ? __('owner_departments.title') : ($current === 'sessions' ? __('owner.sessions') : __('owner_preview.'.($current === 'overview' ? 'title' : $current))));
    $workspaceArea = __('ui_reference.owner_workspace');
    $workspaceHomeUrl = $overviewUrl;
    $workspaceLanguageUrl = $languageUrl ?? $catalogLanguageUrl ?? route(request()->route()->getName(), [...request()->route()->parameters(), 'lang' => $locale === 'ar' ? 'en' : 'ar']);
    // Connected ticket and ground areas search their own records; individual screens may override that destination.
    $workspaceRequestSearch = $shellSearch ?? match ($current) {
        'calendar', 'attendance' => null,
        'reservations' => ['action' => route('owner.reservation-tickets.index'), 'label' => 'reservation_ticket_ui.search_label', 'submit' => 'reservation_ticket_ui.apply', 'max' => 100],
        'transport' => ['action' => route('owner.reservation-ground.index'), 'label' => 'reservation_ground_ui.search_label', 'submit' => 'reservation_ground_ui.apply', 'max' => 100],
        default => ['action' => route('owner.page', ['page' => 'visa'])],
    };
@endphp
@section('workspace_menu')
    @include('owner.partials.workspace-menu')
@endsection
@section('workspace_tools')
    <a class="btn btn-icon btn-text-secondary rounded-pill calendar-notification-bell position-relative" href="{{ route('owner.notifications.index', ['lang' => $locale]) }}" aria-label="{{ __('notifications.bell') }}" title="{{ __('owner_preview.notifications') }}" @if($current === 'notifications') aria-current="page" @endif data-calendar-unread-url="{{ route('owner.notifications.summary', ['lang' => $locale]) }}" data-calendar-unread-label="{{ __('calendar_inbox.unread_help', ['count' => ':count']) }}" data-calendar-unread-error="{{ __('calendar_inbox.unread_unavailable') }}"><i class="ti tabler-bell" aria-hidden="true"></i><span class="badge bg-danger" data-calendar-unread hidden></span></a>
@endsection
