@extends('staff.layout')
{{-- DEPARTMENT-DAILY-REPORTS: the writer's "my daily report" from DepartmentDailyReports::page. Only the text fields and the draft's
     version are posted; the writer, the department, the date and every number are the server's. --}}
@php
    $catalogTitle = __('department_reports.menu');
    $draft = $report !== null && $report->status === 'draft' ? $report : null;
    $sent = $report !== null && $report->status === 'submitted' ? $report : null;
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $result = session('report_result');
    $accountName = fn (array $account): string => \App\Identity\AccountName::display($account['name_ar'], $account['name_en'], $locale);
    $writerName = $accountName((array) $writer);
    $departmentName = \App\Attendance\AttendanceToday::name((array) $writer, 'department', $locale);
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('department_reports.menu') }}</h1><p>{{ __('department_reports.help') }}</p></div></div>
@if(session('report_status'))
    <div class="alert alert-success" role="status" data-report-status>{{ session('report_status') }}</div>
@endif
@if(session('report_error'))
    <div class="alert alert-danger" role="alert" data-report-error>{{ session('report_error') }}</div>
@endif
@if($errors->has('report'))
    <div class="alert alert-danger" role="alert" data-report-refused>{{ $errors->first('report') }}</div>
@endif
@if(is_array($result))
    <div class="alert alert-{{ $result['state'] === 'delivered' ? 'success' : ($result['state'] === 'failed' ? 'danger' : 'warning') }}" role="status" data-report-result="{{ $result['state'] }}" @if($result['error'] !== null) data-report-result-error="{{ $result['error'] }}" @endif>
        <p class="mb-0">{{ __($result['replayed'] ? 'department_reports.result.replayed' : 'department_reports.result.'.$result['state']) }}</p>
        @if($result['error'] !== null)<p class="mb-0 small">{{ __('department_reports.errors.'.$result['error']) }}</p>@endif
        @include('report-recipients._copies', ['copies' => $result['copies'] ?? null])
    </div>
@endif

<section class="card mb-6" aria-labelledby="daily-report-today-title" data-daily-report-today="{{ $sent !== null ? 'submitted' : ($draft !== null ? 'draft' : 'none') }}">
    <div class="card-header d-flex flex-wrap justify-content-between gap-2">
        <h2 id="daily-report-today-title" class="h5 mb-0">{{ __('department_reports.today_title', ['date' => $date]) }}</h2>
        @if($sent !== null)<span class="badge bg-label-success">{{ __('department_reports.sent_badge') }}</span>@elseif($draft !== null)<span class="badge bg-label-warning">{{ __('department_reports.draft_badge') }}</span>@endif
    </div>
    <div class="card-body">
        <dl class="row mb-4">
            <dt class="col-sm-4 col-lg-3 text-body-secondary fw-normal">{{ __('department_reports.fields.department') }}</dt><dd class="col-sm-8 col-lg-9"><bdi>{{ $departmentName }}</bdi></dd>
            <dt class="col-sm-4 col-lg-3 text-body-secondary fw-normal">{{ __('department_reports.fields.writer') }}</dt><dd class="col-sm-8 col-lg-9"><bdi>{{ $writerName }}</bdi></dd>
            <dt class="col-sm-4 col-lg-3 text-body-secondary fw-normal">{{ __('department_reports.fields.report_date') }}</dt><dd class="col-sm-8 col-lg-9"><span dir="ltr">{{ $date }}</span></dd>
        </dl>
        @if($sent !== null)
            <div data-daily-report-sent>
                <p>{{ __('department_reports.already_sent_help', ['time' => \App\DepartmentReports\DepartmentReportFacts::local($sent->submitted_at), 'name' => $accountName($sent->payload['submitter'])]) }}</p>
                <div class="mb-3">@include('department-reports._delivery', ['report' => $sent])</div>
                @include('department-reports._actions', ['report' => $sent])
            </div>
        @else
            <form data-busy-form method="post" action="{{ route('staff.daily-report.store') }}" class="d-grid gap-4" data-daily-report-form>
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <input type="hidden" name="lock_version" value="{{ $draft->lock_version ?? 0 }}">
                <div>
                    <label class="form-label" for="report-title-field">{{ __('department_reports.fields.title') }}</label>
                    <input class="form-control{{ $invalid('title') }}" id="report-title-field" name="title" maxlength="{{ \App\DepartmentReports\DepartmentDailyReports::TITLE_MAX }}" required dir="auto"
                        value="{{ old('title', $draft->title ?? $title) }}" @if($errors->has('title')) aria-invalid="true" aria-describedby="report-title-error" @endif>
                    @if($errors->has('title'))<div class="invalid-feedback" id="report-title-error">{{ $errors->first('title') }}</div>@endif
                </div>
                <div>
                    <label class="form-label" for="report-summary-field">{{ __('department_reports.fields.summary') }}</label>
                    <textarea class="form-control{{ $invalid('summary') }}" id="report-summary-field" name="summary" rows="8" maxlength="{{ \App\DepartmentReports\DepartmentDailyReports::SUMMARY_MAX }}" dir="auto"
                        aria-describedby="report-summary-help{{ $errors->has('summary') ? ' report-summary-error' : '' }}" @if($errors->has('summary')) aria-invalid="true" @endif>{{ old('summary', $draft->summary_text ?? '') }}</textarea>
                    <div class="form-text" id="report-summary-help">{{ __('department_reports.summary_help') }}</div>
                    @if($errors->has('summary'))<div class="invalid-feedback" id="report-summary-error">{{ $errors->first('summary') }}</div>@endif
                </div>
                <div>
                    <label class="form-label" for="report-obstacles-field">{{ __('department_reports.fields.obstacles') }} <span class="text-body-secondary small">({{ __('department_reports.optional') }})</span></label>
                    <textarea class="form-control{{ $invalid('obstacles') }}" id="report-obstacles-field" name="obstacles" rows="4" maxlength="{{ \App\DepartmentReports\DepartmentDailyReports::OBSTACLES_MAX }}" dir="auto"
                        @if($errors->has('obstacles')) aria-invalid="true" aria-describedby="report-obstacles-error" @endif>{{ old('obstacles', $draft->obstacles_text ?? '') }}</textarea>
                    @if($errors->has('obstacles'))<div class="invalid-feedback" id="report-obstacles-error">{{ $errors->first('obstacles') }}</div>@endif
                </div>
                <section class="border rounded p-3" aria-labelledby="report-facts-title" data-daily-report-provider="{{ $provider ?? 'none' }}">
                    <h3 id="report-facts-title" class="h6 mb-1">{{ __('department_reports.fields.facts') }}</h3>
                    <p class="mb-0 small text-body-secondary">{{ __('department_reports.providers.'.($provider ?? 'none')) }}</p>
                </section>
                @if(($workbooks ?? null) !== null)
                    @include('department-reports._workbooks', ['mode' => 'choose', 'workbooks' => $workbooks])
                @endif
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-outline-secondary" type="submit" name="action" value="save"><i class="ti tabler-device-floppy" aria-hidden="true"></i>{{ __('department_reports.actions.save') }}</button>
                    <button class="btn btn-outline-primary" type="submit" name="action" value="preview"><i class="ti tabler-eye" aria-hidden="true"></i>{{ __('department_reports.actions.preview') }}</button>
                    <button class="btn btn-primary" type="submit" name="action" value="send" data-daily-report-send><i class="ti tabler-mail" aria-hidden="true"></i>{{ __('department_reports.actions.send') }}</button>
                </div>
                <p class="small text-body-secondary mb-0">{{ __('department_reports.send_help') }}</p>
            </form>
        @endif
    </div>
</section>

<section class="card mb-6" aria-labelledby="daily-report-recent-title" data-daily-report-recent>
    <div class="card-header"><h2 id="daily-report-recent-title" class="h5 mb-0">{{ __('department_reports.recent_title') }}</h2></div>
    <div class="card-body">
        @if($recent === [])
            <p class="mb-0 text-body-secondary">{{ __('department_reports.recent_empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('department_reports.fields.report_date') }}</th><th scope="col">{{ __('department_reports.fields.title') }}</th>
                        <th scope="col">{{ __('department_reports.fields.submitter') }}</th><th scope="col">{{ __('department_reports.fields.submitted_at') }}</th>
                        <th scope="col">{{ __('department_reports.delivery_title') }}</th><th scope="col"><span class="visually-hidden">{{ __('department_reports.actions.files') }}</span></th></tr></thead>
                    <tbody>
                    @foreach($recent as $row)
                        <tr data-daily-report-row="{{ $row->id }}">
                            <td><span dir="ltr">{{ $row->report_date }}</span></td>
                            <td><a href="{{ route('staff.daily-report.show', ['id' => $row->id, 'lang' => $locale]) }}" dir="auto">{{ $row->payload['title'] }}</a></td>
                            <td><bdi>{{ $accountName($row->payload['submitter']) }}</bdi></td>
                            <td><span dir="ltr">{{ \App\DepartmentReports\DepartmentReportFacts::local($row->submitted_at) }}</span></td>
                            <td>@include('department-reports._delivery', ['report' => $row])</td>
                            <td>@include('department-reports._actions', ['report' => $row, 'compact' => true])</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
@endsection
