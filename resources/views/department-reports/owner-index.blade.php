@extends('owner.layout')
@section('content')
{{-- DEPARTMENT-DAILY-REPORTS: one date's reports from DepartmentDailyReports::ownerDay; drafts never reach this page. Read-only. --}}
@include('finance.delivery._assets')
@php
    $name = fn (object $department): string => \App\Attendance\AttendanceToday::name((array) $department, 'name', $locale);
@endphp
<div class="page-heading"><div><h1>{{ __('department_reports.owner.title') }}</h1><p>{{ __('department_reports.owner.help') }}</p></div>
    <a class="btn btn-label-primary" href="{{ route('owner.report-recipients.index', ['lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __('report_recipients.manage') }}</a></div>
@if($invalid !== null)
    <div class="alert alert-warning" role="alert" data-owner-reports-invalid>{{ $invalid }}</div>
@endif
<section class="card mb-6" aria-labelledby="owner-reports-filters-title">
    <div class="card-body">
        <h2 id="owner-reports-filters-title" class="visually-hidden">{{ __('department_reports.owner.filters') }}</h2>
        <form method="get" action="{{ route('owner.department-reports.index') }}" class="row g-3 align-items-end" data-owner-reports-filters>
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="owner-reports-date">{{ __('department_reports.fields.report_date') }}</label>
                <input class="form-control" type="date" id="owner-reports-date" name="date" value="{{ $day['date'] }}" max="{{ $day['today'] }}" dir="ltr">
            </div>
            <div class="col-sm-6 col-lg-4">
                <label class="form-label" for="owner-reports-department">{{ __('department_reports.fields.department') }}</label>
                <select class="form-select" id="owner-reports-department" name="department">
                    <option value="" @selected($day['department'] === null)>{{ __('department_reports.owner.all_departments') }}</option>
                    @foreach($day['departments'] as $department)
                        <option value="{{ $department->code }}" @selected($day['department'] === $department->code)>{{ $name($department) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-lg-4 d-flex gap-2">
                <button class="btn btn-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('department_reports.owner.apply') }}</button>
                @if($day['date'] !== $day['today'] || $day['department'] !== null)
                    <a class="btn btn-outline-secondary" href="{{ route('owner.department-reports.index', ['lang' => $locale]) }}">{{ __('department_reports.owner.today') }}</a>
                @endif
            </div>
        </form>
    </div>
</section>
<section class="card mb-6" aria-labelledby="owner-reports-title" data-owner-reports="{{ $day['date'] }}">
    <div class="card-header d-flex flex-wrap justify-content-between gap-2">
        <h2 id="owner-reports-title" class="h5 mb-0">{{ __('department_reports.owner.day_title', ['date' => $day['date']]) }}</h2>
        <div class="d-flex gap-2"><span class="badge bg-label-success" data-owner-reports-sent="{{ $day['sent'] }}">{{ __('department_reports.owner.sent_count', ['count' => $day['sent']]) }}</span>
            <span class="badge bg-label-danger" data-owner-reports-missing="{{ $day['missing'] }}">{{ __('department_reports.owner.missing_count', ['count' => $day['missing']]) }}</span></div>
    </div>
    <div class="card-body">
        @if($day['rows'] === [])
            <p class="mb-0 text-body-secondary">{{ __('department_reports.owner.no_departments') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('department_reports.fields.department') }}</th><th scope="col">{{ __('department_reports.owner.status') }}</th>
                        <th scope="col">{{ __('department_reports.fields.title') }}</th><th scope="col">{{ __('department_reports.fields.submitter') }}</th>
                        <th scope="col">{{ __('department_reports.fields.submitted_at') }}</th><th scope="col">{{ __('department_reports.delivery_title') }}</th>
                        <th scope="col"><span class="visually-hidden">{{ __('department_reports.actions.files') }}</span></th></tr></thead>
                    <tbody>
                    @foreach($day['rows'] as ['department' => $rowDepartment, 'report' => $report])
                        <tr data-owner-report-department="{{ $rowDepartment->code }}" data-owner-report-state="{{ $report === null ? 'missing' : 'sent' }}">
                            <td><bdi>{{ $name($rowDepartment) }}</bdi></td>
                            @if($report === null)
                                <td><span class="badge bg-label-danger">{{ __('department_reports.owner.missing') }}</span></td>
                                <td colspan="5" class="text-body-secondary">{{ __('department_reports.owner.missing_help') }}</td>
                            @else
                                <td><span class="badge bg-label-success">{{ __('department_reports.owner.sent') }}</span></td>
                                <td><a href="{{ route('owner.department-reports.show', ['id' => $report->id, 'lang' => $locale]) }}" dir="auto">{{ $report->payload['title'] }}</a></td>
                                <td><bdi>{{ \App\Identity\AccountName::display($report->payload['submitter']['name_ar'], $report->payload['submitter']['name_en'], $locale) }}</bdi></td>
                                <td><span dir="ltr">{{ \App\DepartmentReports\DepartmentReportFacts::local($report->submitted_at) }}</span></td>
                                <td>@include('department-reports._delivery', ['report' => $report])</td>
                                <td>@include('department-reports._owner-files', ['report' => $report])</td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
@endsection
