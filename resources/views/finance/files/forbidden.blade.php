@extends('staff.layout')
@php
    $catalogTitle = __('department_files.forbidden_title');
@endphp
@section('content')
<section class="card" aria-labelledby="department-files-denied-title">
    <div class="card-body">
        <x-motion-scene name="403" />
        <div class="alert alert-danger" role="alert">
            <h1 id="department-files-denied-title" class="h4"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('department_files.forbidden_title') }}</h1>
            <p class="mb-0">{{ __('department_files.forbidden') }}</p>
        </div>
        <a class="btn btn-primary" href="{{ route('staff.home', ['lang' => $locale]) }}"><i class="ti tabler-smart-home" aria-hidden="true"></i>{{ __('department_files.go_home') }}</a>
    </div>
</section>
@endsection
