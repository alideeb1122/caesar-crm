{{-- The same filter, latest uploads and history on the Finance and Owner pages. $listRoute and $downloadRoute name the area's routes. --}}
@php
    $filtered = $filters['type'] !== '' || $filters['date'] !== '';
@endphp
@if($filters['invalid'])
    <div class="alert alert-warning" role="status"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('finance_reports.invalid_filters') }}</div>
@endif
<section class="card mb-6" aria-labelledby="finance-reports-latest-title">
    <div class="card-header"><h2 id="finance-reports-latest-title" class="h5 mb-0"><i class="ti tabler-clock" aria-hidden="true"></i> {{ __('finance_reports.latest_title') }}</h2></div>
    <div class="card-body">@include('finance.reports._table', ['rows' => $latest, 'caption' => __('finance_reports.latest_title'), 'emptyText' => __('finance_reports.empty')])</div>
</section>
<section class="card mb-6" aria-labelledby="finance-reports-history-title">
    <div class="card-header"><h2 id="finance-reports-history-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('finance_reports.history_title') }}</h2></div>
    <div class="card-body">
        <form method="get" action="{{ route($listRoute) }}" class="visa-request-filters finance-delivery-filters mb-5">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="finance-reports-type">{{ __('finance_reports.type') }}</label>
                <select class="form-select" id="finance-reports-type" name="type">
                    <option value="">{{ __('finance_reports.all_types') }}</option>
                    @foreach(\App\Finance\FinanceReportPeriod::TYPES as $type)<option value="{{ $type }}" @selected($filters['type'] === $type)>{{ __('finance_reports.types.'.$type) }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="form-label" for="finance-reports-date">{{ __('finance_reports.date') }}</label>
                <input class="form-control" id="finance-reports-date" name="date" type="date" dir="ltr" value="{{ $filters['date'] }}" aria-describedby="finance-reports-date-help">
                <p id="finance-reports-date-help" class="form-text mb-0">{{ __('finance_reports.date_help') }}</p>
            </div>
            <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i> {{ __('finance_reports.apply') }}</button>
            @if($filtered)<a class="btn btn-label-secondary" href="{{ route($listRoute, ['lang' => $locale]) }}">{{ __('finance_reports.reset') }}</a>@endif
        </form>
        @if($filters['period'] !== null)
            <p class="fw-medium" role="status" data-finance-report-period>{{ __('finance_reports.filter_period', ['period' => __('finance_reports.periods.'.$filters['type'], ['start' => $filters['period']['start'], 'end' => $filters['period']['end'], 'month' => substr($filters['period']['start'], 0, 7)])]) }}</p>
        @elseif($filters['date'] !== '')
            <p class="fw-medium" role="status" data-finance-report-period>{{ __('finance_reports.filter_date', ['date' => $filters['date']]) }}</p>
        @endif
        <p class="small text-body-secondary">{{ __('finance_reports.time_note') }}</p>
        @include('finance.reports._table', ['rows' => $history->getCollection(), 'caption' => __('finance_reports.history_title'), 'emptyText' => $filtered || $history->currentPage() > 1 ? __('finance_reports.empty_filtered') : __('finance_reports.empty')])
        @include('visa.requests._pagination', ['paginator' => $history])
    </div>
</section>
