@extends('layouts.workspace')
@php
    $workspaceRole = 'staff';
    $workspaceUser = $user;
    $workspaceName = ($locale === 'ar' ? $user->display_name_ar : $user->display_name_en) ?: ($locale === 'ar' ? $user->display_name_en : $user->display_name_ar);
    $workspaceTitle = __('staff.home');
    $workspaceArea = __('staff.home');
    $workspaceHomeUrl = route('staff.home', ['lang' => $locale]);
    $workspaceLanguageUrl = route(request()->route()->getName(), [...request()->route()->parameters(), 'lang' => $locale === 'ar' ? 'en' : 'ar']);
@endphp
@section('workspace_menu')
    <ul class="menu-inner py-1" data-workspace-links="staff">
        @foreach(['home' => 'smart-home', 'sessions' => 'devices'] as $page => $icon)
            <li class="menu-item {{ request()->routeIs('staff.'.$page) ? 'active' : '' }}"><a class="menu-link" href="{{ route('staff.'.$page, ['lang' => $locale]) }}" title="{{ __($page === 'home' ? 'staff.home' : 'owner.sessions') }}" @if(request()->routeIs('staff.'.$page)) aria-current="page" @endif><i class="menu-icon icon-base ti tabler-{{ $icon }}" aria-hidden="true"></i><div>{{ __($page === 'home' ? 'staff.home' : 'owner.sessions') }}</div></a></li>
        @endforeach
    </ul>
@endsection
