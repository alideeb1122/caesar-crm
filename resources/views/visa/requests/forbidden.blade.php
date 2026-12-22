@extends('staff.layout')
@php
    $catalogTitle = __('visa_request_ui.forbidden_title');
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/visa-request.css').'?v='.substr(hash_file('sha256', public_path('css/visa-request.css')), 0, 12) }}">
<section class="card" aria-labelledby="request-denied-title">
    <div class="card-body">
        <x-motion-scene name="403" />
        <div class="alert alert-danger" role="alert">
            <h1 id="request-denied-title" class="h4"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('visa_request_ui.forbidden_title') }}</h1>
            <p class="mb-0">{{ __('visa_request.forbidden') }}</p>
        </div>
        <a class="btn btn-primary" href="{{ route('staff.home', ['lang' => $locale]) }}"><i class="ti tabler-smart-home" aria-hidden="true"></i>{{ __('visa_request_ui.go_home') }}</a>
    </div>
</section>
@endsection
