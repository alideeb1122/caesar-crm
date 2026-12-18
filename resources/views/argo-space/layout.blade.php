@extends('layouts.workspace')
{{-- ARGO-SPACE-2: the shell of every Argo workspace screen (theme, menu, language link); each screen supplies its content. --}}
@php
    $workspaceTheme = 'argo';
    $workspaceArea = __('argo_space.title');
    $workspaceTitle = $pageTitle ?? $workspaceArea;
    $workspaceName = \App\Identity\AccountName::display($workspaceUser->display_name_ar, $workspaceUser->display_name_en, $locale);
    $workspaceHomeUrl = route($workspaceRole.'.argo-space', ['lang' => $locale]);
    $workspaceLanguageUrl = $languageUrl;
@endphp
@push('workspace_styles')
    <link rel="stylesheet" href="{{ asset('css/argo.css').'?v='.substr(hash_file('sha256', public_path('css/argo.css')), 0, 12) }}">
@endpush
@section('workspace_menu')
    @include('argo-space.menu')
@endsection
