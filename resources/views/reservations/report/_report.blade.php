{{-- S18-RES-REPORTS A read-only body shared by the head and Owner pages. Tickets and ground stay separate; every amount shows its own currency. --}}
@include('finance.delivery._assets')
@php
    $name = fn (?string $ar, ?string $en): ?string => ($locale === 'en' ? ($en ?: $ar) : ($ar ?: $en)) ?: null;
    $withDepartment = $departments->count() > 1;
    $advanced = $filters['from'] !== '' || $filters['q'] !== '' || $filters['currency'] !== '' || $filters['operation'] !== '' || $filters['department'] !== ''
        || $filters['creator'] !== '' || $filters['finance'] !== '' || $filters['payment'] !== '';
    $time = fn (string $utc): string => '<time dir="ltr" datetime="'.e(str_replace(' ', 'T', substr($utc, 0, 19))).'Z">'.e(\App\Reservations\ReservationReport::local($utc)).'</time>';
    $amount = fn (string $value, string $currency): string => '<bdi dir="ltr">'.e($value.' '.$currency).'</bdi>';
    $customer = fn (object $row): string => $row->customer_type === 'agent_representative'
        ? trim($row->agent_rep_name.($row->customer_name !== null ? ' / '.$row->customer_name : '')) : (string) $row->customer_name;
    $ticketMoney = ['sale', 'cost', 'profit', 'refund_to', 'refund_from', 'refund_result'];
    $groundMoney = ['sale', 'cost', 'result'];
@endphp
<div class="page-heading"><div><h1>{{ __('reservation_report.title') }}</h1><p>{{ __('reservation_report.help') }}</p></div></div>
<div class="alert alert-info" role="note" data-report-basis="created_at"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('reservation_report.time_note') }} {{ __('reservation_report.correction_note') }}</div>
@if($filters['invalid'])
    <div class="alert alert-warning" role="status" data-report-ignored="{{ implode(' ', $filters['ignored']) }}"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('reservation_report.invalid_filters') }}
        <ul class="mb-0 mt-2">@foreach($filters['ignored'] as $field)<li>{{ __('reservation_report.ignored.'.$field) }}</li>@endforeach</ul>
        <span class="d-block mt-2 fw-medium">{{ __('reservation_report.period', ['from' => $period['from'], 'to' => $period['to']]) }}</span>
    </div>
@endif
<section class="card mb-6" aria-labelledby="reservation-report-filter-title">
    <div class="card-body">
        <h2 id="reservation-report-filter-title" class="visually-hidden">{{ __('reservation_report.apply') }}</h2>
        <form method="get" action="{{ route($listRoute) }}">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="visa-request-filters finance-delivery-filters">
                <div>
                    <label class="form-label" for="reservation-report-month">{{ __('reservation_report.month') }}</label>
                    <input class="form-control" id="reservation-report-month" name="month" type="month" dir="ltr" value="{{ $filters['month'] }}">
                </div>
                <div>
                    <label class="form-label" for="reservation-report-per-page">{{ __('reservation_report.per_page') }}</label>
                    <select class="form-select" id="reservation-report-per-page" name="per_page">@foreach(\App\Reservations\ReservationReport::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $filters['per_page'])>{{ $size }}</option>@endforeach</select>
                </div>
                <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i> {{ __('reservation_report.apply') }}</button>
                @if($advanced)<a class="btn btn-label-secondary" href="{{ route($listRoute, ['lang' => $locale, 'month' => $filters['month'], 'per_page' => $filters['per_page']]) }}">{{ __('reservation_report.reset') }}</a>@endif
            </div>
            <details class="mt-4" @if($advanced) open @endif>
                <summary class="fw-medium">{{ __('reservation_report.advanced') }}</summary>
                <div class="visa-request-filters finance-delivery-filters mt-3">
                    <div>
                        <label class="form-label" for="reservation-report-from">{{ __('reservation_report.from') }}</label>
                        <input class="form-control" id="reservation-report-from" name="from" type="date" dir="ltr" value="{{ $filters['from'] }}" aria-describedby="reservation-report-range-help">
                    </div>
                    <div>
                        <label class="form-label" for="reservation-report-to">{{ __('reservation_report.to') }}</label>
                        <input class="form-control" id="reservation-report-to" name="to" type="date" dir="ltr" value="{{ $filters['to'] }}" aria-describedby="reservation-report-range-help">
                        <p id="reservation-report-range-help" class="form-text mb-0">{{ __('reservation_report.range_help') }}</p>
                    </div>
                    <div>
                        <label class="form-label" for="reservation-report-q">{{ __('reservation_report.q') }}</label>
                        <input class="form-control" id="reservation-report-q" name="q" type="search" maxlength="{{ \App\Reservations\ReservationReport::SEARCH_MAX }}" autocomplete="off" value="{{ $filters['q'] }}" aria-describedby="reservation-report-q-help">
                        <p id="reservation-report-q-help" class="form-text mb-0">{{ __('reservation_report.q_help') }}</p>
                    </div>
                    <div>
                        <label class="form-label" for="reservation-report-currency">{{ __('reservation_report.currency') }}</label>
                        <select class="form-select" id="reservation-report-currency" name="currency" dir="ltr">
                            <option value="">{{ __('reservation_report.all') }}</option>
                            @foreach(\App\Reservations\TicketInput::CURRENCIES as $currency)<option value="{{ $currency }}" @selected($filters['currency'] === $currency)>{{ $currency }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="reservation-report-operation">{{ __('reservation_report.operation') }}</label>
                        <select class="form-select" id="reservation-report-operation" name="operation" aria-describedby="reservation-report-operation-help">
                            <option value="">{{ __('reservation_report.all') }}</option>
                            @foreach(\App\Reservations\TicketInput::OPERATION_TYPES as $operation)<option value="{{ $operation }}" @selected($filters['operation'] === $operation)>{{ __('reservation_ticket.operations.'.$operation) }}</option>@endforeach
                        </select>
                        <p id="reservation-report-operation-help" class="form-text mb-0">{{ __('reservation_report.operation_help') }}</p>
                    </div>
                    @if($departments->count() > 1)
                        <div>
                            <label class="form-label" for="reservation-report-department">{{ __('reservation_report.department') }}</label>
                            <select class="form-select" id="reservation-report-department" name="department">
                                <option value="">{{ __('reservation_report.all') }}</option>
                                @foreach($departments as $option)<option value="{{ $option->id }}" @selected($filters['department'] === (string) $option->id)>{{ $name($option->name_ar, $option->name_en) }}</option>@endforeach
                            </select>
                        </div>
                    @endif
                    {{-- S18-RES-REPORTS C: each filter applies to both tables and says what it means. --}}
                    <div>
                        <label class="form-label" for="reservation-report-creator">{{ __('reservation_report.creator') }}</label>
                        <select class="form-select" id="reservation-report-creator" name="creator" aria-describedby="reservation-report-creator-help">
                            <option value="">{{ __('reservation_report.all') }}</option>
                            @foreach($creators as $option)<option value="{{ $option->id }}" @selected($filters['creator'] === (string) $option->id)>{{ $name($option->display_name_ar, $option->display_name_en) ?? '#'.$option->id }}</option>@endforeach
                        </select>
                        <p id="reservation-report-creator-help" class="form-text mb-0">{{ __('reservation_report.creator_help') }}</p>
                    </div>
                    <div>
                        <label class="form-label" for="reservation-report-payment">{{ __('reservation_report.payment') }}</label>
                        <select class="form-select" id="reservation-report-payment" name="payment" aria-describedby="reservation-report-payment-help">
                            <option value="">{{ __('reservation_report.all') }}</option>
                            @foreach(\App\Reservations\TicketInput::PAYMENT_STATUSES as $payment)<option value="{{ $payment }}" @selected($filters['payment'] === $payment)>{{ __('reservation_report.payments.'.$payment) }}</option>@endforeach
                        </select>
                        <p id="reservation-report-payment-help" class="form-text mb-0">{{ __('reservation_report.payment_help') }}</p>
                    </div>
                    <div>
                        <label class="form-label" for="reservation-report-finance">{{ __('reservation_report.finance') }}</label>
                        <select class="form-select" id="reservation-report-finance" name="finance" aria-describedby="reservation-report-finance-help">
                            <option value="">{{ __('reservation_report.all') }}</option>
                            @foreach(\App\Reservations\ReservationReport::FINANCE as $state)<option value="{{ $state }}" @selected($filters['finance'] === $state)>{{ __('reservation_report.finance_states.'.$state) }}</option>@endforeach
                        </select>
                        <p id="reservation-report-finance-help" class="form-text mb-0">{{ __('reservation_report.finance_help') }}</p>
                    </div>
                </div>
            </details>
        </form>
        <p class="text-body-secondary small mt-4 mb-0">{{ __('reservation_report.period', ['from' => $period['from'], 'to' => $period['to']]) }}</p>
    </div>
</section>

{{-- S18-RES-REPORTS B: downloads of the filters applied above; every matching row, never only this page. --}}
<section class="card mb-6" aria-labelledby="reservation-report-export-title" data-report-export>
    <div class="card-body">
        <h2 id="reservation-report-export-title" class="h6">{{ __('reservation_report.export') }}</h2>
        <p class="small text-body-secondary">{{ __('reservation_report.export_note', ['max' => \App\Reservations\ReservationReportPdf::MAX_ROWS]) }}</p>
        @foreach(['tickets' => $tickets->total(), 'ground' => $ground->total()] as $section => $matched)
            @if($matched > \App\Reservations\ReservationReportPdf::MAX_ROWS)
                <div class="alert alert-warning" role="status" data-pdf-limit="{{ $section }}"><i class="ti tabler-alert-triangle" aria-hidden="true"></i>
                    {{ __('reservation_report.pdf_omitted', ['section' => __('reservation_report.'.$section.'_title'), 'matched' => $matched, 'exported' => \App\Reservations\ReservationReportPdf::MAX_ROWS, 'omitted' => $matched - \App\Reservations\ReservationReportPdf::MAX_ROWS]) }}</div>
            @endif
        @endforeach
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-outline-primary" href="{{ route($exportRoute, ['format' => 'pdf', 'lang' => $locale] + $context) }}"><i class="ti tabler-device-floppy" aria-hidden="true"></i> {{ __('reservation_report.export_pdf') }}</a>
            <a class="btn btn-outline-primary" href="{{ route($exportRoute, ['format' => 'tickets-csv', 'lang' => $locale] + $context) }}"><i class="ti tabler-table" aria-hidden="true"></i> {{ __('reservation_report.export_tickets_csv') }}</a>
            <a class="btn btn-outline-primary" href="{{ route($exportRoute, ['format' => 'ground-csv', 'lang' => $locale] + $context) }}"><i class="ti tabler-table" aria-hidden="true"></i> {{ __('reservation_report.export_ground_csv') }}</a>
        </div>
    </div>
</section>

{{-- Air tickets: per-currency totals over every matching ticket, then this page of rows. --}}
<section class="card mb-6" aria-labelledby="reservation-report-tickets-title" data-report-section="tickets">
    <div class="card-header"><h2 id="reservation-report-tickets-title" class="h5 mb-0"><i class="ti tabler-plane" aria-hidden="true"></i> {{ __('reservation_report.tickets_title') }}</h2><p class="small text-body-secondary mb-0">{{ __('reservation_report.totals_note') }}</p></div>
    <div class="card-body">
        @if($ticket_totals === [])
            <p class="mb-0" role="status">{{ __($advanced ? 'reservation_report.empty_filtered' : 'reservation_report.empty_tickets') }}</p>
        @else
            <div class="table-responsive mb-4">
                <table class="table visa-request-table" data-report-totals="tickets">
                    <caption class="visually-hidden">{{ __('reservation_report.tickets_totals') }}</caption>
                    <thead><tr><th scope="col">{{ __('reservation_report.currency') }}</th>@foreach(['records', 'ordinary', 'refunds', 'corrected', ...$ticketMoney] as $field)<th scope="col">{{ __('reservation_report.columns.'.$field) }}</th>@endforeach</tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($ticket_totals as $currency => $total)
                        <tr data-currency-total="{{ $currency }}">
                            <th scope="row" data-label="{{ __('reservation_report.currency') }}"><bdi dir="ltr">{{ $currency }}</bdi></th>
                            @foreach(['records', 'ordinary', 'refunds', 'corrected'] as $field)<td data-label="{{ __('reservation_report.columns.'.$field) }}" data-field="{{ $field }}">{{ $total[$field] }}</td>@endforeach
                            @foreach($ticketMoney as $field)<td data-label="{{ __('reservation_report.columns.'.$field) }}" data-field="{{ $field }}">{!! $amount($total[$field], $currency) !!}</td>@endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @include('reservations.report._creators', ['section' => 'tickets', 'rows' => $ticket_creators, 'counts' => ['records', 'ordinary', 'refunds', 'corrected'], 'money' => $ticketMoney])
            <div class="table-responsive">
                <table class="table visa-request-table" data-report-rows="tickets">
                    <caption class="visually-hidden">{{ __('reservation_report.tickets_title') }}</caption>
                    <thead><tr>
                        @foreach(['reference', 'created_at', 'travel_at', 'operation', ...($withDepartment ? ['department'] : []), 'creator', 'customer', 'passenger', 'pnr', 'supplier', 'sale', 'cost', 'refund_to', 'refund_from', 'result', 'correction'] as $column)<th scope="col">{{ __('reservation_report.columns.'.$column) }}</th>@endforeach
                    </tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($tickets as $row)
                        @php($refund = in_array($row->operation_type, \App\Reservations\TicketInput::REFUND_OPERATIONS, true))
                        <tr data-ticket="{{ $row->public_id }}" @if((int) $row->corrections > 0) data-corrected @endif>
                            <td data-label="{{ __('reservation_report.columns.reference') }}"><a href="{{ route($ticketRoutes.'show', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><bdi dir="ltr" class="fw-medium visa-request-pid">{{ $row->public_id }}</bdi></a></td>
                            <td data-label="{{ __('reservation_report.columns.created_at') }}">{!! $time($row->created_at) !!}</td>
                            <td data-label="{{ __('reservation_report.columns.travel_at') }}">{!! $time($row->flight_at_utc) !!}</td>
                            <td data-label="{{ __('reservation_report.columns.operation') }}">{{ __('reservation_ticket.operations.'.$row->operation_type) }}</td>
                            @if($withDepartment)<td data-label="{{ __('reservation_report.columns.department') }}">{{ $name($row->department_ar, $row->department_en) }}</td>@endif
                            <td data-label="{{ __('reservation_report.columns.creator') }}">{{ \App\Identity\AccountName::display($row->creator_ar, $row->creator_en, $locale) ?: __('reservation_report.none') }}</td>
                            <td data-label="{{ __('reservation_report.columns.customer') }}">{{ $customer($row) }}</td>
                            <td data-label="{{ __('reservation_report.columns.passenger') }}">{{ $row->passenger_name }}</td>
                            <td data-label="{{ __('reservation_report.columns.pnr') }}"><bdi dir="ltr">{{ $row->pnr }}</bdi></td>
                            <td data-label="{{ __('reservation_report.columns.supplier') }}">{{ $row->supplier_name_snapshot }}</td>
                            @foreach(['sale' => 'total_sale_amount', 'cost' => 'total_cost_amount'] as $field => $column)<td data-label="{{ __('reservation_report.columns.'.$field) }}" data-field="{{ $field }}">{!! $refund ? e(__('reservation_report.none')) : $amount($row->{$column}, $row->currency) !!}</td>@endforeach
                            @foreach(['refund_to' => 'refund_to_customer', 'refund_from' => 'refund_from_supplier'] as $field => $column)<td data-label="{{ __('reservation_report.columns.'.$field) }}" data-field="{{ $field }}">{!! $refund ? $amount($row->{$column}, $row->currency) : e(__('reservation_report.none')) !!}</td>@endforeach
                            <td data-label="{{ __('reservation_report.columns.result') }}" data-field="result" class="{{ str_starts_with($row->result_amount, '-') ? 'text-danger-emphasis' : '' }}">{!! $amount($row->result_amount, $row->currency) !!}</td>
                            <td data-label="{{ __('reservation_report.columns.correction') }}">
                                @if((int) $row->corrections > 0)
                                    <span class="badge bg-label-warning" data-corrected-badge>{{ __('reservation_report.corrected') }}</span>
                                    <span class="d-block small text-body-secondary">{!! __('reservation_report.corrected_at', ['at' => $time($row->corrected_at), 'count' => (int) $row->corrections]) !!}</span>
                                @else
                                    {{ __('reservation_report.none') }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @include('visa.requests._pagination', ['paginator' => $tickets])
        @endif
    </div>
</section>

{{-- Ground transport: its own totals and rows, never added to the tickets. --}}
<section class="card mb-6" aria-labelledby="reservation-report-ground-title" data-report-section="ground">
    <div class="card-header"><h2 id="reservation-report-ground-title" class="h5 mb-0"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('reservation_report.ground_title') }}</h2><p class="small text-body-secondary mb-0">{{ __('reservation_report.totals_note') }}</p></div>
    <div class="card-body">
        @if($ground_totals === [])
            <p class="mb-0" role="status">{{ __($advanced ? 'reservation_report.empty_filtered' : 'reservation_report.empty_ground') }}</p>
        @else
            <div class="table-responsive mb-4">
                <table class="table visa-request-table" data-report-totals="ground">
                    <caption class="visually-hidden">{{ __('reservation_report.ground_totals') }}</caption>
                    <thead><tr><th scope="col">{{ __('reservation_report.currency') }}</th><th scope="col">{{ __('reservation_report.columns.records') }}</th>@foreach($groundMoney as $field)<th scope="col">{{ __('reservation_report.columns.'.$field) }}</th>@endforeach</tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($ground_totals as $currency => $total)
                        <tr data-currency-total="{{ $currency }}">
                            <th scope="row" data-label="{{ __('reservation_report.currency') }}"><bdi dir="ltr">{{ $currency }}</bdi></th>
                            <td data-label="{{ __('reservation_report.columns.records') }}" data-field="records">{{ $total['records'] }}</td>
                            @foreach($groundMoney as $field)<td data-label="{{ __('reservation_report.columns.'.$field) }}" data-field="{{ $field }}">{!! $amount($total[$field], $currency) !!}</td>@endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @include('reservations.report._creators', ['section' => 'ground', 'rows' => $ground_creators, 'counts' => ['records'], 'money' => $groundMoney])
            <div class="table-responsive">
                <table class="table visa-request-table" data-report-rows="ground">
                    <caption class="visually-hidden">{{ __('reservation_report.ground_title') }}</caption>
                    <thead><tr>
                        @foreach(['reference', 'created_at', 'travel_at', ...($withDepartment ? ['department'] : []), 'creator', 'customer', 'passenger', 'route', 'supplier', 'sale', 'cost', 'result'] as $column)<th scope="col">{{ __('reservation_report.columns.'.$column) }}</th>@endforeach
                    </tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($ground as $row)
                        <tr data-ground="{{ $row->public_id }}">
                            <td data-label="{{ __('reservation_report.columns.reference') }}"><a href="{{ route($groundRoutes.'show', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><bdi dir="ltr" class="fw-medium visa-request-pid">{{ $row->public_id }}</bdi></a></td>
                            <td data-label="{{ __('reservation_report.columns.created_at') }}">{!! $time($row->created_at) !!}</td>
                            <td data-label="{{ __('reservation_report.columns.travel_at') }}">{!! $time($row->trip_at_utc) !!}</td>
                            @if($withDepartment)<td data-label="{{ __('reservation_report.columns.department') }}">{{ $name($row->department_ar, $row->department_en) }}</td>@endif
                            <td data-label="{{ __('reservation_report.columns.creator') }}">{{ \App\Identity\AccountName::display($row->creator_ar, $row->creator_en, $locale) ?: __('reservation_report.none') }}</td>
                            <td data-label="{{ __('reservation_report.columns.customer') }}">{{ $customer($row) }}</td>
                            <td data-label="{{ __('reservation_report.columns.passenger') }}">{{ $row->passenger_name }}</td>
                            <td data-label="{{ __('reservation_report.columns.route') }}">{{ __('reservation_report.route', ['from' => $row->origin_location, 'to' => $row->destination_location]) }}</td>
                            <td data-label="{{ __('reservation_report.columns.supplier') }}">{{ $row->supplier_name_snapshot }}</td>
                            @foreach(['sale' => 'total_sale_amount', 'cost' => 'total_cost_amount', 'result' => 'result_amount'] as $field => $column)<td data-label="{{ __('reservation_report.columns.'.$field) }}" data-field="{{ $field }}">{!! $amount($row->{$column}, $row->currency) !!}</td>@endforeach
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @include('visa.requests._pagination', ['paginator' => $ground])
        @endif
    </div>
</section>
