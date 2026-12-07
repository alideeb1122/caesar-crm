{{-- FIN-ANNUAL-WORKBOOK: submit an opened annual day with the save version shown here. FinanceAnnualReports re-checks everything
     (member, day, newest version, nobody editing, trusted figures) and refuses rather than submitting another save. --}}
@if(($row->annual ?? false) && $row->submitted_at === null && $row->source === 'onlyoffice' && \App\Finance\FinanceDailyReports::usable($row->state))
    <form method="post" action="{{ route('staff.finance-daily-report.submit', ['date' => $row->business_date]) }}" data-finance-annual-submit="{{ $row->business_date }}">
        @csrf
        <input type="hidden" name="lang" value="{{ $locale }}">
        <input type="hidden" name="version" value="{{ $row->version_number }}">
        <button class="btn btn-sm btn-success" type="submit" title="{{ __('finance_daily.submit_help', ['version' => $row->version_number, 'time' => \App\Finance\FinanceDailyReports::local($row->version_created_at)]) }}"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ __('finance_daily.submit') }}<span class="visually-hidden"> {{ $row->business_date }}</span></button>
    </form>
@endif
