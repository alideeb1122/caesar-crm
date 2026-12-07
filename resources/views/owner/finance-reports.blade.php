@extends('owner.layout')
@section('content')
{{-- Read-only: the Owner browses and downloads Finance reports by period; there is no upload here. --}}
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('finance_reports.owner_title') }}</h1><p>{{ __('finance_reports.owner_help') }}</p></div></div>
{{-- FIN-DAILY-REPORT: the comprehensive report's headline figures and latest saves, read-only; no start, edit or save route exists for the Owner. --}}
<section aria-labelledby="owner-finance-daily-title" class="mb-6" data-owner-finance-daily>
    <h2 id="owner-finance-daily-title" class="h5 mb-1">{{ __('finance_daily.owner_section_title') }}</h2>
    <p class="text-body-secondary small">{{ __('finance_daily.owner_section_help') }}</p>
    @if(($daily ?? null) === 'unavailable')
        <div class="alert alert-warning" role="status" data-owner-finance-daily-state="unavailable">{{ __('finance_daily.report_states.read_failed') }}</div>
    @elseif(is_array($daily ?? null))
        @include('finance.daily-report._headline', ['headline' => $daily['headline']])
        <section class="card" aria-labelledby="owner-finance-daily-recent-title">
            <div class="card-header"><h3 id="owner-finance-daily-recent-title" class="h6 mb-0">{{ __('finance_daily.recent_title') }}</h3></div>
            <div class="card-body">
                @if($daily['recent'] === [])
                    <p class="mb-0" role="status">{{ __('finance_daily.empty') }}</p>
                @else
                    <ul class="list-unstyled mb-0">
                        @foreach($daily['recent'] as $row)
                            @php($usable = \App\Finance\FinanceDailyReports::usable($row->state) && $row->source === 'onlyoffice')
                            <li class="d-flex flex-wrap align-items-center gap-2 {{ $loop->last ? '' : 'mb-3' }}" data-owner-finance-daily-row="{{ $row->business_date }}">
                                <bdi dir="ltr" class="fw-medium">{{ $row->business_date }}</bdi>
                                <span class="small text-body-secondary">{{ __('finance_daily.states.'.$row->state) }}@if($row->source === 'onlyoffice') · <bdi dir="ltr">{{ \App\Finance\FinanceDailyReports::local($row->version_created_at) }}</bdi>@endif</span>
                                @if($row->annual ?? false)<span class="small text-body-secondary" data-owner-finance-annual-day="{{ $row->submission_state }}">· {{ __('finance_daily.annual_today', ['year' => $row->business_year]) }} · {{ __('finance_daily.submission.'.$row->submission_state) }}</span>@endif
                                @if($usable && $dailyViewer)<a class="btn btn-sm btn-outline-primary" href="{{ route('owner.finance-reports.daily.view', ['date' => $row->business_date, 'lang' => $locale]) }}">{{ __('finance_daily.view') }}<span class="visually-hidden"> {{ $row->business_date }}</span></a>@endif
                                @if($usable)<a class="btn btn-sm btn-label-secondary" href="{{ route('owner.finance-reports.daily.download', ['date' => $row->business_date, 'lang' => $locale]) }}">{{ __('finance_daily.download') }}<span class="visually-hidden"> {{ $row->business_date }}</span></a>@endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    @endif
</section>
<div class="alert alert-info" role="note"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('finance_reports.not_scanned') }}</div>
@include('finance.reports._lists', ['listRoute' => 'owner.finance-reports.index', 'downloadRoute' => 'owner.finance-reports.download'])
@endsection
