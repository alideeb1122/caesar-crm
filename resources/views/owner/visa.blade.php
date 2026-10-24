@extends('owner.layout')
@section('content')
    <link rel="stylesheet" href="{{ asset('css/visa-request.css').'?v='.substr(hash_file('sha256', public_path('css/visa-request.css')), 0, 12) }}">
    <nav aria-label="{{ __('owner_workspace.breadcrumbs') }}" class="mb-4"><a href="{{ $overviewUrl }}">{{ __('owner_preview.overview') }}</a> / {{ __('owner_preview.visa') }}</nav>
    <div class="page-heading"><div><h1>{{ __('owner_preview.visa') }}</h1><p>{{ __('visa_workspace.owner_help') }}</p></div><span class="badge bg-label-secondary">{{ __('visa_workspace.read_only') }}</span></div>
    <section class="card" aria-labelledby="owner-visa-title">
        <div class="card-header"><h2 id="owner-visa-title" class="h5 mb-0">{{ __('visa_workspace.all_requests') }}</h2></div>
        <div class="card-body">
            @include('visa.requests._filters', ['action' => route('owner.page', ['page' => 'visa'])])
            @include('visa.requests._list', ['reader' => 'owner', 'caption' => __('visa_workspace.all_requests'),
                'emptyText' => \App\Visa\VisaRequestSearch::filtered($filters) ? __('visa_workspace.empty_filtered') : __('visa_workspace.owner_empty')])
        </div>
    </section>
@endsection
