@extends('staff.layout')
@php
    $catalogTitle = __('visa_catalog.forbidden_title');
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/visa-catalog.css').'?v='.substr(hash_file('sha256', public_path('css/visa-catalog.css')), 0, 12) }}">
<section class="card visa-catalog-denied" aria-labelledby="catalog-denied-title">
    <div class="card-body">
        <x-motion-scene name="403" />
        <div class="alert alert-danger" role="alert">
            <h1 id="catalog-denied-title" class="h4"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('visa_catalog.forbidden_title') }}</h1>
            <p class="mb-0">{{ __('visa_catalog.forbidden') }}</p>
        </div>
        <a class="btn btn-primary" href="{{ route('staff.home', ['lang' => $locale]) }}"><i class="ti tabler-smart-home" aria-hidden="true"></i>{{ __('visa_catalog.go_home') }}</a>
    </div>
</section>
@endsection
