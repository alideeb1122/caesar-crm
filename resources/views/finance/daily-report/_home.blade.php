{{-- FIN-DAILY-REPORT: the active Finance account's home starts with today's report and the headline figures, instead of the
     general welcome notice. $financeDaily is 'unavailable' when the read failed, never shown as an empty report. --}}
@if($financeDaily === 'unavailable')
    <div class="page-heading"><div><h1>{{ __('finance_daily.title') }}</h1></div></div>
    <div class="alert alert-warning" role="status" data-finance-daily-home="unavailable">{{ __('finance_daily.report_states.read_failed') }}</div>
@else
    <div class="page-heading"><div><h1>{{ __('staff.welcome', ['name' => \App\Identity\AccountName::display($user->display_name_ar, $user->display_name_en, $locale)]) }}</h1><p>{{ __('staff.role') }}: {{ __('staff.'.$role) }} · {{ $locale === 'ar' ? $department->name_ar : $department->name_en }}</p></div></div>
    @include('finance.daily-report._today', ['today' => $financeDaily['today'], 'report' => $financeDaily['report'], 'template' => $financeDaily['template'], 'annualYear' => $financeDaily['annualYear'] ?? null])
    @include('finance.daily-report._headline', ['headline' => $financeDaily['headline']])
@endif
