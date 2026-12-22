@extends('staff.layout')
{{-- FIN-REPORTS Finance group page: three upload forms and the shared history. FinanceReports re-authorizes every request. --}}
@php
    $catalogTitle = __('finance_reports.title');
    $inputs = ['daily' => 'date', 'weekly' => 'date', 'monthly' => 'month'];
    $today = \App\Finance\FinanceReportPeriod::today();
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('finance_reports.title') }}</h1><p>{{ __('finance_reports.help') }}</p></div></div>
@if(session('status'))
    <div class="alert alert-success" role="status"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ session('status') }}</div>
@endif
<div class="alert alert-info" role="note"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('finance_reports.not_scanned') }}</div>
<section aria-labelledby="finance-report-upload-title" class="mb-6">
    <h2 id="finance-report-upload-title" class="h5">{{ __('finance_reports.upload_section') }}</h2>
    <div class="row g-6">
        @foreach($inputs as $type => $input)
            <div class="col-lg-4">
                <section class="card h-100" id="finance-report-upload-{{ $type }}" aria-labelledby="finance-report-upload-{{ $type }}-title">
                    <div class="card-header"><h3 id="finance-report-upload-{{ $type }}-title" class="h6 mb-0"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('finance_reports.upload_titles.'.$type) }}</h3></div>
                    <div class="card-body">
                        @if(old('type') === $type && $errors->any())
                            <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
                        @endif
                        <form data-busy-form method="post" action="{{ route('staff.finance-reports.store') }}" enctype="multipart/form-data" class="d-grid gap-3">
                            @csrf
                            <input type="hidden" name="lang" value="{{ $locale }}">
                            <input type="hidden" name="type" value="{{ $type }}">
                            <div>
                                <label class="form-label" for="finance-report-{{ $type }}-period">{{ __('finance_reports.period_fields.'.$type) }}</label>
                                <input class="form-control" id="finance-report-{{ $type }}-period" name="period" type="{{ $input }}" dir="ltr" required
                                    max="{{ $input === 'month' ? substr($today, 0, 7) : $today }}" value="{{ old('type') === $type ? old('period') : '' }}"
                                    @if($type === 'weekly') aria-describedby="finance-report-weekly-help" @endif>
                                @if($type === 'weekly')<p id="finance-report-weekly-help" class="form-text mb-0">{{ __('finance_reports.week_help') }}</p>@endif
                            </div>
                            <div>
                                <label class="form-label" for="finance-report-{{ $type }}-file">{{ __('finance_reports.file') }}</label>
                                <input class="form-control" id="finance-report-{{ $type }}-file" name="file" type="file" required accept=".docx,.xlsx,.pptx,.pdf,.jpg,.jpeg,.png,.webp" aria-describedby="finance-report-{{ $type }}-file-help">
                                <p id="finance-report-{{ $type }}-file-help" class="form-text mb-0">{{ __('finance_reports.file_help') }}</p>
                            </div>
                            <button class="btn btn-primary" type="submit"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('finance_reports.upload') }}</button>
                        </form>
                    </div>
                </section>
            </div>
        @endforeach
    </div>
</section>
@include('finance.reports._lists', ['listRoute' => 'staff.finance-reports.index', 'downloadRoute' => 'staff.finance-reports.download'])
@endsection
