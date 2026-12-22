@extends('staff.layout')
@php
    $catalogTitle = __('reservation_report.forbidden_title');
@endphp
@section('content')
<section class="card" aria-labelledby="reservation-report-denied-title">
    <div class="card-body">
        <x-motion-scene name="403" />
        <div class="alert alert-danger" role="alert">
            <h1 id="reservation-report-denied-title" class="h4"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('reservation_report.forbidden_title') }}</h1>
            <p class="mb-0">{{ __('reservation_report.forbidden') }}</p>
        </div>
        <a class="btn btn-primary" href="{{ route('staff.home', ['lang' => $locale]) }}"><i class="ti tabler-smart-home" aria-hidden="true"></i>{{ __('reservation_report.go_home') }}</a>
    </div>
</section>
@endsection
