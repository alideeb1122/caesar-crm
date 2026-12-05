{{-- FIN-DAILY-REPORT: today's report first. Opening is a POST (start or find the date's report, never replace it); FinanceDailyReports
     re-authorizes the Finance account. $report is today's row or null, $template 'none', 'unapproved' or 'approved'. --}}
@php
    $todayState = $report?->state;
    $saverName = $report === null ? '' : (string) (($locale === 'ar' ? $report->saver_name_ar : $report->saver_name_en) ?: $report->saver_name_ar);
@endphp
<section class="card mb-6" aria-labelledby="finance-daily-today-title" data-finance-daily-today="{{ $todayState ?? 'not_started' }}">
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-4">
        <div>
            <p class="text-body-secondary small mb-1">{{ __('finance_daily.title') }}</p>
            <h2 id="finance-daily-today-title" class="h4 mb-1">{{ __('finance_daily.home_title') }}</h2>
            <p class="mb-1">{{ __('finance_daily.today', ['date' => $today]) }}</p>
            @if($report === null)
                <p class="small text-body-secondary mb-0">{{ __('finance_daily.not_started') }}</p>
            @elseif($report->source === 'onlyoffice')
                <p class="small text-body-secondary mb-0" data-finance-daily-last-save>{{ __('finance_daily.last_save', ['time' => \App\Finance\FinanceDailyReports::local($report->version_created_at), 'name' => $saverName]) }}
                    · {{ __('finance_daily.states.'.$todayState) }}</p>
            @else
                <p class="small text-body-secondary mb-0">{{ __('finance_daily.not_saved_yet') }}</p>
            @endif
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if($report !== null || $template !== 'none')
                <form method="post" action="{{ route('staff.finance-daily-report.open') }}">
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <input type="hidden" name="date" value="{{ $today }}">
                    <button class="btn btn-primary" type="submit"><i class="ti tabler-table" aria-hidden="true"></i> {{ __('finance_daily.open_today') }}</button>
                </form>
            @endif
            <a class="btn btn-sm btn-label-secondary" href="{{ route('staff.finance-daily-report.index', ['lang' => $locale]) }}">{{ __('finance_daily.previous_reports') }}</a>
        </div>
    </div>
    @if($report === null && $template === 'none')
        <div class="card-body pt-0"><p class="small text-warning-emphasis mb-0" role="status">{{ __('finance_daily.template_none_notice') }}</p></div>
    @elseif($template === 'unapproved')
        <div class="card-body pt-0"><p class="small text-body-secondary mb-0" role="note">{{ __('finance_daily.template_unapproved_notice') }}</p></div>
    @endif
</section>
