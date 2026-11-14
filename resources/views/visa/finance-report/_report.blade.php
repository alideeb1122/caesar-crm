{{-- S15-VISA-FIN read-only report body shared by the head and Owner pages. $listRoute names the reader's route; $deliveryRoute its finance notice detail. --}}
@include('finance.delivery._assets')
@php
    $name = fn (?string $ar, ?string $en): ?string => ($locale === 'en' ? ($en ?: $ar) : ($ar ?: $en)) ?: null;
    $unknown = \App\Visa\VisaFinanceReportLedger::UNKNOWN;
    $withDepartment = $departments->count() > 1;
    $advanced = $filters['from'] !== '' || $filters['q'] !== '' || $filters['currency'] !== '' || $filters['payment'] !== '' || $filters['kind'] !== '' || $filters['department'] !== '';
    $filtered = $advanced;
    $money = ['sale', 'cost', 'result', 'refund_to', 'refund_from', 'refund_result'];
@endphp
<div class="page-heading"><div><h1>{{ __('visa_finance_report.title') }}</h1><p>{{ __('visa_finance_report.help') }}</p></div></div>
<div class="alert alert-info" role="note"><i class="ti tabler-info-circle" aria-hidden="true"></i> {{ __('visa_finance_report.source_note') }} {{ __('visa_finance_report.time_note') }}</div>
@if(session('visa_finance_export') === 'too_large')
    <div class="alert alert-warning" role="alert"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_finance_report.export_too_large', ['max' => \App\Visa\VisaFinanceReport::EXPORT_MAX_LINES]) }}</div>
@endif
@if($filters['invalid'])
    <div class="alert alert-warning" role="status"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_finance_report.invalid_filters') }}</div>
@endif
<section class="card mb-6" aria-labelledby="visa-finance-filter-title">
    <div class="card-body">
        <h2 id="visa-finance-filter-title" class="visually-hidden">{{ __('visa_finance_report.apply') }}</h2>
        <form method="get" action="{{ route($listRoute) }}" class="visa-finance-report-form">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="visa-request-filters finance-delivery-filters">
                <div>
                    <label class="form-label" for="visa-finance-month">{{ __('visa_finance_report.month') }}</label>
                    <input class="form-control" id="visa-finance-month" name="month" type="month" dir="ltr" value="{{ $filters['month'] }}">
                </div>
                <div>
                    <label class="form-label" for="visa-finance-per-page">{{ __('visa_finance_report.per_page') }}</label>
                    <select class="form-select" id="visa-finance-per-page" name="per_page">@foreach(\App\Visa\VisaFinanceReport::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $filters['per_page'])>{{ $size }}</option>@endforeach</select>
                </div>
                <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i> {{ __('visa_finance_report.apply') }}</button>
                @if($filtered)<a class="btn btn-label-secondary" href="{{ route($listRoute, ['lang' => $locale, 'month' => $filters['month'], 'per_page' => $filters['per_page']]) }}">{{ __('visa_finance_report.reset') }}</a>@endif
            </div>
            <details class="mt-4" data-visa-finance-advanced @if($advanced) open @endif>
                <summary class="fw-medium">{{ __('visa_finance_report.advanced') }}</summary>
                <div class="visa-request-filters finance-delivery-filters mt-3">
                    <div>
                        <label class="form-label" for="visa-finance-from">{{ __('visa_finance_report.from') }}</label>
                        <input class="form-control" id="visa-finance-from" name="from" type="date" dir="ltr" value="{{ $filters['from'] }}" aria-describedby="visa-finance-range-help">
                    </div>
                    <div>
                        <label class="form-label" for="visa-finance-to">{{ __('visa_finance_report.to') }}</label>
                        <input class="form-control" id="visa-finance-to" name="to" type="date" dir="ltr" value="{{ $filters['to'] }}" aria-describedby="visa-finance-range-help">
                        <p id="visa-finance-range-help" class="form-text mb-0">{{ __('visa_finance_report.range_help', ['days' => \App\Visa\VisaFinanceReport::MAX_DAYS]) }}</p>
                    </div>
                    <div>
                        <label class="form-label" for="visa-finance-q">{{ __('visa_finance_report.q') }}</label>
                        <input class="form-control" id="visa-finance-q" name="q" type="search" dir="ltr" maxlength="{{ \App\Visa\VisaFinanceReport::SEARCH_MAX }}" autocomplete="off" value="{{ $filters['q'] }}" aria-describedby="visa-finance-q-help">
                        <p id="visa-finance-q-help" class="form-text mb-0">{{ __('visa_finance_report.q_help') }}</p>
                    </div>
                    <div>
                        <label class="form-label" for="visa-finance-currency">{{ __('visa_finance_report.currency') }}</label>
                        <select class="form-select" id="visa-finance-currency" name="currency" dir="ltr">
                            <option value="">{{ __('visa_finance_report.all') }}</option>
                            @foreach(\App\Visa\VisaRequestInput::CURRENCIES as $currency)<option value="{{ $currency }}" @selected($filters['currency'] === $currency)>{{ $currency }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="visa-finance-payment">{{ __('visa_finance_report.payment') }}</label>
                        <select class="form-select" id="visa-finance-payment" name="payment">
                            <option value="">{{ __('visa_finance_report.all') }}</option>
                            @foreach(\App\Visa\VisaFinanceReport::PAYMENTS as $payment)<option value="{{ $payment }}" @selected($filters['payment'] === $payment)>{{ __('visa_finance_report.payments.'.$payment) }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="visa-finance-kind">{{ __('visa_finance_report.kind') }}</label>
                        <select class="form-select" id="visa-finance-kind" name="kind">
                            <option value="">{{ __('visa_finance_report.all') }}</option>
                            @foreach(\App\Visa\VisaFinanceReportLedger::KINDS as $kind)<option value="{{ $kind }}" @selected($filters['kind'] === $kind)>{{ __('visa_finance_report.kinds.'.$kind) }}</option>@endforeach
                        </select>
                    </div>
                    @if($departments->count() > 1)
                        <div>
                            <label class="form-label" for="visa-finance-department">{{ __('visa_finance_report.department') }}</label>
                            <select class="form-select" id="visa-finance-department" name="department">
                                <option value="">{{ __('visa_finance_report.all') }}</option>
                                @foreach($departments as $option)<option value="{{ $option->id }}" @selected($filters['department'] === (string) $option->id)>{{ $name($option->name_ar, $option->name_en) }}</option>@endforeach
                            </select>
                        </div>
                    @endif
                </div>
            </details>
        </form>
        <p class="text-body-secondary small mt-4 mb-0">{{ __('visa_finance_report.period', ['from' => $period['from'], 'to' => $period['to']]) }}</p>
        @isset($exportRoute)
            {{-- The same validated filters; every matching line is exported, not only this page. --}}
            <div class="visa-request-actions mt-3" data-visa-finance-export>
                @foreach(['pdf' => 'file-type-pdf', 'xlsx' => 'file-spreadsheet'] as $format => $icon)
                    <a class="btn btn-sm btn-outline-secondary" href="{{ route($exportRoute, ['format' => $format, 'lang' => $locale] + array_diff_key($context, ['per_page' => true])) }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i> {{ __('visa_finance_report.export_'.$format) }}</a>
                @endforeach
                <span class="small text-body-secondary">{{ __('visa_finance_report.export_note', ['max' => \App\Visa\VisaFinanceReport::EXPORT_MAX_LINES]) }}</span>
            </div>
        @endisset
    </div>
</section>

@php
    $cell = function (?string $value) use ($unknown): string {
        if ($value === $unknown) {
            return '<span class="badge bg-label-warning" title="'.e(__('visa_finance_report.unknown_title')).'">'.e(__('visa_finance_report.unknown')).'</span>';
        }

        return $value === null ? e(__('visa_finance_report.none')) : '<bdi dir="ltr">'.e($value).'</bdi>';
    };
@endphp
<section class="card mb-6" aria-labelledby="visa-finance-totals-title" data-visa-finance-totals>
    <div class="card-header"><h2 id="visa-finance-totals-title" class="h5 mb-0"><i class="ti tabler-sum" aria-hidden="true"></i> {{ __('visa_finance_report.totals_title') }}</h2><p class="small text-body-secondary mb-0">{{ __('visa_finance_report.totals_note') }}</p></div>
    <div class="card-body">
        @if($totals === [])
            <p class="mb-0" role="status">{{ $filtered ? __('visa_finance_report.empty_filtered') : __('visa_finance_report.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('visa_finance_report.totals_title') }}</caption>
                    <thead><tr><th scope="col">{{ __('visa_finance_report.currency') }}</th><th scope="col">{{ __('visa_finance_report.lines') }}</th>@foreach($money as $field)<th scope="col">{{ __('visa_finance_report.columns.'.$field) }}</th>@endforeach</tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($totals as $currency => $total)
                        <tr data-currency-total="{{ $currency }}">
                            <th scope="row" data-label="{{ __('visa_finance_report.currency') }}"><bdi dir="ltr">{{ $currency }}</bdi></th>
                            <td data-label="{{ __('visa_finance_report.lines') }}">{{ $total['lines'] }}</td>
                            @foreach($money as $field)
                                <td data-label="{{ __('visa_finance_report.columns.'.$field) }}" data-field="{{ $field }}">{!! $cell($total[$field]) !!}@if(($total['unknown'][$field] ?? 0) > 0)<span class="d-block small text-warning">{{ __('visa_finance_report.unknown_count', ['count' => $total['unknown'][$field]]) }}</span>@endif</td>
                            @endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>

@foreach(collect($lines->items())->groupBy('currency') as $currency => $section)
    <section class="card mb-6" aria-labelledby="visa-finance-section-{{ $currency }}" data-currency-section="{{ $currency }}">
        <div class="card-header"><h2 id="visa-finance-section-{{ $currency }}" class="h5 mb-0">{{ __('visa_finance_report.section', ['currency' => $currency]) }}</h2></div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('visa_finance_report.section', ['currency' => $currency]) }}</caption>
                    <thead><tr>
                        @foreach(['at', 'reference', 'kind', ...($withDepartment ? ['department'] : []), 'country', 'type', 'supplier', 'payment', 'status', ...$money] as $column)<th scope="col">{{ __('visa_finance_report.columns.'.$column) }}</th>@endforeach
                    </tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($section as $line)
                        @php($record = $line['record'])
                        <tr data-notice="{{ $line['notice_id'] }}" data-part="{{ $line['part'] }}">
                            <td data-label="{{ __('visa_finance_report.columns.at') }}"><time dir="ltr" datetime="{{ str_replace(' ', 'T', substr($line['at'], 0, 19)) }}Z">{{ \App\Visa\VisaFinanceReport::local($line['at']) }}</time></td>
                            <td data-label="{{ __('visa_finance_report.columns.reference') }}"><bdi dir="ltr" class="fw-medium visa-request-pid">{{ $line['public_id'] }}</bdi></td>
                            <td data-label="{{ __('visa_finance_report.columns.kind') }}">
                                {{ __('visa_finance_report.kinds.'.$line['kind']) }}
                                <span class="d-block small text-body-secondary">{{ __('visa_finance_report.parts.'.$line['part']) }}</span>
                                @if($line['original'] !== null)
                                    <a class="d-block small" href="{{ route($deliveryRoute, ['id' => $line['original']['id'], 'lang' => $locale]) }}">{{ __('visa_finance_report.original', ['at' => \App\Visa\VisaFinanceReport::local($line['original']['at'])]) }}</a>
                                    @if($line['previous']['id'] !== $line['original']['id'])<span class="d-block small text-body-secondary">{{ __('visa_finance_report.previous', ['at' => \App\Visa\VisaFinanceReport::local($line['previous']['at'])]) }}</span>@endif
                                @endif
                            </td>
                            @if($withDepartment)<td data-label="{{ __('visa_finance_report.columns.department') }}">{{ $name($record->department_ar, $record->department_en) }}</td>@endif
                            <td data-label="{{ __('visa_finance_report.columns.country') }}">{{ $name($record->country_ar, $record->country_en) ?? __('visa_finance_report.none') }}</td>
                            <td data-label="{{ __('visa_finance_report.columns.type') }}">{{ $name($record->visa_type_ar, $record->visa_type_en) ?? $name($record->service_ar, $record->service_en) ?? __('visa_finance_report.other_mode') }}</td>
                            <td data-label="{{ __('visa_finance_report.columns.supplier') }}">{{ $name($record->supplier_ar, $record->supplier_en) ?? $record->custom_supplier ?: __('visa_finance_report.none') }}</td>
                            <td data-label="{{ __('visa_finance_report.columns.payment') }}">{{ __('visa_finance_report.payments.'.$line['payment']) }}</td>
                            <td data-label="{{ __('visa_finance_report.columns.status') }}">{{ __('visa_finance_report.statuses.'.$line['status']) }}</td>
                            @foreach($money as $field)<td data-label="{{ __('visa_finance_report.columns.'.$field) }}" data-field="{{ $field }}">{!! $cell($line[$field]) !!}</td>@endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </section>
@endforeach
@include('visa.requests._pagination', ['paginator' => $lines])
