@extends('staff.layout')
@php
    $catalogTitle = __('finance_reports.forbidden_title');
@endphp
@section('content')
<section class="card" aria-labelledby="finance-reports-denied-title">
    <div class="card-body">
        <x-motion-scene name="403" />
        <div class="alert alert-danger" role="alert">
            <h1 id="finance-reports-denied-title" class="h4"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('finance_reports.forbidden_title') }}</h1>
            <p class="mb-0">{{ __('finance_reports.forbidden') }}</p>
        </div>
        <a class="btn btn-primary" href="{{ route('staff.home', ['lang' => $locale]) }}"><i class="ti tabler-smart-home" aria-hidden="true"></i>{{ __('finance_reports.go_home') }}</a>
    </div>
</section>
@endsection
