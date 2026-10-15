@extends('owner.layout')
@section('content')
    <nav aria-label="{{ __('owner_workspace.breadcrumbs') }}" class="mb-4"><a href="{{ $overviewUrl }}">{{ __('owner_preview.overview') }}</a> / {{ __('owner_preview.'.$current) }}</nav>
    <div class="page-heading"><div><h1>{{ __('owner_preview.'.$current) }}</h1><p>{{ __('owner_workspace.'.$current.'_description') }}</p></div></div>
    <section class="card"><div class="card-body unavailable-panel">
        <span class="avatar bg-label-primary rounded mb-4"><i class="ti tabler-plug-connected" aria-hidden="true"></i></span>
        <h2>{{ __('owner_workspace.connection_title') }}</h2>
        <p>{{ __('owner_workspace.unconnected') }}</p><p class="text-body-secondary mb-0">{{ __('owner_workspace.no_actions') }}</p>
    </div></section>
@endsection
