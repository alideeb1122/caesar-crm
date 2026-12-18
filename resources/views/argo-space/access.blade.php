@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the staff reader's own grants, one card per grant, never merged across scopes (the ARGO-SPACE-1 landing). --}}
@section('content')
    @if(request()->routeIs('*.argo-space'))<div class="space-intro" aria-hidden="true"></div>@endif
    <section class="card space-hero mb-4">
        <div><h1 class="h3">{{ __('argo_space.title') }}</h1><p class="mb-0">{{ __('argo_space.scope') }}</p></div>
        <img src="{{ asset('ui/vuexy/brand/argo.png') }}" alt="Argo Fly">
    </section>
    <h2 class="h5">{{ __('argo_space.my_access') }}</h2>
    @foreach($grants as $grant)
        <section class="card card-body mb-3">
            <h3 class="h5"><bdi>{{ $grant['role'] }}</bdi></h3>
            <p>{{ implode(' · ', array_filter([$grant['branch'] ?: __('argo_space.company'), $grant['team']])) }}</p>
            <details>
                <summary>{{ __('argo_space.permissions') }} ({{ count($grant['permissions']) }})</summary>
                <ul class="mt-3">@foreach($grant['permissions'] as $key)<li>{{ __('argo_workspace.permissions.'.$key) }}</li>@endforeach</ul>
            </details>
        </section>
    @endforeach
@endsection
