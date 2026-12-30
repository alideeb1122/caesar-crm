@extends('staff.layout')
{{-- DEPARTMENT-DAILY-REPORTS preview: the saved draft and the server's facts exactly as sending would freeze them now. --}}
@php
    $catalogTitle = __('department_reports.preview_title');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('department_reports.preview_title') }}</h1><p>{{ __('department_reports.preview_help') }}</p></div></div>
@include('department-reports._report', ['payload' => $payload])
@if(($workbooks ?? null) !== null)
    @include('department-reports._workbooks', ['mode' => 'picked', 'workbooks' => $workbooks])
@endif
<section class="card mb-6" aria-label="{{ __('department_reports.actions.send') }}" data-daily-report-preview-actions>
    <div class="card-body d-flex flex-wrap align-items-center gap-2">
        <a class="btn btn-outline-secondary" href="{{ route('staff.daily-report.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('department_reports.actions.edit') }}</a>
        @if($ready)
            <form data-busy-form method="post" action="{{ route('staff.daily-report.send') }}" class="d-inline" data-daily-report-preview-send>
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <input type="hidden" name="lock_version" value="{{ $lock_version }}">
                <button class="btn btn-primary" type="submit"><i class="ti tabler-mail" aria-hidden="true"></i>{{ __('department_reports.actions.send') }}</button>
            </form>
        @endif
        <p class="small text-body-secondary mb-0 w-100">{{ __('department_reports.send_help') }}</p>
    </div>
</section>
@endsection
