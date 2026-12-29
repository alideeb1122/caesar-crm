@extends($shellLayout ?? 'staff.layout')
@php
    // The same form corrects a saved ticket ($ticket set, department head, or the Owner's exceptional correction through
    // the Owner routes): prefilled values, reason and file changes. The Owner never reaches the create form.
    $ticket ??= null;
    $ticketRoutes ??= 'staff.reservation-tickets.';
    $catalogTitle = $ticket ? __('reservation_ticket_ui.correct_title', ['id' => $ticket->public_id]) : __('reservation_ticket_ui.create_title');
    $formRoute = $ticket ? [$ticketRoutes.'edit', ['publicId' => $ticket->public_id]] : ['staff.reservation-tickets.create', []];
    $removed = $ticket ? array_map('strval', $removed ?? []) : [];
    $bag = $errors->getBag('default');
    // Old values are untrusted shapes: only strings are restored; files are never restored.
    $value = fn (string $field): string => is_string($old[$field] ?? null) ? $old[$field] : '';
    $id = fn (string $field): string => 'ticket-'.str_replace('_', '-', $field);
    $error = fn (string $field): ?string => $bag->has($field) ? $id($field).'-error' : null;
    $described = fn (string $field, string $help = ''): string => trim($help.' '.$error($field));
    $supplierName = fn (object $row): string => ($locale === 'ar' ? $row->name_ar : ($row->name_en ?: $row->name_ar));
    $choices = [
        'customer_type' => __('reservation_ticket_ui.customer_types'),
        'payment_status' => \App\Reservations\TicketInput::paymentChoices($ticket->payment_status ?? null),
        'cash_location' => __('reservation_ticket_ui.cash_locations'),
    ];
    $listed = collect($options?->items() ?? [])->reject(fn ($row) => $chosen !== null && (int) $row->id === (int) $chosen->id);
    $summary = $failed ? collect($bag->toArray())->map(fn ($messages, $field) => ['field' => $field, 'message' => $messages[0]]) : collect();
    // RES-PAY-28: receipt method and transfer channel per cash location, as on a Visa request. A posted value is reselected in
    // its posted location's group, or in the first group offering it, so a refused value is never silently dropped.
    // $legacyCashLocation is set only when correcting a cash ticket saved before methods were recorded: its method may stay empty.
    $legacyCashLocation ??= null;
    $cashDetails = \App\Visa\VisaRequestInput::CASH_DETAILS;
    $cashPlace = fn (callable $offers): ?string => isset($cashDetails[$value('cash_location')]) && $offers($value('cash_location'))
        ? $value('cash_location') : collect(array_keys($cashDetails))->first(fn (string $place): bool => $offers($place));
    $methodPlace = $cashPlace(fn (string $place): bool => isset($cashDetails[$place][$value('cash_method')]));
    $channelPlace = $cashPlace(fn (string $place): bool => in_array($value('cash_channel'), $cashDetails[$place]['transfer'] ?? [], true));
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/reservation-ticket-form.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ticket-form.css')), 0, 12) }}">
<div class="page-heading ticket-heading">
    <div><h1>@if($ticket){{ __('reservation_ticket_ui.correct_title', ['id' => '']) }}<span dir="ltr" class="ticket-reference">{{ $ticket->public_id }}</span>@else{{ $catalogTitle }}@endif</h1><p>{{ __($ticket ? 'reservation_ticket_ui.correct_help' : 'reservation_ticket_ui.create_help') }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ route($ticketRoutes.'index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('reservation_ticket_ui.back_to_list') }}</a>
</div>
@if($role === 'owner')
    <div class="alert alert-warning" role="note" data-owner-exception>{{ __('reservation_ticket_ui.owner_exception') }}</div>
@endif

@if($outcome === 'uncertain')
    <div class="alert alert-danger" role="alert" id="ticket-outcome" tabindex="-1">{{ __('reservation_ticket_ui.uncertain') }} {{ __('reservation_ticket_ui.files_reselect') }}</div>
@endif
@if($summary->isNotEmpty())
    <div class="alert alert-danger ticket-error-summary" role="alert" id="ticket-error-summary" tabindex="-1">
        <h2 class="h6">{{ __('reservation_ticket_ui.fix_errors') }}</h2>
        <ul class="mb-2">
            @foreach($summary as $item)
                <li>@if($item['field'] === 'form' || $item['field'] === 'idempotency_key'){{ $item['message'] }}@else<a href="#{{ $item['field'] === 'fares' ? 'ticket-finance-result' : $id($item['field']) }}">{{ $item['message'] }}</a>@endif</li>
            @endforeach
        </ul>
        @if($keyProblem)<p class="mb-2">{{ __('reservation_ticket_ui.key_problem') }} <a href="{{ route($formRoute[0], $formRoute[1] + ['lang' => $locale]) }}">{{ __($ticket ? 'reservation_ticket_ui.correct_reload' : 'reservation_ticket_ui.new_ticket') }}</a></p>@endif
        @if($ticket && $bag->has('expected_version'))<p class="mb-2"><a href="{{ route($ticketRoutes.'show', ['publicId' => $ticket->public_id, 'lang' => $locale]) }}">{{ __('reservation_ticket_ui.correct_view_latest') }}</a></p>@endif
        <p class="mb-0">{{ __('reservation_ticket_ui.files_reselect') }}</p>
    </div>
@endif
@if($notice)<div class="alert alert-warning" role="status">{{ $notice }}</div>@endif
@if($bag->has('form') && $role === 'department_head')
    <p><a href="{{ route('staff.finance-recipients.index', ['lang' => $locale]) }}">{{ __('finance_recipients.menu') }}</a></p>
@endif

{{-- The supplier search is its own GET form; its controls sit inside the ticket form through the form attribute and are never posted with the ticket. --}}
<form id="ticket-supplier-search" method="get" action="{{ route($formRoute[0], $formRoute[1]) }}" role="search" aria-label="{{ __('reservation_ticket_ui.picker_search') }}">
    <input type="hidden" name="lang" value="{{ $locale }}">
    @if($chosen)<input type="hidden" name="supplier_id" value="{{ $chosen->id }}">@endif
</form>

@unless($ticket)
    {{-- TKT-PDF-INTAKE: shown by reservation-ticket-pdf.js only. Its own form is never part of the ticket form: the PDF is read for
         suggestions and nothing is filled until the employee ticks it; the ticket is still saved only by its own Save button. --}}
    <section class="card mb-6" aria-labelledby="ticket-pdf-title" data-ticket-pdf hidden
        data-message-reading="{{ __('reservation_ticket_pdf.reading') }}" data-message-choose="{{ __('reservation_ticket_pdf.choose_file') }}"
        data-message-failed="{{ __('reservation_ticket_pdf.failed') }}" data-message-session="{{ __('reservation_ticket_ui.session_expired') }}"
        data-message-applied="{{ __('reservation_ticket_pdf.applied') }}" data-message-applied-none="{{ __('reservation_ticket_pdf.applied_none') }}"
        data-label-empty="{{ __('reservation_ticket_pdf.empty_now') }}" data-state-fill="{{ __('reservation_ticket_pdf.state_fill') }}"
        data-confirm-departure="{{ __('reservation_ticket_pdf.confirm_departure') }}"
        data-state-replace="{{ __('reservation_ticket_pdf.state_replace') }}" data-state-same="{{ __('reservation_ticket_pdf.state_same') }}">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ticket-pdf-title"><i class="ti tabler-folder" aria-hidden="true"></i>{{ __('reservation_ticket_pdf.title') }}</h2>
            <p class="form-text" id="ticket-pdf-help">{{ __('reservation_ticket_pdf.help') }}</p>
            <form id="ticket-pdf-reader" method="post" enctype="multipart/form-data" action="{{ route('staff.reservation-tickets.pdf-read', ['lang' => $locale]) }}" data-ticket-pdf-form>
                @csrf
                <label class="form-label" for="ticket-pdf-file">{{ __('reservation_ticket_pdf.file') }}</label>
                <div class="ticket-search-row">
                    <input type="file" class="form-control" id="ticket-pdf-file" name="pdf" accept=".pdf,application/pdf" aria-describedby="ticket-pdf-help ticket-pdf-status" data-ticket-pdf-file>
                    <button type="submit" class="btn btn-outline-primary" data-ticket-pdf-read><i class="ti tabler-search" aria-hidden="true"></i>{{ __('reservation_ticket_pdf.read') }}</button>
                </div>
            </form>
            <p class="form-text mb-0" id="ticket-pdf-status" role="status" aria-live="polite" data-ticket-pdf-status></p>
            <div class="mt-3" data-ticket-pdf-preview hidden>
                <ul class="mb-3 ps-3" data-ticket-pdf-notes></ul>
                <h3 class="h6" id="ticket-pdf-preview-title">{{ __('reservation_ticket_pdf.preview_title') }}</h3>
                <div class="table-responsive">
                    <table class="table table-sm align-middle" aria-labelledby="ticket-pdf-preview-title">
                        <thead><tr>
                            <th scope="col">{{ __('reservation_ticket_pdf.column_field') }}</th>
                            <th scope="col">{{ __('reservation_ticket_pdf.column_pdf') }}</th>
                            <th scope="col">{{ __('reservation_ticket_pdf.column_form') }}</th>
                            <th scope="col">{{ __('reservation_ticket_pdf.column_use') }}</th>
                        </tr></thead>
                        <tbody data-ticket-pdf-rows></tbody>
                    </table>
                </div>
                <ul class="form-text mb-3 ps-3" data-ticket-pdf-reminders></ul>
                <div class="d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-primary btn-sm" data-ticket-pdf-apply><i class="ti tabler-circle-check" aria-hidden="true"></i>{{ __('reservation_ticket_pdf.apply') }}</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-ticket-pdf-dismiss><i class="ti tabler-x" aria-hidden="true"></i>{{ __('reservation_ticket_pdf.dismiss') }}</button>
                </div>
            </div>
        </div>
    </section>
@endunless

<form class="ticket-form" id="ticket-form" method="post" enctype="multipart/form-data" data-ticket-form data-saving="{{ __('reservation_ticket_ui.saving') }}"
    action="{{ $ticket ? route($ticketRoutes.'correct', ['publicId' => $ticket->public_id, 'lang' => $locale]) : route('staff.reservation-tickets.store', ['lang' => $locale]) }}">
    @csrf
    <input type="hidden" name="idempotency_key" value="{{ $key }}">
    @if($ticket)
        {{-- The version this correction expects: a failed save keeps the attempted one and never jumps to the latest. --}}
        <input type="hidden" name="expected_version" value="{{ $expectedVersion }}">
        <section class="card mb-6" aria-labelledby="ticket-section-correction">
            <div class="card-body">
                <h2 class="h5 ticket-section-title" id="ticket-section-correction"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __('reservation_ticket_ui.sections.correction') }}</h2>
                <dl class="ticket-grid mb-3">
                    <div><dt>{{ __('reservation_ticket_ui.correct_public_id') }}</dt><dd dir="ltr" class="mb-0">{{ $ticket->public_id }}</dd></div>
                    <div><dt>{{ __('reservation_ticket_ui.correct_version') }}</dt><dd class="mb-0">{{ $expectedVersion }}</dd></div>
                </dl>
                <label class="form-label" for="{{ $id('reason') }}">{{ __('reservation_ticket_ui.fields.reason') }}</label>
                <textarea class="form-control{{ $error('reason') ? ' is-invalid' : '' }}" id="{{ $id('reason') }}" name="reason" rows="3" dir="auto" required maxlength="{{ \App\Reservations\TicketCorrection::REASON_MAX }}"
                    aria-describedby="{{ $described('reason', 'ticket-reason-help') }}" @if($error('reason')) aria-invalid="true" @endif>{{ $reason }}</textarea>
                <p class="form-text mb-0" id="ticket-reason-help">{{ __('reservation_ticket_ui.reason_help', ['max' => \App\Reservations\TicketCorrection::REASON_MAX]) }}</p>
                @if($error('reason'))<div class="invalid-feedback" id="{{ $error('reason') }}">{{ $bag->first('reason') }}</div>@endif
                @foreach(['expected_version', 'correction'] as $field)
                    @if($bag->has($field))<div class="alert alert-warning mt-3 mb-0" id="{{ $id($field) }}" tabindex="-1">{{ $bag->first($field) }}</div>@endif
                @endforeach
            </div>
        </section>
    @endif

    <section class="card mb-6" aria-labelledby="ticket-section-trip">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ticket-section-trip"><i class="ti tabler-plane" aria-hidden="true"></i>{{ __('reservation_ticket_ui.sections.trip') }}</h2>
            <div class="ticket-grid">
                <div class="ticket-supplier" data-ticket-supplier data-options-url="{{ route($ticketRoutes.'options', ['lang' => $locale]) }}" data-locale="{{ $locale }}"
                    data-message-loading="{{ __('reservation_ticket_ui.lookup_loading') }}" data-message-empty="{{ __('reservation_ticket_ui.lookup_empty') }}"
                    data-message-short="{{ __('reservation_ticket_ui.lookup_short') }}" data-message-failed="{{ __('reservation_ticket_ui.lookup_failed') }}"
                    data-message-count="{{ __('supplier_feedback.combo_count') }}" data-message-session="{{ __('reservation_ticket_ui.session_expired') }}"
                    data-message-choose="{{ __('supplier_feedback.combo_choose') }}">
                    {{-- S-08-B: with the script, one searchable chooser (WAI-ARIA combobox + listbox) replaces the fallback below. Its
                         text has no name; only the hidden supplier_id is posted, and changing the text clears it at once. --}}
                    <div data-ticket-supplier-combo hidden>
                        <label class="form-label" for="ticket-supplier-combo" data-ticket-supplier-label>{{ __('reservation_ticket_ui.fields.supplier_id') }}</label>
                        <div class="input-group input-group-merge">
                            <span class="input-group-text"><i class="ti tabler-search" aria-hidden="true"></i></span>
                            <input type="text" class="form-control{{ $error('supplier_id') ? ' is-invalid' : '' }}" id="ticket-supplier-combo" value="{{ $chosen ? $supplierName($chosen) : '' }}" maxlength="100"
                                role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="ticket-supplier-list" autocomplete="off" dir="auto"
                                aria-describedby="{{ trim('ticket-supplier-help ticket-supplier-live '.$error('supplier_id')) }}" @if($error('supplier_id')) aria-invalid="true" @endif data-ticket-supplier-input>
                        </div>
                        <input type="hidden" name="supplier_id" value="{{ $chosen?->id }}" disabled data-ticket-supplier-id>
                        <p class="form-text mb-0" id="ticket-supplier-help">{{ __('supplier_feedback.combo_help') }}</p>
                        <p class="form-text mb-0" id="ticket-supplier-live" aria-live="polite" data-ticket-supplier-live></p>
                        <ul class="list-group ticket-supplier-listbox" id="ticket-supplier-list" role="listbox" aria-label="{{ __('reservation_ticket_ui.fields.supplier_id') }}" hidden data-ticket-supplier-list></ul>
                        <button type="button" class="btn btn-sm btn-outline-primary mt-2" hidden data-ticket-supplier-more>{{ __('supplier_feedback.combo_more') }}</button>
                    </div>
                    {{-- Without the script: the GET search above and a native select of the found page; the select is the posted field. --}}
                    <div data-ticket-supplier-fallback>
                        <label class="form-label" for="ticket-supplier-q">{{ __('reservation_ticket_ui.fields.supplier_search') }}</label>
                        <div class="ticket-search-row">
                            <input type="search" class="form-control" id="ticket-supplier-q" name="q" form="ticket-supplier-search" value="{{ $q }}" maxlength="100" autocomplete="off"
                                aria-describedby="ticket-supplier-warning ticket-supplier-status">
                            <button type="submit" class="btn btn-outline-primary" form="ticket-supplier-search"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('reservation_ticket_ui.picker_search') }}</button>
                        </div>
                        <p class="form-text" id="ticket-supplier-warning">{{ __('supplier_feedback.nojs_help') }}</p>
                        <p class="form-text mb-2" id="ticket-supplier-status" role="status" aria-live="polite">{{ $searchError ?? '' }}@if($options && $options->total() === 0 && ! $searchError){{ __('reservation_ticket_ui.lookup_empty') }}@endif</p>

                        <label class="form-label" for="{{ $id('supplier_id') }}">{{ __('reservation_ticket_ui.fields.supplier_id') }}</label>
                        <select class="form-select{{ $error('supplier_id') ? ' is-invalid' : '' }}" id="{{ $id('supplier_id') }}" name="supplier_id" required data-ticket-supplier-select
                            @if($error('supplier_id')) aria-invalid="true" aria-describedby="{{ $error('supplier_id') }}" @endif>
                            <option value="">{{ __('reservation_ticket_ui.choose_supplier') }}</option>
                            @if($chosen)<option value="{{ $chosen->id }}" selected>{{ $supplierName($chosen) }}</option>@endif
                            @foreach($listed as $row)<option value="{{ $row->id }}">{{ $supplierName($row) }}</option>@endforeach
                        </select>
                        @if($options && $options->hasPages())<div class="mt-2">{{ $options->links('pagination::bootstrap-5') }}</div>@endif
                    </div>
                    @if($error('supplier_id'))<div class="invalid-feedback d-block" id="{{ $error('supplier_id') }}">{{ $bag->first('supplier_id') }}</div>@endif
                    @if($options && $options->total() === 0 && $q === '')
                        <p class="form-text mb-0">{{ __(match ($role) { 'owner' => 'reservation_ticket_ui.no_suppliers_owner', 'department_head' => 'reservation_ticket_ui.no_suppliers_head', default => 'reservation_ticket_ui.no_suppliers_employee' }) }}</p>
                    @endif
                    @if($role === 'department_head')<p class="form-text mb-0"><a href="{{ route('staff.reservation-suppliers.index', ['lang' => $locale]) }}">{{ __('reservation_ticket_ui.manage_suppliers') }}</a></p>@endif
                </div>
                <div>
                    <label class="form-label" for="{{ $id('pnr') }}">{{ __('reservation_ticket_ui.fields.pnr') }}</label>
                    <input type="text" class="form-control{{ $error('pnr') ? ' is-invalid' : '' }}" id="{{ $id('pnr') }}" name="pnr" value="{{ $value('pnr') }}" maxlength="50" required dir="ltr" autocomplete="off"
                        @if($error('pnr')) aria-invalid="true" aria-describedby="{{ $error('pnr') }}" @endif>
                    @if($error('pnr'))<div class="invalid-feedback" id="{{ $error('pnr') }}">{{ $bag->first('pnr') }}</div>@endif
                </div>
                <div>
                    <label class="form-label" for="{{ $id('booking_reference') }}">{{ __('reservation_ticket_ui.fields.booking_reference') }}</label>
                    <input type="text" class="form-control{{ $error('booking_reference') ? ' is-invalid' : '' }}" id="{{ $id('booking_reference') }}" name="booking_reference" value="{{ $value('booking_reference') }}" maxlength="{{ \App\Reservations\TicketInput::BOOKING_REFERENCE_MAX }}" dir="ltr" autocomplete="off"
                        aria-describedby="{{ $described('booking_reference', 'ticket-booking-reference-help') }}" @if($error('booking_reference')) aria-invalid="true" @endif>
                    <p class="form-text mb-0" id="ticket-booking-reference-help">{{ __('reservation_ticket_ui.booking_reference_help') }}</p>
                    @if($error('booking_reference'))<div class="invalid-feedback" id="{{ $error('booking_reference') }}">{{ $bag->first('booking_reference') }}</div>@endif
                </div>
                <div>
                    <label class="form-label" for="{{ $id('flight_datetime') }}">{{ __('reservation_ticket_ui.fields.flight_datetime') }}</label>
                    <input type="datetime-local" class="form-control{{ $error('flight_datetime') ? ' is-invalid' : '' }}" id="{{ $id('flight_datetime') }}" name="flight_datetime" value="{{ $value('flight_datetime') }}" step="60" required dir="ltr"
                        aria-describedby="{{ $described('flight_datetime', 'ticket-flight-help') }}" @if($error('flight_datetime')) aria-invalid="true" @endif>
                    <p class="form-text mb-0" id="ticket-flight-help">{{ __('reservation_ticket_ui.flight_help') }}</p>
                    @if($error('flight_datetime'))<div class="invalid-feedback" id="{{ $error('flight_datetime') }}">{{ $bag->first('flight_datetime') }}</div>@endif
                </div>
            </div>
        </div>
    </section>

    <section class="card mb-6" aria-labelledby="ticket-section-parties">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ticket-section-parties"><i class="ti tabler-users" aria-hidden="true"></i>{{ __('reservation_ticket_ui.sections.parties') }}</h2>
            <div class="ticket-grid">
                <div class="ticket-wide">
                    <label class="form-label" for="{{ $id('passenger_name') }}">{{ __('reservation_ticket_ui.fields.passenger_name') }}</label>
                    <input type="text" class="form-control{{ $error('passenger_name') ? ' is-invalid' : '' }}" id="{{ $id('passenger_name') }}" name="passenger_name" value="{{ $value('passenger_name') }}" maxlength="190" required dir="auto" autocomplete="off"
                        @if($error('passenger_name')) aria-invalid="true" aria-describedby="{{ $error('passenger_name') }}" @endif>
                    @if($error('passenger_name'))<div class="invalid-feedback" id="{{ $error('passenger_name') }}">{{ $bag->first('passenger_name') }}</div>@endif
                </div>
                @foreach(['customer_type' => null, 'payment_status' => null] as $field => $unused)
                    <div>
                        <label class="form-label" for="{{ $id($field) }}">{{ __('reservation_ticket_ui.fields.'.$field) }}</label>
                        <select class="form-select{{ $error($field) ? ' is-invalid' : '' }}" id="{{ $id($field) }}" name="{{ $field }}" required data-ticket-{{ str_replace('_', '-', $field) }}
                            @if($error($field)) aria-invalid="true" aria-describedby="{{ $error($field) }}" @endif>
                            <option value="">{{ __('reservation_ticket.choose') }}</option>
                            @foreach($choices[$field] as $choice => $label)<option value="{{ $choice }}" @selected($value($field) === $choice)>{{ $label }}</option>@endforeach
                        </select>
                        @if($error($field))<div class="invalid-feedback" id="{{ $error($field) }}">{{ $bag->first($field) }}</div>@endif
                    </div>
                @endforeach
                <div data-ticket-when="customer_name">
                    <label class="form-label" for="{{ $id('customer_name') }}">{{ __('reservation_ticket_ui.fields.customer_name') }}</label>
                    <input type="text" class="form-control{{ $error('customer_name') ? ' is-invalid' : '' }}" id="{{ $id('customer_name') }}" name="customer_name" data-ticket-control value="{{ $value('customer_name') }}" maxlength="190" dir="auto" autocomplete="off"
                        aria-describedby="{{ $described('customer_name', 'ticket-customer-help') }}" @if($error('customer_name')) aria-invalid="true" @endif>
                    <p class="form-text mb-0" id="ticket-customer-help">{{ __('reservation_ticket_ui.customer_name_help') }}</p>
                    @if($error('customer_name'))<div class="invalid-feedback" id="{{ $error('customer_name') }}">{{ $bag->first('customer_name') }}</div>@endif
                </div>
                <div data-ticket-when="agent">
                    <label class="form-label" for="{{ $id('agent_rep_name') }}">{{ __('reservation_ticket_ui.fields.agent_rep_name') }}</label>
                    <input type="text" class="form-control{{ $error('agent_rep_name') ? ' is-invalid' : '' }}" id="{{ $id('agent_rep_name') }}" name="agent_rep_name" data-ticket-control value="{{ $value('agent_rep_name') }}" maxlength="190" dir="auto" autocomplete="off"
                        aria-describedby="{{ $described('agent_rep_name', 'ticket-agent-help') }}" @if($error('agent_rep_name')) aria-invalid="true" @endif>
                    <p class="form-text mb-0" id="ticket-agent-help">{{ __('reservation_ticket_ui.agent_help') }}</p>
                    @if($error('agent_rep_name'))<div class="invalid-feedback" id="{{ $error('agent_rep_name') }}">{{ $bag->first('agent_rep_name') }}</div>@endif
                </div>
                <div data-ticket-when="cash">
                    <label class="form-label" for="{{ $id('cash_location') }}">{{ __('reservation_ticket_ui.fields.cash_location') }}</label>
                    <select class="form-select{{ $error('cash_location') ? ' is-invalid' : '' }}" id="{{ $id('cash_location') }}" name="cash_location" data-ticket-control
                        aria-describedby="{{ $described('cash_location', 'ticket-cash-help') }}" @if($error('cash_location')) aria-invalid="true" @endif>
                        <option value="">{{ __('reservation_ticket.choose') }}</option>
                        @foreach($choices['cash_location'] as $choice => $label)<option value="{{ $choice }}" @selected($value('cash_location') === $choice)>{{ $label }}</option>@endforeach
                    </select>
                    <p class="form-text mb-0" id="ticket-cash-help">{{ __('reservation_ticket_ui.cash_help') }}</p>
                    @if($error('cash_location'))<div class="invalid-feedback" id="{{ $error('cash_location') }}">{{ $bag->first('cash_location') }}</div>@endif
                </div>
                {{-- Without JavaScript every location group stays listed and the server judges the combination; reservation-payment.js
                     keeps only the chosen location's options and shows the channel for a transfer only. --}}
                <div data-payment-method data-payment-for="{{ $id('payment_status') }}" data-location-for="{{ $id('cash_location') }}" data-legacy-location="{{ $legacyCashLocation ?? '' }}">
                    <label class="form-label" for="{{ $id('cash_method') }}">{{ __('reservation_ticket_ui.fields.cash_method') }}</label>
                    <select class="form-select{{ $error('cash_method') ? ' is-invalid' : '' }}" id="{{ $id('cash_method') }}" name="cash_method"
                        aria-describedby="{{ $described('cash_method', 'ticket-cash-method-help'.($legacyCashLocation !== null ? ' ticket-cash-method-legacy' : '')) }}" @if($error('cash_method')) aria-invalid="true" @endif>
                        <option value="">{{ __('reservation_ticket.choose') }}</option>
                        @foreach($cashDetails as $place => $methods)
                            <optgroup label="{{ __('reservation_ticket_ui.cash_locations.'.$place) }}" data-location="{{ $place }}">
                                @foreach(array_keys($methods) as $option)<option value="{{ $option }}" @selected($methodPlace === $place && $value('cash_method') === $option)>{{ __('reservation_ticket_ui.cash_methods.'.$place.'.'.$option) }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p class="form-text mb-0" id="ticket-cash-method-help">{{ __('reservation_ticket_ui.cash_method_help') }}</p>
                    @if($legacyCashLocation !== null)<p class="form-text mb-0" id="ticket-cash-method-legacy">{{ __('reservation_ticket_ui.cash_method_legacy', ['location' => __('reservation_ticket_ui.cash_locations.'.$legacyCashLocation)]) }}</p>@endif
                    @if($error('cash_method'))<div class="invalid-feedback" id="{{ $error('cash_method') }}">{{ $bag->first('cash_method') }}</div>@endif
                </div>
                <div data-payment-channel>
                    <label class="form-label" for="{{ $id('cash_channel') }}">{{ __('reservation_ticket_ui.fields.cash_channel') }}</label>
                    <select class="form-select{{ $error('cash_channel') ? ' is-invalid' : '' }}" id="{{ $id('cash_channel') }}" name="cash_channel"
                        aria-describedby="{{ $described('cash_channel', 'ticket-cash-channel-help') }}" @if($error('cash_channel')) aria-invalid="true" @endif>
                        <option value="">{{ __('reservation_ticket.choose') }}</option>
                        @foreach($cashDetails as $place => $methods)
                            @continue(($methods['transfer'] ?? []) === [])
                            <optgroup label="{{ __('reservation_ticket_ui.cash_locations.'.$place) }}" data-location="{{ $place }}">
                                @foreach($methods['transfer'] as $option)<option value="{{ $option }}" @selected($channelPlace === $place && $value('cash_channel') === $option)>{{ __('reservation_ticket_ui.cash_channels.'.$option) }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p class="form-text mb-0" id="ticket-cash-channel-help">{{ __('reservation_ticket_ui.cash_channel_help') }}</p>
                    @if($error('cash_channel'))<div class="invalid-feedback" id="{{ $error('cash_channel') }}">{{ $bag->first('cash_channel') }}</div>@endif
                </div>
            </div>
        </div>
    </section>

    <section class="card mb-6" aria-labelledby="ticket-section-finance">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ticket-section-finance"><i class="ti tabler-chart-bar" aria-hidden="true"></i>{{ __('reservation_ticket_ui.sections.finance') }}</h2>
            <x-reservation-ticket-finance :values="$old" />
        </div>
    </section>

    <section class="card mb-6" aria-labelledby="ticket-section-files">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ticket-section-files"><i class="ti tabler-folder" aria-hidden="true"></i>{{ __('reservation_ticket_ui.sections.files') }}</h2>
            <div class="ticket-grid">
                <div class="ticket-wide">
                    @if($ticket)
                        <fieldset class="mb-3" id="{{ $id('remove_attachments') }}" @if($error('remove_attachments')) aria-describedby="{{ $error('remove_attachments') }}" @endif>
                            <legend class="form-label fs-6">{{ __('reservation_ticket_ui.files_current') }}</legend>
                            @foreach($ticket->attachments as $file)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="remove_attachments[]" value="{{ $file->id }}" id="ticket-remove-file-{{ $file->id }}" data-ticket-retained
                                        @checked(in_array((string) $file->id, $removed, true))>
                                    <label class="form-check-label" for="ticket-remove-file-{{ $file->id }}">{{ __('reservation_ticket_ui.files_remove_one', ['name' => $file->original_name]) }}</label>
                                </div>
                            @endforeach
                            {{-- Attempted removals no longer listed (e.g. after an uncertain save) are resent as posted; the server still judges them. --}}
                            @foreach(array_diff($removed, array_map(fn ($file) => (string) $file->id, $ticket->attachments)) as $attempted)
                                <input type="hidden" name="remove_attachments[]" value="{{ $attempted }}">
                            @endforeach
                            <p class="form-text mb-0">{{ __('reservation_ticket_ui.files_remove_help', ['max' => \App\Reservations\TicketPendingUploads::MAX_FILES]) }}</p>
                            @if($error('remove_attachments'))<div class="invalid-feedback d-block" id="{{ $error('remove_attachments') }}">{{ $bag->first('remove_attachments') }}</div>@endif
                        </fieldset>
                    @endif
                    <label class="form-label" for="{{ $id('attachments') }}">{{ __($ticket ? 'reservation_ticket_ui.files_new' : 'reservation_ticket_ui.fields.attachments') }}</label>
                    <div class="ticket-batches" data-ticket-batches data-max="{{ \App\Reservations\TicketPendingUploads::MAX_FILES }}"
                        data-message-selected="{{ __('reservation_ticket_ui.files_selected') }}" data-message-too-many="{{ __('reservation_ticket_ui.files_too_many', ['max' => \App\Reservations\TicketPendingUploads::MAX_FILES]) }}"
                        data-label-batch="{{ __('reservation_ticket_ui.files_batch') }}" data-label-remove="{{ __('reservation_ticket_ui.files_remove_batch') }}">
                        <div class="ticket-batch" data-ticket-batch>
                            <input type="file" class="form-control{{ $error('attachments') ? ' is-invalid' : '' }}" id="{{ $id('attachments') }}" name="attachments[]" multiple @required(! $ticket)
                                accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" data-ticket-files
                                aria-describedby="{{ $described('attachments', 'ticket-files-help ticket-files-status') }}" @if($error('attachments')) aria-invalid="true" @endif>
                        </div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-primary mt-2" data-ticket-add-files hidden><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ticket_ui.files_add') }}</button>
                    <p class="form-text mb-0" id="ticket-files-help">{{ __('reservation_ticket_ui.files_help') }}@if($failed) {{ __('reservation_ticket_ui.files_reselect') }}@endif</p>
                    <p class="form-text mb-0" id="ticket-files-status" aria-live="polite" data-ticket-files-status></p>
                    @if($error('attachments'))<div class="invalid-feedback" id="{{ $error('attachments') }}">@foreach($bag->get('attachments') as $message)<span class="d-block">{{ $message }}</span>@endforeach</div>@endif
                </div>
                <div class="ticket-wide">
                    <label class="form-label" for="{{ $id('notes') }}">{{ __('reservation_ticket_ui.fields.notes') }}</label>
                    <textarea class="form-control{{ $error('notes') ? ' is-invalid' : '' }}" id="{{ $id('notes') }}" name="notes" rows="3" dir="auto"
                        @if($error('notes')) aria-invalid="true" aria-describedby="{{ $error('notes') }}" @endif>{{ $value('notes') }}</textarea>
                    @if($error('notes'))<div class="invalid-feedback" id="{{ $error('notes') }}">{{ $bag->first('notes') }}</div>@endif
                </div>
            </div>
        </div>
    </section>

    <div class="ticket-actions">
        <button type="submit" class="btn btn-primary" data-ticket-submit><i class="ti tabler-device-floppy" aria-hidden="true"></i>{{ __($ticket ? 'reservation_ticket_ui.correct_save' : 'reservation_ticket_ui.save') }}</button>
        <a class="btn btn-outline-secondary" href="{{ $ticket ? route($ticketRoutes.'show', ['publicId' => $ticket->public_id, 'lang' => $locale]) : route('staff.reservation-tickets.index', ['lang' => $locale]) }}">{{ __('reservation_ticket_ui.cancel') }}</a>
    </div>
</form>
<script src="{{ asset('js/reservation-ticket-form.js').'?v='.substr(hash_file('sha256', public_path('js/reservation-ticket-form.js')), 0, 12) }}" defer></script>
<script src="{{ asset('js/reservation-payment.js').'?v='.substr(hash_file('sha256', public_path('js/reservation-payment.js')), 0, 12) }}" defer></script>
@unless($ticket)<script src="{{ asset('js/reservation-ticket-pdf.js').'?v='.substr(hash_file('sha256', public_path('js/reservation-ticket-pdf.js')), 0, 12) }}" defer></script>@endunless
@endsection
