{{-- S-04-U1 ticket finance inputs only: no form, save or supplier. TicketInput stays authoritative; the preview posts nothing. --}}
@props(['values' => []])
@php
    $values = is_array($values) ? $values : [];
    $bag = ($errors ?? null) instanceof \Illuminate\Support\ViewErrorBag ? $errors->getBag('default') : new \Illuminate\Support\MessageBag;
    // Old values are untrusted shapes: only scalars are restored, anything else renders blank with its field error.
    $old = fn (string $field): string => is_string($values[$field] ?? null) || is_int($values[$field] ?? null) ? (string) $values[$field] : '';
    $id = fn (string $field): string => 'ticket-'.str_replace('_', '-', $field);
    $error = fn (string $field): ?string => $bag->has($field) ? $id($field).'-error' : null;
    $described = fn (string $field, string $help = ''): string => trim($help.' '.$error($field));
    $moneyPattern = '(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,3})?';
    $countPattern = '(?:0|[1-9][0-9]{0,17})';
    // One text input per numeric field; values stay strings so no browser float rounding is involved.
    $numeric = fn (string $field, string $label, bool $money) => [
        'field' => $field, 'label' => $label, 'pattern' => $money ? $moneyPattern : $countPattern,
        'mode' => $money ? 'decimal' : 'numeric', 'help' => $money ? 'ticket-money-help' : 'ticket-count-help',
    ];
    $groups = [
        'counts' => array_map(fn ($c) => $numeric($c.'_count', __('reservation_ticket.fields.'.$c.'_count'), false), \App\Reservations\TicketFares::CATEGORIES),
        'totals' => [$numeric('total_sale_amount', __('reservation_ticket.fields.total_sale_amount'), true), $numeric('total_cost_amount', __('reservation_ticket.fields.total_cost_amount'), true)],
        'refunds' => [$numeric('refund_to_customer', __('reservation_ticket.fields.refund_to_customer'), true), $numeric('refund_from_supplier', __('reservation_ticket.fields.refund_from_supplier'), true)],
    ];
    $choices = [
        'operation_type' => __('reservation_ticket.operations'),
        'currency' => array_combine(\App\Reservations\TicketInput::CURRENCIES, \App\Reservations\TicketInput::CURRENCIES),
        'fare_mode' => __('reservation_ticket.fare_modes'),
    ];
    $confirmed = in_array($values['loss_confirmed'] ?? null, [true, 1, '1'], true);
@endphp
<div class="reservation-ticket-finance" data-ticket-finance
    data-message-operation="{{ __('reservation_ticket.preview_operation') }}" data-message-mode="{{ __('reservation_ticket.preview_mode') }}"
    data-message-incomplete="{{ __('reservation_ticket.preview_incomplete') }}" data-message-money="{{ __('reservation_ticket.money') }}"
    data-message-count="{{ __('reservation_ticket.count') }}" data-message-passengers="{{ __('reservation_ticket.passengers_required') }}"
    data-message-overflow="{{ __('reservation_ticket.fare_overflow') }}">
    <p class="form-text mt-0" id="ticket-finance-note">{{ __('reservation_ticket.server_note') }}</p>
    <p class="visually-hidden" id="ticket-count-help">{{ __('reservation_ticket.count_help') }}</p>
    <p class="visually-hidden" id="ticket-money-help">{{ __('reservation_ticket.money_help') }}</p>

    <div class="row g-4">
        @foreach (['operation_type', 'currency'] as $field)
            <div class="col-md-6">
                <label class="form-label" for="{{ $id($field) }}">{{ __('reservation_ticket.fields.'.$field) }}</label>
                <select class="form-select{{ $error($field) ? ' is-invalid' : '' }}" id="{{ $id($field) }}" name="{{ $field }}"
                    @if ($error($field)) aria-invalid="true" aria-describedby="{{ $error($field) }}" @endif>
                    <option value="">{{ __('reservation_ticket.choose') }}</option>
                    @foreach ($choices[$field] as $key => $label)
                        <option value="{{ $key }}" @selected($old($field) === (string) $key)>{{ $label }}</option>
                    @endforeach
                </select>
                @if ($error($field))<div class="invalid-feedback" id="{{ $error($field) }}">{{ $bag->first($field) }}</div>@endif
            </div>
        @endforeach
    </div>

    <fieldset class="mt-4">
        <legend class="form-label fw-medium">{{ __('reservation_ticket.passengers') }}</legend>
        <p class="form-text mt-0">{{ __('reservation_ticket.count_help') }}</p>
        <div class="row g-4">
            @foreach ($groups['counts'] as $input)
                <div class="col-md-4">
                    <label class="form-label" for="{{ $id($input['field']) }}">{{ $input['label'] }}</label>
                    <input type="text" class="form-control{{ $error($input['field']) ? ' is-invalid' : '' }}" id="{{ $id($input['field']) }}" name="{{ $input['field'] }}"
                        value="{{ $old($input['field']) }}" inputmode="{{ $input['mode'] }}" pattern="{{ $input['pattern'] }}" autocomplete="off" dir="ltr"
                        aria-describedby="{{ $described($input['field'], $input['help']) }}" @if ($error($input['field'])) aria-invalid="true" @endif>
                    @if ($error($input['field']))<div class="invalid-feedback" id="{{ $error($input['field']) }}">{{ $bag->first($input['field']) }}</div>@endif
                </div>
            @endforeach
        </div>
    </fieldset>

    <fieldset class="mt-4" id="ticket-ordinary-fares" data-ticket-branch="ordinary">
        <legend class="form-label fw-medium">{{ __('reservation_ticket.ordinary_fares') }}</legend>
        <p class="form-text mt-0">{{ __('reservation_ticket.money_help') }}</p>
        <div class="row g-4">
            <div class="col-md-6">
                <label class="form-label" for="{{ $id('fare_mode') }}">{{ __('reservation_ticket.fields.fare_mode') }}</label>
                <select class="form-select{{ $error('fare_mode') ? ' is-invalid' : '' }}" id="{{ $id('fare_mode') }}" name="fare_mode"
                    @if ($error('fare_mode')) aria-invalid="true" aria-describedby="{{ $error('fare_mode') }}" @endif>
                    <option value="">{{ __('reservation_ticket.choose') }}</option>
                    @foreach ($choices['fare_mode'] as $key => $label)
                        <option value="{{ $key }}" @selected($old('fare_mode') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                @if ($error('fare_mode'))<div class="invalid-feedback" id="{{ $error('fare_mode') }}">{{ $bag->first('fare_mode') }}</div>@endif
            </div>
        </div>

        <fieldset class="mt-4" id="ticket-total-only" data-ticket-fare-branch="total_only">
            <legend class="form-label">{{ __('reservation_ticket.fare_modes.total_only') }}</legend>
            <div class="row g-4">
                @foreach ($groups['totals'] as $input)
                    <div class="col-md-6">
                        <label class="form-label" for="{{ $id($input['field']) }}">{{ $input['label'] }}</label>
                        <input type="text" class="form-control{{ $error($input['field']) ? ' is-invalid' : '' }}" id="{{ $id($input['field']) }}" name="{{ $input['field'] }}"
                            value="{{ $old($input['field']) }}" inputmode="{{ $input['mode'] }}" pattern="{{ $input['pattern'] }}" autocomplete="off" dir="ltr"
                            aria-describedby="{{ $described($input['field'], $input['help']) }}" @if ($error($input['field'])) aria-invalid="true" @endif>
                        @if ($error($input['field']))<div class="invalid-feedback" id="{{ $error($input['field']) }}">{{ $bag->first($input['field']) }}</div>@endif
                    </div>
                @endforeach
            </div>
        </fieldset>

        <fieldset class="mt-4" id="ticket-per-category" data-ticket-fare-branch="per_category">
            <legend class="form-label">{{ __('reservation_ticket.fare_modes.per_category') }}</legend>
            @foreach (\App\Reservations\TicketFares::CATEGORIES as $category)
                <fieldset class="mb-4" id="ticket-{{ $category }}-fares" data-ticket-category="{{ $category }}">
                    <legend class="form-label fw-medium">{{ __('reservation_ticket.categories.'.$category) }}</legend>
                    <div class="row g-4">
                        @foreach (['sale', 'cost'] as $side)
                            @php($field = $category.'_unit_'.$side.'_amount')
                            <div class="col-md-6">
                                <label class="form-label" for="{{ $id($field) }}">{{ __('reservation_ticket.categories.'.$category) }}: {{ __('reservation_ticket.fields.unit_'.$side.'_amount') }}</label>
                                <input type="text" class="form-control{{ $error($field) ? ' is-invalid' : '' }}" id="{{ $id($field) }}" name="{{ $field }}"
                                    value="{{ $old($field) }}" inputmode="decimal" pattern="{{ $moneyPattern }}" autocomplete="off" dir="ltr"
                                    aria-describedby="{{ $described($field, 'ticket-money-help') }}" @if ($error($field)) aria-invalid="true" @endif>
                                @if ($error($field))<div class="invalid-feedback" id="{{ $error($field) }}">{{ $bag->first($field) }}</div>@endif
                                <p class="form-text mb-0">{{ __('reservation_ticket.line_'.$side) }}:
                                    <output id="ticket-{{ $category }}-line-{{ $side }}" data-ticket-line="{{ $category }}-{{ $side }}" for="{{ $id($field) }} {{ $id($category.'_count') }}">—</output></p>
                            </div>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach
            <dl class="row mb-0">
                @foreach (['sale', 'cost'] as $side)
                    <dt class="col-sm-6">{{ __('reservation_ticket.total_'.$side) }}</dt>
                    <dd class="col-sm-6"><output id="ticket-per-category-{{ $side }}-total" data-ticket-total="{{ $side }}">—</output></dd>
                @endforeach
            </dl>
        </fieldset>
    </fieldset>

    <fieldset class="mt-4" id="ticket-refund-amounts" data-ticket-branch="refund">
        <legend class="form-label fw-medium">{{ __('reservation_ticket.refund_amounts') }}</legend>
        <p class="form-text mt-0">{{ __('reservation_ticket.money_help') }}</p>
        <div class="row g-4">
            @foreach ($groups['refunds'] as $input)
                <div class="col-md-6">
                    <label class="form-label" for="{{ $id($input['field']) }}">{{ $input['label'] }}</label>
                    <input type="text" class="form-control{{ $error($input['field']) ? ' is-invalid' : '' }}" id="{{ $id($input['field']) }}" name="{{ $input['field'] }}"
                        value="{{ $old($input['field']) }}" inputmode="{{ $input['mode'] }}" pattern="{{ $input['pattern'] }}" autocomplete="off" dir="ltr"
                        aria-describedby="{{ $described($input['field'], $input['help']) }}" @if ($error($input['field'])) aria-invalid="true" @endif>
                    @if ($error($input['field']))<div class="invalid-feedback" id="{{ $error($input['field']) }}">{{ $bag->first($input['field']) }}</div>@endif
                </div>
            @endforeach
        </div>
    </fieldset>

    <div class="mt-4">
        <p class="form-label fw-medium mb-1" id="ticket-finance-result-label">{{ __('reservation_ticket.result') }}</p>
        <output class="fs-5" id="ticket-finance-result" data-ticket-result aria-labelledby="ticket-finance-result-label"
            aria-describedby="{{ trim('ticket-finance-result-help ticket-finance-hint '.$error('fares')) }}">—</output>
        <p class="form-text mb-0" id="ticket-finance-result-help">{{ __('reservation_ticket.result_help') }}</p>
        <p class="form-text mb-0" id="ticket-finance-hint" data-ticket-hint aria-live="polite"></p>
        @if ($error('fares'))<div class="invalid-feedback d-block" id="{{ $error('fares') }}">{{ $bag->first('fares') }}</div>@endif
    </div>

    <div class="alert alert-danger text-danger-emphasis mt-4 mb-0" id="ticket-finance-loss" data-ticket-loss role="alert" hidden>
        <i class="ti tabler-alert-circle me-1" aria-hidden="true"></i>
        <span data-ticket-loss-text data-template="{{ __('reservation_ticket.loss_warning') }}"></span>
    </div>

    <div class="form-check mt-3" id="ticket-loss-confirmation" data-ticket-confirmation>
        <input class="form-check-input{{ $error('loss_confirmed') ? ' is-invalid' : '' }}" type="checkbox" id="ticket-loss-confirmed" name="loss_confirmed" value="1"
            @checked($confirmed) aria-describedby="{{ $described('loss_confirmed', 'ticket-loss-confirmed-help') }}" @if ($error('loss_confirmed')) aria-invalid="true" @endif>
        <label class="form-check-label" for="ticket-loss-confirmed">{{ __('reservation_ticket.loss_confirm') }}</label>
        <p class="form-text mb-0" id="ticket-loss-confirmed-help">{{ __('reservation_ticket.loss_confirm_help') }}</p>
        @if ($error('loss_confirmed'))<div class="invalid-feedback" id="{{ $error('loss_confirmed') }}">{{ $bag->first('loss_confirmed') }}</div>@endif
    </div>
</div>
@once
    <script src="{{ asset('js/reservation-ticket-finance.js').'?v='.substr(hash_file('sha256', public_path('js/reservation-ticket-finance.js')), 0, 12) }}" defer></script>
@endonce
