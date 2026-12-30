@extends('staff.layout')
{{-- DEPARTMENT-DAILY-REPORTS: one sent report of the writer's department, as frozen; read-only. --}}
@php
    $catalogTitle = $report->payload['title'];
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('department_reports.sent_title') }}</h1><p>{{ __('department_reports.frozen_help') }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ route('staff.daily-report.index', ['lang' => $locale]) }}">{{ __('department_reports.menu') }}</a></div>
<div class="d-flex flex-wrap align-items-center gap-3 mb-4">@include('department-reports._delivery', ['report' => $report]) @include('department-reports._actions', ['report' => $report, 'compact' => true])</div>
@include('department-reports._report', ['payload' => $report->payload])
@include('department-reports._workbooks', ['mode' => 'sent', 'workbooks' => $report->workbooks ?? [], 'route' => 'staff.daily-report.workbook', 'reportId' => $report->id])
@endsection
