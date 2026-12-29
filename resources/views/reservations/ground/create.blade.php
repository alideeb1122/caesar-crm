@extends('staff.layout')
@php
    // Employee/head create only: the Owner has no ground create route. The native form works without JavaScript; the
    // conditional customer and cash fields carry no native "required" because only the server knows which one applies then.
    $catalogTitle = __('reservation_ground_ui.create_title');
    $bag = $errors->getBag('default');
    // Old values are untrusted shapes: only strings are restored; files are never restored.
    $value = fn (string $field): string => is_string($old[$field] ?? null) ? $old[$field] : '';
    $id = fn (string $field): string => 'ground-'.str_replace('_', '-', $field);
    $error = fn (string $field): ?string => $bag->has($field) ? $id($field).'-error' : null;
    $described = fn (string $field, string $help = ''): string => trim($help.' '.$error($field));
    $invalid = fn (string $field): string => $bag->has($field) ? ' is-invalid' : '';
    $feedback = fn (string $field): string => $bag->has($field) ? '<div class="invalid-feedback" id="'.e($error($field)).'">'.e($bag->first($field)).'</div>' : '';
    $supplierName = fn (object $row): string => ($locale === 'ar' ? $row->name_ar : ($row->name_en ?: $row->name_ar));
    $listed = collect($options?->items() ?? [])->reject(fn ($row) => $chosen !== null && (int) $row->id === (int) $chosen->id);
    $summary = $failed ? collect($bag->toArray())->map(fn ($messages, $field) => ['field' => $field, 'message' => $messages[0]]) : collect();
    $moneyPattern = '(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?';
    $confirmed = $value('loss_confirmed') === '1';
    $maxFiles = \App\Reservations\TicketPendingUploads::MAX_FILES;
    // RES-PAY-28: receipt method and transfer channel per cash location, as on a Visa request. A posted value is reselected in
    // its posted location's group, or in the first group offering it, so a refused value is never silently dropped.
    $cashDetails = \App\Visa\VisaRequestInput::CASH_DETAILS;
    $cashPlace = fn (callable $offers): ?string => isset($cashDetails[$value('cash_location')]) && $offers($value('cash_location'))
        ? $value('cash_location') : collect(array_keys($cashDetails))->first(fn (string $place): bool => $offers($place));
    $methodPlace = $cashPlace(fn (string $place): bool => isset($cashDetails[$place][$value('cash_method')]));
    $channelPlace = $cashPlace(fn (string $place): bool => in_array($value('cash_channel'), $cashDetails[$place]['transfer'] ?? [], true));
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/reservation-ticket-form.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ticket-form.css')), 0, 12) }}">
<link rel="stylesheet" href="{{ asset('css/reservation-ground.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ground.css')), 0, 12) }}">
<div class="page-heading ticket-heading">
    <div><h1>{{ $catalogTitle }}</h1><p>{{ __('reservation_ground_ui.create_help') }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ route('staff.reservation-ground.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('reservation_ground_ui.back_to_list') }}</a>
</div>

@if($outcome === 'uncertain')
    <div class="alert alert-danger" role="alert" id="ground-outcome" tabindex="-1">{{ __('reservation_ground_ui.uncertain') }} {{ __('reservation_ground_ui.files_reselect') }}</div>
@endif
@if($summary->isNotEmpty())
    <div class="alert alert-danger ticket-error-summary" role="alert" id="ground-error-summary" tabindex="-1">
        <h2 class="h6">{{ __('reservation_ground_ui.fix_errors') }}</h2>
        <ul class="mb-2">
            @foreach($summary as $item)
                <li>@if($item['field'] === 'form' || $item['field'] === 'idempotency_key'){{ $item['message'] }}@else<a href="#{{ $id($item['field']) }}">{{ $item['message'] }}</a>@endif</li>
            @endforeach
        </ul>
        @if($keyProblem)<p class="mb-2">{{ __('reservation_ground_ui.key_problem') }} <a href="{{ route('staff.reservation-ground.create', ['lang' => $locale]) }}">{{ __('reservation_ground_ui.new_order') }}</a></p>@endif
        @if($bag->has('form') && $role === 'department_head')<p class="mb-2"><a href="{{ route('staff.finance-recipients.index', ['lang' => $locale]) }}">{{ __('finance_recipients.menu') }}</a></p>@endif
        <p class="mb-0">{{ __('reservation_ground_ui.files_reselect') }}</p>
    </div>
@endif
@if($notice)<div class="alert alert-warning" role="status">{{ $notice }}</div>@endif

{{-- The supplier search is its own GET form; its controls sit inside the order form through the form attribute and are never posted with the order. --}}
<form id="ground-supplier-search" method="get" action="{{ route('staff.reservation-ground.create') }}" role="search" aria-label="{{ __('reservation_ground_ui.picker_search') }}">
    <input type="hidden" name="lang" value="{{ $locale }}">
    @if($chosen)<input type="hidden" name="supplier_id" value="{{ $chosen->id }}">@endif
</form>

<form class="ticket-form ground-form" id="ground-form" method="post" enctype="multipart/form-data" data-ground-form data-saving="{{ __('reservation_ground_ui.saving') }}"
    action="{{ route('staff.reservation-ground.store', ['lang' => $locale]) }}">
    @csrf
    <input type="hidden" name="idempotency_key" value="{{ $key }}">

    <section class="card mb-6" aria-labelledby="ground-section-trip">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ground-section-trip"><i class="ti tabler-bus" aria-hidden="true"></i>{{ __('reservation_ground_ui.sections.trip') }}</h2>
            <div class="ticket-grid">
                <div class="ticket-supplier" data-ground-supplier data-options-url="{{ route('staff.reservation-ground.options', ['lang' => $locale]) }}" data-locale="{{ $locale }}"
                    data-message-loading="{{ __('reservation_ground_ui.lookup_loading') }}" data-message-empty="{{ __('reservation_ground_ui.lookup_empty') }}"
                    data-message-short="{{ __('reservation_ground_ui.lookup_short') }}" data-message-failed="{{ __('reservation_ground_ui.lookup_failed') }}"
                    data-message-results="{{ __('reservation_ground_ui.lookup_results') }}" data-message-session="{{ __('reservation_ground_ui.session_expired') }}">
                    <label class="form-label" for="ground-supplier-q">{{ __('reservation_ground_ui.fields.supplier_search') }}</label>
                    <div class="ticket-search-row">
                        <input type="search" class="form-control" id="ground-supplier-q" name="q" form="ground-supplier-search" value="{{ $q }}" maxlength="{{ \App\Reservations\TicketSuppliers::SEARCH_MAX }}" autocomplete="off"
                            aria-describedby="ground-supplier-warning ground-supplier-status" data-ground-supplier-q>
                        <button type="submit" class="btn btn-outline-primary" form="ground-supplier-search"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('reservation_ground_ui.picker_search') }}</button>
                    </div>
                    <p class="form-text" id="ground-supplier-warning" data-ground-nojs-warning>{{ __('reservation_ground_ui.picker_warning') }}</p>
                    <p class="form-text mb-2" id="ground-supplier-status" role="status" aria-live="polite" data-ground-supplier-status>{{ $searchError ?? '' }}@if($options && $options->total() === 0 && ! $searchError){{ __('reservation_ground_ui.lookup_empty') }}@endif</p>

                    <label class="form-label" for="{{ $id('supplier_id') }}">{{ __('reservation_ground_ui.fields.supplier_id') }}</label>
                    <select class="form-select{{ $invalid('supplier_id') }}" id="{{ $id('supplier_id') }}" name="supplier_id" required data-ground-supplier-select
                        @if($error('supplier_id')) aria-invalid="true" aria-describedby="{{ $error('supplier_id') }}" @endif>
                        <option value="">{{ __('reservation_ground_ui.choose_supplier') }}</option>
                        @if($chosen)<option value="{{ $chosen->id }}" selected>{{ $supplierName($chosen) }}</option>@endif
                        @foreach($listed as $row)<option value="{{ $row->id }}">{{ $supplierName($row) }}</option>@endforeach
                    </select>
                    {!! $feedback('supplier_id') !!}
                    <div class="d-flex gap-2 mt-2" data-ground-supplier-pages hidden>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-ground-supplier-prev disabled>{{ __('reservation_ground_ui.previous_page') }}</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-ground-supplier-next disabled>{{ __('reservation_ground_ui.next_page') }}</button>
                    </div>
                    @if($options && $options->hasPages())<div class="mt-2" data-ground-supplier-nojs-pages>{{ $options->links('pagination::bootstrap-5') }}</div>@endif
                    @if($options && $options->total() === 0 && $q === '')
                        <p class="form-text mb-0">{{ __($role === 'department_head' ? 'reservation_ground_ui.no_suppliers_head' : 'reservation_ground_ui.no_suppliers_employee') }}</p>
                    @endif
                    @if($role === 'department_head')<p class="form-text mb-0"><a href="{{ route('staff.reservation-suppliers.index', ['lang' => $locale]) }}">{{ __('reservation_ticket_ui.manage_suppliers') }}</a></p>@endif
                </div>
                @foreach(['origin_location', 'destination_location'] as $field)
                    <div class="ticket-wide">
                        <label class="form-label" for="{{ $id($field) }}">{{ __('reservation_ground_ui.fields.'.$field) }}</label>
                        {{-- Route text keeps its TEXT byte bound on the server; no 190-character cap applies. --}}
                        <input type="text" class="form-control{{ $invalid($field) }}" id="{{ $id($field) }}" name="{{ $field }}" value="{{ $value($field) }}" required dir="auto" autocomplete="off"
                            @if($error($field)) aria-invalid="true" aria-describedby="{{ $error($field) }}" @endif>
                        {!! $feedback($field) !!}
                    </div>
                @endforeach
                <div>
                    <label class="form-label" for="{{ $id('trip_datetime') }}">{{ __('reservation_ground_ui.fields.trip_datetime') }}</label>
                    <input type="datetime-local" class="form-control{{ $invalid('trip_datetime') }}" id="{{ $id('trip_datetime') }}" name="trip_datetime" value="{{ $value('trip_datetime') }}" step="60" required dir="ltr"
                        aria-describedby="{{ $described('trip_datetime', 'ground-trip-help') }}" @if($error('trip_datetime')) aria-invalid="true" @endif>
                    <p class="form-text mb-0" id="ground-trip-help">{{ __('reservation_ground_ui.trip_help') }}</p>
                    {!! $feedback('trip_datetime') !!}
                </div>
                <div>
                    <label class="form-label" for="{{ $id('reminder_offset_hours') }}">{{ __('reservation_ground_ui.fields.reminder_offset_hours') }}</label>
                    <select class="form-select{{ $invalid('reminder_offset_hours') }}" id="{{ $id('reminder_offset_hours') }}" name="reminder_offset_hours" required
                        aria-describedby="{{ $described('reminder_offset_hours', 'ground-reminder-help') }}" @if($error('reminder_offset_hours')) aria-invalid="true" @endif>
                        <option value="">{{ __('reservation_ground_ui.choose') }}</option>
                        @foreach(\App\Reservations\GroundInput::REMINDER_OFFSETS as $hours)<option value="{{ $hours }}" @selected($value('reminder_offset_hours') === (string) $hours)>{{ __('reservation_ground_ui.reminders.'.$hours) }}</option>@endforeach
                    </select>
                    <p class="form-text mb-0" id="ground-reminder-help">{{ __('reservation_ground_ui.reminder_help') }}</p>
                    {!! $feedback('reminder_offset_hours') !!}
                </div>
            </div>
        </div>
    </section>

    <section class="card mb-6" aria-labelledby="ground-section-parties">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ground-section-parties"><i class="ti tabler-users" aria-hidden="true"></i>{{ __('reservation_ground_ui.sections.parties') }}</h2>
            <div class="ticket-grid">
                <div class="ticket-wide">
                    <label class="form-label" for="{{ $id('passenger_name') }}">{{ __('reservation_ground_ui.fields.passenger_name') }}</label>
                    <input type="text" class="form-control{{ $invalid('passenger_name') }}" id="{{ $id('passenger_name') }}" name="passenger_name" value="{{ $value('passenger_name') }}" maxlength="190" required dir="auto" autocomplete="off"
                        @if($error('passenger_name')) aria-invalid="true" aria-describedby="{{ $error('passenger_name') }}" @endif>
                    {!! $feedback('passenger_name') !!}
                </div>
                @foreach(['customer_type' => 'customer_types', 'payment_status' => 'payment_statuses'] as $field => $labels)
                    <div>
                        <label class="form-label" for="{{ $id($field) }}">{{ __('reservation_ground_ui.fields.'.$field) }}</label>
                        <select class="form-select{{ $invalid($field) }}" id="{{ $id($field) }}" name="{{ $field }}" required data-ground-{{ str_replace('_', '-', $field) }}
                            @if($error($field)) aria-invalid="true" aria-describedby="{{ $error($field) }}" @endif>
                            <option value="">{{ __('reservation_ground_ui.choose') }}</option>
                            @foreach(($field === 'payment_status' ? \App\Reservations\GroundInput::paymentChoices() : __('reservation_ground_ui.'.$labels)) as $choice => $label)<option value="{{ $choice }}" @selected($value($field) === $choice)>{{ $label }}</option>@endforeach
                        </select>
                        {!! $feedback($field) !!}
                    </div>
                @endforeach
                @foreach(['customer_name' => ['customer', 'ground-customer-help', 'customer_name_help'], 'agent_rep_name' => ['agent', 'ground-agent-help', 'agent_help']] as $field => [$when, $help, $text])
                    <div data-ground-when="{{ $when }}">
                        <label class="form-label" for="{{ $id($field) }}">{{ __('reservation_ground_ui.fields.'.$field) }}</label>
                        <input type="text" class="form-control{{ $invalid($field) }}" id="{{ $id($field) }}" name="{{ $field }}" data-ground-control value="{{ $value($field) }}" maxlength="190" dir="auto" autocomplete="off"
                            aria-describedby="{{ $described($field, $help) }}" @if($error($field)) aria-invalid="true" @endif>
                        <p class="form-text mb-0" id="{{ $help }}">{{ __('reservation_ground_ui.'.$text) }}</p>
                        {!! $feedback($field) !!}
                    </div>
                @endforeach
                <div data-ground-when="cash">
                    <label class="form-label" for="{{ $id('cash_location') }}">{{ __('reservation_ground_ui.fields.cash_location') }}</label>
                    <select class="form-select{{ $invalid('cash_location') }}" id="{{ $id('cash_location') }}" name="cash_location" data-ground-control
                        aria-describedby="{{ $described('cash_location', 'ground-cash-help') }}" @if($error('cash_location')) aria-invalid="true" @endif>
                        <option value="">{{ __('reservation_ground_ui.choose') }}</option>
                        @foreach(__('reservation_ground_ui.cash_locations') as $choice => $label)<option value="{{ $choice }}" @selected($value('cash_location') === $choice)>{{ $label }}</option>@endforeach
                    </select>
                    <p class="form-text mb-0" id="ground-cash-help">{{ __('reservation_ground_ui.cash_help') }}</p>
                    {!! $feedback('cash_location') !!}
                </div>
                {{-- Without JavaScript every location group stays listed and the server judges the combination; reservation-payment.js
                     keeps only the chosen location's options and shows the channel for a transfer only. --}}
                <div data-payment-method data-payment-for="{{ $id('payment_status') }}" data-location-for="{{ $id('cash_location') }}">
                    <label class="form-label" for="{{ $id('cash_method') }}">{{ __('reservation_ground_ui.fields.cash_method') }}</label>
                    <select class="form-select{{ $invalid('cash_method') }}" id="{{ $id('cash_method') }}" name="cash_method"
                        aria-describedby="{{ $described('cash_method', 'ground-cash-method-help') }}" @if($error('cash_method')) aria-invalid="true" @endif>
                        <option value="">{{ __('reservation_ground_ui.choose') }}</option>
                        @foreach($cashDetails as $place => $methods)
                            <optgroup label="{{ __('reservation_ground_ui.cash_locations.'.$place) }}" data-location="{{ $place }}">
                                @foreach(array_keys($methods) as $option)<option value="{{ $option }}" @selected($methodPlace === $place && $value('cash_method') === $option)>{{ __('reservation_ground_ui.cash_methods.'.$place.'.'.$option) }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p class="form-text mb-0" id="ground-cash-method-help">{{ __('reservation_ground_ui.cash_method_help') }}</p>
                    {!! $feedback('cash_method') !!}
                </div>
                <div data-payment-channel>
                    <label class="form-label" for="{{ $id('cash_channel') }}">{{ __('reservation_ground_ui.fields.cash_channel') }}</label>
                    <select class="form-select{{ $invalid('cash_channel') }}" id="{{ $id('cash_channel') }}" name="cash_channel"
                        aria-describedby="{{ $described('cash_channel', 'ground-cash-channel-help') }}" @if($error('cash_channel')) aria-invalid="true" @endif>
                        <option value="">{{ __('reservation_ground_ui.choose') }}</option>
                        @foreach($cashDetails as $place => $methods)
                            @continue(($methods['transfer'] ?? []) === [])
                            <optgroup label="{{ __('reservation_ground_ui.cash_locations.'.$place) }}" data-location="{{ $place }}">
                                @foreach($methods['transfer'] as $option)<option value="{{ $option }}" @selected($channelPlace === $place && $value('cash_channel') === $option)>{{ __('reservation_ground_ui.cash_channels.'.$option) }}</option>@endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p class="form-text mb-0" id="ground-cash-channel-help">{{ __('reservation_ground_ui.cash_channel_help') }}</p>
                    {!! $feedback('cash_channel') !!}
                </div>
            </div>
        </div>
    </section>

    <section class="card mb-6" aria-labelledby="ground-section-finance">
        <div class="card-body" data-ground-finance data-message-incomplete="{{ __('reservation_ground_ui.preview_incomplete') }}" data-message-money="{{ __('reservation_ground.money') }}">
            <h2 class="h5 ticket-section-title" id="ground-section-finance"><i class="ti tabler-chart-bar" aria-hidden="true"></i>{{ __('reservation_ground_ui.sections.finance') }}</h2>
            <p class="form-text mt-0">{{ __('reservation_ground_ui.server_note') }}</p>
            <div class="ticket-grid">
                <div class="ticket-wide">
                    <label class="form-label" for="{{ $id('currency') }}">{{ __('reservation_ground_ui.fields.currency') }}</label>
                    <select class="form-select{{ $invalid('currency') }}" id="{{ $id('currency') }}" name="currency" required data-ground-amount
                        @if($error('currency')) aria-invalid="true" aria-describedby="{{ $error('currency') }}" @endif>
                        <option value="">{{ __('reservation_ground_ui.choose') }}</option>
                        @foreach(\App\Reservations\TicketInput::CURRENCIES as $currency)<option value="{{ $currency }}" @selected($value('currency') === $currency)>{{ $currency }}</option>@endforeach
                    </select>
                    {!! $feedback('currency') !!}
                </div>
                @foreach(['total_sale_amount', 'total_cost_amount'] as $field)
                    <div>
                        <label class="form-label" for="{{ $id($field) }}">{{ __('reservation_ground_ui.fields.'.$field) }}</label>
                        <input type="text" class="form-control{{ $invalid($field) }}" id="{{ $id($field) }}" name="{{ $field }}" value="{{ $value($field) }}" inputmode="decimal" pattern="{{ $moneyPattern }}" required autocomplete="off" dir="ltr" data-ground-amount
                            aria-describedby="{{ $described($field, 'ground-money-help') }}" @if($error($field)) aria-invalid="true" @endif>
                        {!! $feedback($field) !!}
                    </div>
                @endforeach
                <p class="form-text ticket-wide mt-0 mb-0" id="ground-money-help">{{ __('reservation_ground_ui.money_help') }}</p>
            </div>
            <div class="mt-4">
                <p class="form-label fw-medium mb-1" id="ground-result-label">{{ __('reservation_ground_ui.result') }}</p>
                <output class="fs-5" id="ground-result" data-ground-result aria-labelledby="ground-result-label" aria-describedby="ground-result-hint">—</output>
                <p class="form-text mb-0" id="ground-result-hint" data-ground-hint aria-live="polite"></p>
            </div>
            <div class="alert alert-danger text-danger-emphasis mt-4 mb-0" id="ground-loss" data-ground-loss role="alert" hidden>
                <i class="ti tabler-alert-circle me-1" aria-hidden="true"></i>
                <span data-ground-loss-text data-template="{{ __('reservation_ground_ui.loss_warning') }}"></span>
            </div>
            <div class="form-check mt-3" data-ground-confirmation>
                <input class="form-check-input{{ $invalid('loss_confirmed') }}" type="checkbox" id="{{ $id('loss_confirmed') }}" name="loss_confirmed" value="1" data-ground-loss-confirmed
                    @checked($confirmed) aria-describedby="{{ $described('loss_confirmed', 'ground-loss-confirmed-help') }}" @if($error('loss_confirmed')) aria-invalid="true" @endif>
                <label class="form-check-label" for="{{ $id('loss_confirmed') }}">{{ __('reservation_ground_ui.loss_confirm') }}</label>
                <p class="form-text mb-0" id="ground-loss-confirmed-help">{{ __('reservation_ground_ui.loss_confirm_help') }}</p>
                {!! $feedback('loss_confirmed') !!}
            </div>
        </div>
    </section>

    <section class="card mb-6" aria-labelledby="ground-section-files">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ground-section-files"><i class="ti tabler-folder" aria-hidden="true"></i>{{ __('reservation_ground_ui.sections.files') }}</h2>
            <div class="ticket-grid">
                <div class="ticket-wide">
                    <label class="form-label" for="{{ $id('attachments') }}">{{ __('reservation_ground_ui.fields.attachments') }}</label>
                    <div class="ticket-batches" data-ground-batches data-max="{{ $maxFiles }}"
                        data-message-selected="{{ __('reservation_ground_ui.files_selected') }}" data-message-too-many="{{ __('reservation_ground_ui.files_too_many', ['max' => $maxFiles]) }}"
                        data-label-batch="{{ __('reservation_ground_ui.files_batch') }}" data-label-remove="{{ __('reservation_ground_ui.files_remove_batch') }}">
                        <div class="ticket-batch" data-ground-batch>
                            <input type="file" class="form-control{{ $invalid('attachments') }}" id="{{ $id('attachments') }}" name="attachments[]" multiple
                                accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" data-ground-files
                                aria-describedby="{{ $described('attachments', 'ground-files-help ground-files-status') }}" @if($error('attachments')) aria-invalid="true" @endif>
                        </div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-primary mt-2" data-ground-add-files hidden><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('reservation_ground_ui.files_add') }}</button>
                    <p class="form-text mb-0" id="ground-files-help">{{ __('reservation_ground_ui.files_help', ['max' => $maxFiles]) }}@if($failed) {{ __('reservation_ground_ui.files_reselect') }}@endif</p>
                    <p class="form-text mb-0" id="ground-files-status" aria-live="polite" data-ground-files-status></p>
                    @if($error('attachments'))<div class="invalid-feedback d-block" id="{{ $error('attachments') }}">@foreach($bag->get('attachments') as $message)<span class="d-block">{{ $message }}</span>@endforeach</div>@endif
                </div>
                <div class="ticket-wide">
                    <label class="form-label" for="{{ $id('notes') }}">{{ __('reservation_ground_ui.fields.notes') }}</label>
                    <textarea class="form-control{{ $invalid('notes') }}" id="{{ $id('notes') }}" name="notes" rows="3" dir="auto"
                        @if($error('notes')) aria-invalid="true" aria-describedby="{{ $error('notes') }}" @endif>{{ $value('notes') }}</textarea>
                    {!! $feedback('notes') !!}
                </div>
            </div>
        </div>
    </section>

    <div class="ticket-actions">
        <button type="submit" class="btn btn-primary" data-ground-submit><i class="ti tabler-device-floppy" aria-hidden="true"></i>{{ __('reservation_ground_ui.save') }}</button>
        <a class="btn btn-outline-secondary" href="{{ route('staff.reservation-ground.index', ['lang' => $locale]) }}">{{ __('reservation_ground_ui.cancel') }}</a>
    </div>
</form>
<script src="{{ asset('js/reservation-ground-form.js').'?v='.substr(hash_file('sha256', public_path('js/reservation-ground-form.js')), 0, 12) }}" defer></script>
<script src="{{ asset('js/reservation-payment.js').'?v='.substr(hash_file('sha256', public_path('js/reservation-payment.js')), 0, 12) }}" defer></script>
@endsection
