@extends('staff.layout')
@php
    $catalogTitle = __('finance_delivery.forbidden_title');
@endphp
@section('content')
<section class="card" aria-labelledby="finance-delivery-denied-title">
    <div class="card-body">
        <x-motion-scene name="403" />
        <div class="alert alert-danger" role="alert">
            <h1 id="finance-delivery-denied-title" class="h4"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('finance_delivery.forbidden_title') }}</h1>
            <p class="mb-0">{{ __('finance_delivery.forbidden') }}</p>
        </div>
        <a class="btn btn-primary" href="{{ route('staff.home', ['lang' => $locale]) }}"><i class="ti tabler-smart-home" aria-hidden="true"></i>{{ __('finance_delivery.go_home') }}</a>
    </div>
</section>
@endsection
