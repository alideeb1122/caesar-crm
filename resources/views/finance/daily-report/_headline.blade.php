{{-- FIN-DAILY-REPORT headline figures, shared by the Finance home, the report page and the Owner's Finance page. Every figure
     comes frozen from the last persisted save; a missing, failed or unapproved figure shows its state, never zero. --}}
@php
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: ($ar ?: $en));
    $amount = fn (string $value): string => number_format((float) $value, 2, '.', ',');
@endphp
<section class="card mb-6" aria-labelledby="finance-daily-headline-title" data-finance-daily-headline="{{ $headline['date'] === null ? 'none' : $headline['state'] }}">
    <div class="card-header">
        <h2 id="finance-daily-headline-title" class="h5 mb-1"><i class="ti tabler-chart-bar" aria-hidden="true"></i> {{ __('finance_daily.headline_title') }}</h2>
        <p class="text-body-secondary small mb-0">{{ __('finance_daily.headline_help') }}</p>
    </div>
    <div class="card-body">
        @if($headline['date'] === null)
            <p class="mb-0" role="status">{{ __('finance_daily.headline_none') }}</p>
        @else
            <p class="mb-1 fw-medium">{{ ($headline['annual'] ?? false) ? __('finance_daily.headline_annual', ['date' => $headline['date'], 'year' => $headline['year']]) : __('finance_daily.headline_date', ['date' => $headline['date']]) }}</p>
            <p class="small text-body-secondary mb-3" data-finance-daily-saved>{{ __('finance_daily.headline_saved', ['time' => \App\Finance\FinanceDailyReports::local($headline['saved_at']), 'name' => $name($headline['saved_by_ar'], $headline['saved_by_en']), 'version' => $headline['version']]) }}</p>
            {{-- FIN-ANNUAL-WORKBOOK: a submitted day shows its submitted figures; a later different save is reported, never applied. --}}
            @if(($headline['submission'] ?? null) !== null)
                <p class="small text-success mb-3" data-finance-annual-headline="submitted">{{ __('finance_daily.submission_line', ['time' => \App\Finance\FinanceDailyReports::local($headline['submission']['at']), 'name' => $name($headline['submission']['by_ar'], $headline['submission']['by_en']), 'version' => $headline['submission']['version']]) }}</p>
                @if($headline['changed'] ?? false)
                    <p class="small text-warning-emphasis mb-3" role="status" data-finance-annual-changed>{{ __('finance_daily.changed_since') }}</p>
                @endif
            @elseif($headline['annual'] ?? false)
                <p class="small text-body-secondary mb-3" data-finance-annual-headline="draft">{{ __('finance_daily.headline_draft') }}</p>
            @endif
            @if($headline['date'] !== $headline['today'])
                <p class="small text-warning-emphasis mb-3" role="status">{{ __('finance_daily.headline_not_today') }}</p>
            @endif
            @if($headline['state'] !== 'values')
                <div class="alert alert-warning mb-0" role="status" data-finance-daily-state="{{ $headline['state'] }}">
                    {{ __('finance_daily.report_states.'.$headline['state']) }}
                    @if($headline['state'] === 'unavailable' && $headline['reason'] !== null) {{ __('finance_daily.reasons.'.$headline['reason']) }}.@endif
                </div>
            @else
                <div class="row g-4">
                    @foreach([...array_keys(\App\Finance\FinanceDailyReportWorkbook::METRICS), ...array_keys(array_intersect_key(\App\Finance\FinanceDailyReportWorkbook::OPTIONAL_METRICS, $headline['metrics'] ?? []))] as $metric)
                        <div class="col-md-4">
                            <div class="border rounded p-3 h-100" data-finance-daily-metric="{{ $metric }}">
                                <h3 class="h6 mb-3">{{ __('finance_daily.metrics.'.$metric) }}</h3>
                                @if($metric === 'revenue')
                                    <p class="small text-body-secondary mb-3" data-finance-daily-revenue-date="{{ $headline['previous_date'] }}">{{ __('finance_daily.revenue_dated', ['date' => $headline['previous_date']]) }}</p>
                                @endif
                                @forelse($headline['metrics'][$metric] ?? [] as $currency => $figure)
                                    <div class="{{ $loop->last ? '' : 'mb-3' }}" data-finance-daily-figure="{{ $metric }}.{{ $currency }}">
                                        <div class="small text-body-secondary">{{ __('finance_daily.currencies.'.$currency) }}</div>
                                        @if($figure['state'] === 'ok')
                                            <div class="fs-5 fw-semibold"><bdi dir="ltr">{{ $amount($figure['value']) }}</bdi></div>
                                            @if($metric === 'revenue')
                                            @elseif($figure['difference'] !== null)
                                                <div class="small text-body-secondary">{{ __('finance_daily.compare', ['date' => $headline['previous_date']]) }}: <bdi dir="ltr" data-finance-daily-difference>{{ $figure['difference'] }}</bdi></div>
                                            @elseif($headline['previous_state'] === 'missing')
                                                <div class="small text-body-secondary">{{ __('finance_daily.no_previous', ['date' => $headline['previous_date']]) }}</div>
                                            @else
                                                <div class="small text-body-secondary">{{ __('finance_daily.previous_blank', ['date' => $headline['previous_date']]) }}</div>
                                            @endif
                                        @else
                                            <div class="fs-5 fw-semibold" aria-hidden="true">{{ __('finance_daily.blank') }}</div>
                                            <div class="small text-warning-emphasis" data-finance-daily-figure-state="{{ $figure['state'] }}">{{ __('finance_daily.figure_states.'.$figure['state']) }}</div>
                                        @endif
                                    </div>
                                @empty
                                    <div class="fs-5 fw-semibold" aria-hidden="true">{{ __('finance_daily.blank') }}</div>
                                @endforelse
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        @endif
        <p class="small text-body-secondary mt-3 mb-0">{{ __('finance_daily.time_note') }}</p>
    </div>
</section>
