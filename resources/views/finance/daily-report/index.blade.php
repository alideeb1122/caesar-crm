@extends('staff.layout')
{{-- FIN-DAILY-REPORT Finance group page: today's report, another date, the headline figures and the history. FinanceDailyReports
     re-authorizes every request; starting is a POST that never replaces an earlier report. --}}
@php
    $catalogTitle = __('finance_daily.title');
    $name = fn (?string $ar, ?string $en): string => \App\Identity\AccountName::display($ar, $en, $locale);
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('finance_daily.title') }}</h1><p>{{ __('finance_daily.help') }}</p></div></div>
@if(session('status'))
    <div class="alert alert-success" role="status"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ session('status') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
@include('finance.daily-report._today', ['today' => $today, 'report' => $report, 'template' => $template, 'annualYear' => $annualYear ?? null])
@include('finance.daily-report._headline', ['headline' => $headline])
@if(isset($days) && ($days->total() > 0 || ($annualYear ?? null) !== null))
<section class="card mb-6" aria-labelledby="finance-annual-days-title" data-finance-annual-days>
    <div class="card-header"><h2 id="finance-annual-days-title" class="h5 mb-1">{{ __('finance_daily.days_title') }}</h2><p class="text-body-secondary small mb-0">{{ __('finance_daily.days_help') }}</p></div>
    <div class="card-body">
        @if($days->isEmpty())
            <p class="mb-0" role="status">{{ __('finance_daily.days_empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('finance_daily.days_title') }}</caption>
                    <thead><tr>@foreach(['date', 'submission', 'last_save', 'opened_by', 'actions'] as $column)<th scope="col">{{ __('finance_daily.day_columns.'.$column) }}</th>@endforeach</tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($days as $row)
                        @php
                            $usable = \App\Finance\FinanceDailyReports::usable($row->state);
                        @endphp
                        <tr data-finance-annual-day="{{ $row->business_date }}" data-finance-annual-submission="{{ $row->submission_state }}">
                            <td data-label="{{ __('finance_daily.day_columns.date') }}"><bdi dir="ltr">{{ $row->business_date }}</bdi> <span class="small text-body-secondary">· {{ __('finance_daily.annual_today', ['year' => $row->business_year]) }}</span></td>
                            <td data-label="{{ __('finance_daily.day_columns.submission') }}">{{ __('finance_daily.submission.'.$row->submission_state) }}@if($row->submitted_at !== null)<div class="small text-body-secondary">{{ __('finance_daily.submission_line', ['time' => \App\Finance\FinanceDailyReports::local($row->submitted_at), 'name' => $name($row->submitter_name_ar, $row->submitter_name_en), 'version' => $row->submitted_version_number]) }}</div>@endif</td>
                            <td data-label="{{ __('finance_daily.day_columns.last_save') }}">{{ __('finance_daily.states.'.$row->state) }} <span class="small text-body-secondary">· {{ __('finance_daily.version', ['number' => $row->version_number]) }}</span>@if($row->source === 'onlyoffice')<div class="small"><bdi dir="ltr">{{ \App\Finance\FinanceDailyReports::local($row->version_created_at) }}</bdi> — {{ $name($row->saver_name_ar, $row->saver_name_en) }}</div>@endif</td>
                            <td data-label="{{ __('finance_daily.day_columns.opened_by') }}">{{ $name($row->starter_name_ar, $row->starter_name_en) }}<div class="small text-body-secondary"><bdi dir="ltr">{{ \App\Finance\FinanceDailyReports::local($row->opened_at) }}</bdi></div></td>
                            <td data-label="{{ __('finance_daily.day_columns.actions') }}" class="d-flex flex-wrap gap-2">
                                @if($usable && $editorEnabled)<a class="btn btn-sm btn-primary" href="{{ route('staff.finance-daily-report.edit', ['date' => $row->business_date, 'lang' => $locale]) }}">{{ __('finance_daily.open') }}<span class="visually-hidden"> {{ $row->business_date }}</span></a>@endif
                                @if($usable)<a class="btn btn-sm btn-outline-primary" href="{{ route('staff.finance-daily-report.download', ['date' => $row->business_date, 'lang' => $locale]) }}">{{ __('finance_daily.download') }}<span class="visually-hidden"> {{ $row->business_date }}</span></a>@endif
                                @include('finance.daily-report._submit', ['row' => $row])
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @include('visa.requests._pagination', ['paginator' => $days])
    </div>
</section>
@endif
<section class="card mb-6" aria-labelledby="finance-daily-date-title">
    <div class="card-header"><h2 id="finance-daily-date-title" class="h6 mb-0">{{ __('finance_daily.open_date_title') }}</h2></div>
    <div class="card-body">
        <form data-busy-form method="post" action="{{ route('staff.finance-daily-report.open') }}" class="d-flex flex-wrap align-items-end gap-3">
            @csrf
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="finance-daily-date">{{ __('finance_daily.open_date_label') }}</label>
                <input class="form-control" id="finance-daily-date" name="date" type="date" dir="ltr" required max="{{ $today }}" value="{{ old('date') }}" aria-describedby="finance-daily-date-help">
            </div>
            <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-table" aria-hidden="true"></i> {{ __('finance_daily.open_date') }}</button>
        </form>
        <p id="finance-daily-date-help" class="form-text mb-0 mt-2">{{ __('finance_daily.open_date_help') }}</p>
    </div>
</section>
<section class="card" aria-labelledby="finance-daily-list-title">
    <div class="card-header"><h2 id="finance-daily-list-title" class="h5 mb-0">{{ isset($days) && ($days->total() > 0 || ($annualYear ?? null) !== null) ? __('finance_daily.daily_list_title') : __('finance_daily.list_title') }}</h2></div>
    <div class="card-body">
        @if($reports->isEmpty())
            <p class="mb-0" role="status">{{ __('finance_daily.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('finance_daily.list_title') }}</caption>
                    <thead><tr>@foreach(['date', 'state', 'last_save', 'started_by', 'actions'] as $column)<th scope="col">{{ __('finance_daily.columns.'.$column) }}</th>@endforeach</tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($reports as $row)
                        @php($usable = \App\Finance\FinanceDailyReports::usable($row->state))
                        <tr data-finance-daily-row="{{ $row->business_date }}">
                            <td data-label="{{ __('finance_daily.columns.date') }}"><bdi dir="ltr">{{ $row->business_date }}</bdi></td>
                            <td data-label="{{ __('finance_daily.columns.state') }}">{{ __('finance_daily.states.'.$row->state) }} <span class="small text-body-secondary">· {{ __('finance_daily.version', ['number' => $row->version_number]) }}</span></td>
                            <td data-label="{{ __('finance_daily.columns.last_save') }}">@if($row->source === 'onlyoffice')<bdi dir="ltr">{{ \App\Finance\FinanceDailyReports::local($row->version_created_at) }}</bdi> — {{ $name($row->saver_name_ar, $row->saver_name_en) }}@else — @endif</td>
                            <td data-label="{{ __('finance_daily.columns.started_by') }}">{{ $name($row->starter_name_ar, $row->starter_name_en) }}</td>
                            <td data-label="{{ __('finance_daily.columns.actions') }}" class="d-flex flex-wrap gap-2">
                                @if($usable && $editorEnabled)<a class="btn btn-sm btn-primary" href="{{ route('staff.finance-daily-report.edit', ['date' => $row->business_date, 'lang' => $locale]) }}">{{ __('finance_daily.open') }}<span class="visually-hidden"> {{ $row->business_date }}</span></a>@endif
                                @if($usable)<a class="btn btn-sm btn-outline-primary" href="{{ route('staff.finance-daily-report.download', ['date' => $row->business_date, 'lang' => $locale]) }}">{{ __('finance_daily.download') }}<span class="visually-hidden"> {{ $row->business_date }}</span></a>@endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @include('visa.requests._pagination', ['paginator' => $reports])
        <p class="small text-body-secondary mt-3 mb-0">{{ __('finance_daily.time_note') }}</p>
    </div>
</section>
@endsection
