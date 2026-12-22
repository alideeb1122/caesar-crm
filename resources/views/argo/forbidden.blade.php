@extends('staff.layout')
@php
    $catalogTitle = __('argo.forbidden_title');
@endphp
@section('content')
<section class="card" aria-labelledby="argo-denied-title" data-argo-forbidden>
    <div class="card-body">
        <x-motion-scene name="403" />
        <div class="alert alert-danger" role="alert">
            <h1 id="argo-denied-title" class="h4"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('argo.forbidden_title') }}</h1>
            <p class="mb-0">{{ $message ?? __('argo.forbidden') }}</p>
        </div>
        <a class="btn btn-primary" href="{{ route('staff.home', ['lang' => $locale]) }}"><i class="ti tabler-smart-home" aria-hidden="true"></i>{{ __('argo.go_home') }}</a>
    </div>
</section>
@endsection
