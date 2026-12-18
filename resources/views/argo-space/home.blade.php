@extends('layouts.workspace')
@php
    $workspaceTheme = 'argo';
    $workspaceTitle = $workspaceArea = __('argo_space.title');
    $workspaceName = \App\Identity\AccountName::display($workspaceUser->display_name_ar, $workspaceUser->display_name_en, $locale);
    $workspaceHomeUrl = route($workspaceRole.'.argo-space', ['lang' => $locale]);
    $workspaceLanguageUrl = route($workspaceRole.'.argo-space', ['lang' => $locale === 'ar' ? 'en' : 'ar']);
    $ownerSpace = $workspaceRole === 'owner';
@endphp
@push('workspace_styles')
    <link rel="stylesheet" href="{{ asset('css/argo.css').'?v='.substr(hash_file('sha256', public_path('css/argo.css')), 0, 12) }}">
@endpush
@section('workspace_menu')
    @include('argo-space.menu')
@endsection
@section('content')
    <div class="space-intro" aria-hidden="true"></div>
    <section class="card space-hero mb-4">
        <div>
            <h1 class="h3">{{ $workspaceTitle }}</h1>
            <p class="mb-0">{{ $ownerSpace ? __('argo_space.intro') : __('argo_space.scope') }}</p>
            @if($ownerSpace)
                <a class="btn btn-primary mt-4" href="{{ route('owner.argo-access.index', ['lang' => $locale]) }}">
                    <i class="ti tabler-users me-2" aria-hidden="true"></i>{{ __('argo_space.manage') }}
                </a>
            @endif
        </div>
        <img src="{{ asset('ui/vuexy/brand/argo.png') }}" alt="Argo Fly">
    </section>
    @if($ownerSpace)
        <nav class="row g-3" aria-label="{{ __('argo_space.manage') }}">
            @foreach(['places' => 'sitemap', 'roles' => 'adjustments-horizontal', 'staff' => 'users', 'history' => 'list-check'] as $section => $icon)
                <div class="col-12 col-sm-6 col-xl-3">
                    <a class="card space-shortcut" href="{{ $section === 'history' ? route('owner.argo-access.history', ['lang' => $locale]) : route('owner.argo-access.index', ['lang' => $locale]).'#argo-'.$section }}">
                        <i class="ti tabler-{{ $icon }}" aria-hidden="true"></i>
                        <strong>{{ __('argo_workspace.sections.'.$section) }}</strong>
                    </a>
                </div>
            @endforeach
        </nav>
    @else
        <h2 class="h5">{{ __('argo_space.my_access') }}</h2>
        @foreach($grants as $grant)
            <section class="card card-body mb-3">
                <h3 class="h5"><bdi>{{ $grant['role'] }}</bdi></h3>
                <p>{{ implode(' · ', array_filter([$grant['branch'], $grant['team']])) }}</p>
                <details>
                    <summary>{{ __('argo_space.permissions') }} ({{ count($grant['permissions']) }})</summary>
                    <ul class="mt-3">@foreach($grant['permissions'] as $key)<li>{{ __('argo_workspace.permissions.'.$key) }}</li>@endforeach</ul>
                </details>
            </section>
        @endforeach
    @endif
@endsection
