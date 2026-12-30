@extends('owner.layout')
@section('content')
{{-- DEPARTMENT-DAILY-REPORTS: one sent report as frozen, with its stored files and mail outcome. Read-only. --}}
@include('finance.delivery._assets')
<nav aria-label="{{ __('owner_workspace.breadcrumbs') }}" class="mb-4"><a href="{{ route('owner.department-reports.index', ['lang' => $locale, 'date' => $report->report_date]) }}">{{ __('department_reports.owner.title') }}</a> / <span dir="ltr">{{ $report->report_date }}</span></nav>
<div class="d-flex flex-wrap align-items-center gap-3 mb-4" data-owner-report="{{ $report->id }}">
    @include('department-reports._delivery', ['report' => $report])
    @include('department-reports._owner-files', ['report' => $report])
</div>
@include('department-reports._report', ['payload' => $report->payload])
@include('department-reports._workbooks', ['mode' => 'sent', 'workbooks' => $report->workbooks ?? [], 'route' => 'owner.department-reports.workbook', 'reportId' => $report->id])
@endsection
