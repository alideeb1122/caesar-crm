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
    // Read-only request search of every department on every Owner page; the list re-checks the Owner session.
    $workspaceRequestSearch = ['action' => route('owner.page', ['page' => 'visa'])];
@endphp
@section('workspace_menu')
    @include('owner.partials.workspace-menu')
@endsection
@section('workspace_tools')
    <a class="btn btn-icon btn-text-secondary rounded-pill" href="{{ $workspaceUrls['notifications'] }}" aria-label="{{ __('owner_ui.notification_unavailable') }}" title="{{ __('owner_preview.notifications') }}" @if($current === 'notifications') aria-current="page" @endif><i class="ti tabler-bell" aria-hidden="true"></i></a>
@endsection
