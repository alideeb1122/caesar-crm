@extends('staff.layout')
@php
    $catalogTitle = __('visa_change_ui.change_title', ['id' => $item->public_id]);
    $hasLinkedErrorSummary = true;
    $resubmit = $command === 'resubmit';
    $latest = $item->active === null ? null : end($item->active->proposals);
    // Read-only values around the editable ones: the previous proposal for a correction, the approved version otherwise.
    $context = $resubmit ? $item->anchor : $item->base;
    $contextNames = $resubmit ? ($item->anchor_names ?? []) : $item->base_names;
    $notes = $resubmit && $latest !== null ? array_column(array_filter($latest->fields, fn (object $field): bool => $field->flagged), 'note', 'key') : [];
    $isSelected = fn (string $field): bool => in_array($field, $selected, true);
    // Selected fields show the form value (posted or the starting value); unselected ones only the read-only context value.
    $current = fn (string $field): string => $isSelected($field) ? ($values[$field] ?? '') : (is_array($context[$field] ?? null) ? '' : (string) ($context[$field] ?? ''));
    $label = fn (string $field): string => match ($field) {
        'status' => __('visa_change_ui.status_field'), 'customer_name' => __('visa_request_ui.customer_name_any'),
        default => __('visa_request_ui.fields.'.($field === 'passports' ? 'passport_lines' : $field)),
    };
    $invalid = fn (string $field): string => $errors->has($field) ? 'true' : 'false';
    $choiceFields = ['request_mode', ...array_values(\App\Http\Controllers\VisaRequestController::IDS)];
    $choices = array_values(array_intersect($choiceFields, $selected));
    $lookupMessages = [
        'loading' => __('visa_request_ui.lookup_loading'), 'empty' => __('visa_request_ui.picker_empty_search'), 'none' => __('visa_request_ui.picker_empty'),
        'failed' => __('visa_request_ui.lookup_failed'), 'short' => __('visa_request_ui.lookup_short'), 'session' => __('visa_request_ui.session_expired'),
        'forbidden' => __('visa_request.forbidden'), 'count' => __('visa_request_ui.lookup_count'), 'countryFirst' => __('visa_request_ui.choose_country_first'),
        'route' => __('visa_request_ui.route_required'),
    ];
    $enums = [
        'status' => [\App\Visa\VisaChangeRequests::STATUSES, 'statuses'],
        'payment_status' => [\App\Visa\VisaRequestInput::PAYMENT_STATUSES, 'payment_statuses'], 'cash_location' => [\App\Visa\VisaRequestInput::CASH_LOCATIONS, 'cash_locations'],
        'cash_method' => [\App\Visa\VisaRequestInput::CASH_METHODS, 'cash_method_options'], 'cash_channel' => [\App\Visa\VisaRequestInput::CASH_CHANNELS, 'cash_channel_options'],
        'customer_type' => [\App\Visa\VisaRequestInput::CUSTOMER_TYPES, 'customer_types'], 'currency_code' => [\App\Visa\VisaRequestInput::CURRENCIES, null],
    ];
    $lines = ['custom_supplier_name' => 120, 'transport_from' => 120, 'transport_to' => 120, 'customer_name' => 200, 'phone' => 40];
    $stale = $errors->has('expected_proposal') || $errors->has('expected_version');
    $chosenName = fn (string $kind): ?object => $chosen[$kind] ?? null;
    // Editable entry fields by subject; catalog choices are drawn above them. Every changeable field appears in exactly one group.
    $groups = [
        'status_notes' => ['status', ...\App\Visa\VisaVersionChange::REFUND, 'initial_notes'], 'financial' => ['payment_status', 'cash_location', 'cash_method', 'cash_channel', 'currency_code', 'sale_amount', 'cost_amount'],
        'customer' => ['customer_type', 'customer_name', 'phone', 'submission_date'], 'travelers' => ['passports'],
        'transport' => ['custom_supplier_name', 'transport_from', 'transport_to'],
    ];
    // Both route values are stored exactly when the recorded service requires them; an empty pair is not part of this request.
    $hasRoute = ($context['transport_from'] ?? null) !== null || ($context['transport_to'] ?? null) !== null;
    $routeNote = ! $isSelected('transport_from') && ! $isSelected('transport_to')
        && ($isSelected('service_id') || ($hasRoute && ($isSelected('request_mode') || $isSelected('country_id'))));
    $showAck = $isSelected('currency_code') || $currency_only_confirmed || $errors->has('currency_only_confirmed');
    $notice = match (true) {
        $item->base === null => 'unsupported',
        $item->active !== null && $item->active->state === 'awaiting_head' => 'awaiting_head_employee',
        $item->entry_open => 'entry_open',
        $item->locked => 'locked',
        default => null,
    };
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_change_ui.change_title', ['id' => $item->public_id]), 'help' => __('visa_change_ui.change_help')])
<div class="visa-request-toolbar mb-6">
    <div class="visa-request-actions">
        <span class="badge bg-label-primary">@include('visa.changes._value', ['field' => 'status', 'value' => $item->status])</span>
        <span class="badge bg-label-secondary">{{ __('visa_change_ui.version', ['version' => $item->current_version]) }}</span>
    </div>
    <a class="btn btn-text-secondary" href="{{ route('staff.visa-requests.show', ['publicId' => $item->public_id, 'lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_change_ui.back_detail') }}</a>
</div>
@if($outcome === 'uncertain')
    <div class="alert alert-warning" role="alert" id="change-outcome" tabindex="-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_change_ui.uncertain') }}</div>
@endif
@if($errors->isNotEmpty())
    <div class="alert alert-danger visa-request-summary" role="alert" tabindex="-1" id="request-error-summary">
        <h2 class="h6 mb-2">{{ __('visa_change_ui.errors_title') }}</h2>
        <p class="mb-2">{{ __('visa_change_ui.fix_errors') }}</p>
        <ul class="mb-0">
            @foreach($errors->getMessages() as $field => $list)
                @foreach($list as $message)
                    <li>
                        @if($open && $isSelected($field))<a href="#{{ in_array($field, $choiceFields, true) ? 'change-choices' : 'request-'.$field }}">{{ $label($field) }}: {{ $message }}</a>
                        @elseif(in_array($field, \App\Visa\VisaChangeRequests::FIELDS, true)){{ $label($field) }}: {{ $message }}
                        @elseif($open && in_array($field, ['currency_only_confirmed', 'employee_note'], true))<a href="#request-{{ $field }}">{{ $message }}</a>
                        @else{{ $message }}@endif
                    </li>
                @endforeach
            @endforeach
        </ul>
        @if($stale)<p class="mt-2 mb-0">{{ __('visa_change_ui.stale_help') }} <a href="{{ route('staff.visa-requests.change', ['publicId' => $item->public_id, 'lang' => $locale]) }}">{{ __('visa_change_ui.reload') }}</a></p>@endif
    </div>
@endif

@if(! $open)
    @if($notice !== null)
        <div class="alert alert-info" role="status">{{ __('visa_change_ui.'.$notice, ['proposal' => $latest?->proposal_number]) }}</div>
    @endif
@else
    @if($resubmit)
        <div class="alert alert-warning" role="status">
            <p class="mb-1 fw-medium">{{ __('visa_change_ui.resubmit_title', ['proposal' => $latest->proposal_number]) }}</p>
            <p class="mb-1"><span class="fw-medium">{{ __('visa_change_ui.head_reason') }}:</span> <span class="visa-request-notes" dir="auto">{{ $latest->decision_reason }}</span></p>
            <p class="mb-0 small">{{ __('visa_change_ui.flagged_help') }}</p>
        </div>
    @endif

    <form method="post" action="{{ route('staff.visa-requests.change-command', ['publicId' => $item->public_id, 'command' => $command, 'lang' => $locale]) }}" class="visa-request-form" enctype="multipart/form-data" data-visa-request-form data-visa-refund-form data-current-status="{{ $item->status }}">
        {{-- No data-busy-form: the shared handler would label every no-JavaScript picker post as saving; the key already makes a repeated save safe. --}}
        @csrf
        {{-- Without JavaScript, Enter in a field uses the first submit button; outside the picker that is the real save. --}}
        @if($picker === null)<noscript><button type="submit" name="intent" value="save" class="visually-hidden" tabindex="-1" aria-hidden="true">{{ __('visa_change_ui.submit_'.$command) }}</button></noscript>@endif
        <input type="hidden" name="idempotency_key" value="{{ $key }}">
        <input type="hidden" name="expected_version" value="{{ $expected_version }}">
        @if($resubmit)<input type="hidden" name="expected_proposal" value="{{ $expected_proposal }}">@endif
        {{-- Choice values: a selected one is posted even when empty (data-keep-empty); an unselected one has no name and is context only. --}}
        @foreach($choiceFields as $field)
            <input type="hidden" id="request-{{ $field }}" value="{{ $current($field) }}" @if($isSelected($field)) name="values[{{ $field }}]" data-keep-empty @endif>
        @endforeach

        @if($picker !== null)
            {{-- No-JavaScript picker, redrawn by a POST of this whole form; picking only fills the chosen ID and saves nothing. --}}
            <section class="card mb-6 visa-request-picker" aria-labelledby="picker-title" id="change-picker">
                <div class="card-header"><h2 id="picker-title" class="h5 mb-1">{{ __('visa_request_ui.picker_title', ['kind' => __('visa_request_ui.kinds.'.$picker['kind'])]) }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_request_ui.picker_help') }}</p></div>
                <div class="card-body">
                    <div class="visa-request-filters" role="search">
                        <div>
                            <label class="form-label" for="picker-search">{{ __('visa_request_ui.search') }}</label>
                            <input class="form-control @if($picker['error']) is-invalid @endif" type="search" id="picker-search" name="q" maxlength="120" value="{{ $picker['q'] ?? '' }}" autocomplete="off" @if($picker['error']) aria-describedby="picker-search-error" @endif>
                            @if($picker['error'])<p id="picker-search-error" class="invalid-feedback d-block">{{ $picker['error'] }}</p>@endif
                        </div>
                        <button class="btn btn-primary" type="submit" name="intent" value="search:{{ $picker['kind'] }}"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('visa_request_ui.search_apply') }}</button>
                    </div>
                    @if($picker['options'] !== null)
                        @if($picker['options']->isEmpty())
                            <p class="visa-request-empty mb-0" role="status">{{ __(($picker['q'] ?? '') !== '' ? 'visa_request_ui.picker_empty_search' : 'visa_request_ui.picker_empty') }}</p>
                        @else
                            <ul class="list-unstyled mb-0 visa-request-options">
                                @foreach($picker['options'] as $option)
                                    <li class="visa-request-option">
                                        <div>@include('visa.requests._names', ['ar' => $option->name_ar, 'en' => $option->name_en])</div>
                                        <button class="btn btn-sm btn-primary" type="submit" name="intent" value="pick:{{ $picker['kind'] }}:{{ (int) $option->id }}">{{ __('visa_request_ui.select') }}<span class="visually-hidden">: {{ $option->name_ar }}</span></button>
                                    </li>
                                @endforeach
                            </ul>
                            @if($picker['options']->lastPage() > 1)
                                <nav class="visa-request-pagination" aria-label="{{ __('visa_request_ui.pages') }}">
                                    <p class="text-body-secondary small mb-2">{{ __('visa_request_ui.page_of', ['current' => $picker['options']->currentPage(), 'last' => $picker['options']->lastPage(), 'total' => $picker['options']->total()]) }}</p>
                                    <div class="visa-request-actions">
                                        @if(! $picker['options']->onFirstPage())<button class="btn btn-sm btn-outline-primary" type="submit" name="intent" value="page:{{ $picker['kind'] }}:{{ $picker['options']->currentPage() - 1 }}">{{ __('visa_request_ui.previous') }}</button>@endif
                                        @if($picker['options']->hasMorePages())<button class="btn btn-sm btn-outline-primary" type="submit" name="intent" value="page:{{ $picker['kind'] }}:{{ $picker['options']->currentPage() + 1 }}">{{ __('visa_request_ui.next') }}</button>@endif
                                    </div>
                                </nav>
                            @endif
                        @endif
                    @endif
                </div>
            </section>
        @endif

        @unless($resubmit)
            <section class="card mb-6" aria-labelledby="change-select-title">
                <div class="card-header"><h2 id="change-select-title" class="h5 mb-1"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_change_ui.select_title') }}</h2><p class="mb-0 small text-body-secondary" id="change-select-help">{{ __('visa_change_ui.select_help') }}</p></div>
                <div class="card-body">
                    <fieldset aria-describedby="change-select-help">
                        <legend class="visually-hidden">{{ __('visa_change_ui.select_title') }}</legend>
                        <div class="visa-request-choices mb-4">
                            {{-- The refund pair follows the status choice; it has no checkbox of its own. --}}
                            @foreach(array_diff(\App\Visa\VisaChangeRequests::FIELDS, \App\Visa\VisaVersionChange::REFUND) as $field)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="change[]" value="{{ $field }}" id="change-{{ $field }}" @checked($isSelected($field))>
                                    <label class="form-check-label" for="change-{{ $field }}">{{ $label($field) }}</label>
                                </div>
                            @endforeach
                        </div>
                    </fieldset>
                    <button type="submit" name="intent" value="select" class="btn btn-outline-primary">{{ __('visa_change_ui.select_apply') }}</button>
                    <p class="form-text mt-3 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_change_ui.files_help') }}</p>
                </div>
            </section>
        @endunless

        <div class="visa-request-grid">
            <section class="card visa-request-wide" aria-labelledby="change-editable-title">
                <div class="card-header"><h2 id="change-editable-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_change_ui.editable') }}</h2></div>
                <div class="card-body">
                    @if($selected === [])
                        <p class="text-body-secondary mb-4" role="status">{{ __('visa_change_ui.editable_empty') }}</p>
                    @endif
                    @if($choices !== [])
                        <div id="change-choices" tabindex="-1" class="mb-5">
                            {{-- In-place choices for the selected catalog fields only; shown by visa-request-choices.js. --}}
                            <div data-visa-request-choices data-options-url="{{ route('staff.visa-requests.options') }}" data-locale="{{ $locale }}" data-messages="{{ json_encode($lookupMessages, JSON_UNESCAPED_UNICODE) }}" hidden>
                                @if($isSelected('request_mode'))
                                    <p class="form-label mb-2" id="choice-mode-label">{{ __('visa_request_ui.choose_mode') }}</p>
                                    <div class="btn-group flex-wrap mb-5 visa-request-mode-group" role="group" aria-labelledby="choice-mode-label">
                                        @foreach(\App\Visa\VisaRequestInput::MODES as $option)
                                            <button type="button" class="btn {{ $option === $current('request_mode') ? 'btn-primary' : 'btn-outline-primary' }}" data-mode="{{ $option }}" aria-pressed="{{ $option === $current('request_mode') ? 'true' : 'false' }}">{{ __('visa_request_ui.modes.'.$option) }}</button>
                                        @endforeach
                                    </div>
                                @endif
                                <div class="row g-5">
                                    @foreach(\App\Http\Controllers\VisaRequestController::IDS as $kind => $field)
                                        @if($isSelected($field))
                                            <div class="col-md-6" data-combo-cell="{{ $kind }}">@include('visa.requests._combo', ['kind' => $kind, 'field' => $field, 'row' => $chosenName($kind)])
                                                @if(($notes[$field] ?? null) !== null)<p class="form-text mb-0"><span class="fw-medium">{{ __('visa_change_ui.note') }}:</span> <span class="visa-request-notes" dir="auto">{{ $notes[$field] }}</span></p>@endif
                                            </div>
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                            <noscript>
                                <p class="text-warning-emphasis small"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_change_ui.picker_fallback') }}</p>
                                @if($isSelected('request_mode'))
                                    <p class="form-label mb-2">{{ __('visa_change_ui.mode_fallback') }}</p>
                                    <div class="visa-request-actions mb-4">
                                        @foreach(\App\Visa\VisaRequestInput::MODES as $option)
                                            <button type="submit" name="intent" value="mode:{{ $option }}" class="btn btn-sm {{ $option === $current('request_mode') ? 'btn-primary' : 'btn-outline-primary' }}" aria-pressed="{{ $option === $current('request_mode') ? 'true' : 'false' }}">{{ __('visa_request_ui.modes.'.$option) }}</button>
                                        @endforeach
                                    </div>
                                    @if(($notes['request_mode'] ?? null) !== null)<p class="form-text"><span class="fw-medium">{{ __('visa_change_ui.note') }}:</span> <span class="visa-request-notes" dir="auto">{{ $notes['request_mode'] }}</span></p>@endif
                                @endif
                                <dl class="visa-request-choices">
                                    @foreach(\App\Http\Controllers\VisaRequestController::IDS as $kind => $field)
                                        @if($isSelected($field))
                                            @php($row = $chosenName($kind))
                                            <div class="visa-request-choice">
                                                <dt>{{ __('visa_request_ui.kinds.'.$kind) }}</dt>
                                                <dd>
                                                    @if($row)@include('visa.requests._names', ['ar' => $row->name_ar, 'en' => $row->name_en])@if($row->status !== 'active')<p class="text-danger small mb-0">{{ __('visa_request_ui.inactive_choice') }}</p>@endif
                                                    @else<span class="text-body-secondary">{{ __('visa_request_ui.not_chosen') }}</span>@endif
                                                    <div class="visa-request-actions">
                                                        <button type="submit" name="intent" value="search:{{ $kind }}" class="btn btn-sm btn-outline-primary">{{ __($row ? 'visa_request_ui.change' : 'visa_request_ui.choose') }}<span class="visually-hidden">: {{ __('visa_request_ui.kinds.'.$kind) }}</span></button>
                                                        @if($row)<button type="submit" name="intent" value="clear:{{ $kind }}" class="btn btn-sm btn-text-secondary">{{ __('visa_request_ui.remove') }}<span class="visually-hidden">: {{ __('visa_request_ui.kinds.'.$kind) }}</span></button>@endif
                                                    </div>
                                                </dd>
                                            </div>
                                        @endif
                                    @endforeach
                                </dl>
                            </noscript>
                            @if($routeNote)<p class="form-text mb-0" id="change-route-note"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_change_ui.route_not_selected') }}</p>@endif
                            @foreach($choices as $field)@include('visa.requests._error', ['field' => $field, 'target' => 'change-choices'])@endforeach
                        </div>
                    @endif

                    @foreach($groups as $group => $members)
                        @php($inGroup = array_values(array_intersect($members, $selected)))
                        @continue($inGroup === [] && ! ($group === 'financial' && $showAck))
                        {{-- Semantic grouping only: the same controls, names and keys as one list. --}}
                        <fieldset class="visa-change-group mb-5">
                            <legend class="h6 mb-3">{{ __('visa_change_ui.groups.'.$group) }}</legend>
                            @if($group === 'financial')<p class="form-text mb-3">{{ __('visa_change_ui.payment_help') }}</p>@endif
                            <div class="row g-5">
                        @foreach($inGroup as $name)
                            <div class="{{ in_array($name, ['initial_notes', 'passports'], true) ? 'col-12' : 'col-md-6' }}" @if(in_array($name, \App\Visa\VisaVersionChange::REFUND, true)) data-visa-refund-field @endif>
                                <label class="form-label" for="request-{{ $name }}">{{ $label($name) }}</label>
                                @if(isset($enums[$name]))
                                    @php([$options, $labels] = $enums[$name])
                                    <select class="form-select @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" @if($labels === null) dir="ltr" @endif aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-note request-{{ $name }}-error">
                                        <option value="">{{ __('visa_request_ui.choose_option') }}</option>
                                        @foreach($options as $option)<option value="{{ $option }}" @selected($current($name) === $option)>{{ $labels === null ? $option : __('visa_request_ui.'.$labels.'.'.$option) }}</option>@endforeach
                                        {{-- An earlier stored value stays visible as itself; the service refuses it for a new version. --}}
                                        @if($current($name) !== '' && ! in_array($current($name), $options, true))<option value="{{ $current($name) }}" selected>{{ ($labels !== null && \Illuminate\Support\Facades\Lang::has('visa_request_ui.'.$labels.'.'.$current($name)) ? __('visa_request_ui.'.$labels.'.'.$current($name)) : $current($name)) }} ({{ __('visa_request_ui.legacy_value') }})</option>@endif
                                    </select>
                                @elseif($name === 'submission_date')
                                    <input class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" type="date" value="{{ $current($name) }}" dir="ltr" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-note request-{{ $name }}-error">
                                @elseif(in_array($name, ['sale_amount', 'cost_amount'], true))
                                    <input class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" value="{{ $current($name) }}" inputmode="decimal" maxlength="19" dir="ltr" autocomplete="off" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-help request-{{ $name }}-note request-{{ $name }}-error">
                                    <p id="request-{{ $name }}-help" class="form-text mb-0">{{ __('visa_change_ui.profit_help') }}</p>
                                @elseif(in_array($name, \App\Visa\VisaVersionChange::REFUND, true))
                                    <input class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" value="{{ $current($name) }}" inputmode="decimal" maxlength="19" dir="ltr" autocomplete="off" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-help request-{{ $name }}-note request-{{ $name }}-error">
                                    <p id="request-{{ $name }}-help" class="form-text mb-0">{{ __('visa_change_ui.refund_help') }}</p>
                                @elseif($name === 'initial_notes')
                                    <textarea class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" rows="5" dir="auto" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-note request-{{ $name }}-error">{{ $current($name) }}</textarea>
                                @elseif($name === 'passports')
                                    <textarea class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" rows="5" dir="ltr" autocomplete="off" spellcheck="false" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-help request-{{ $name }}-note request-{{ $name }}-error">{{ $current($name) }}</textarea>
                                    <p id="request-{{ $name }}-help" class="form-text mb-0">{{ __('visa_request_ui.passport_help') }}</p>
                                @else
                                    <input class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" value="{{ $current($name) }}" maxlength="{{ $lines[$name] ?? 200 }}" @if($name === 'phone') type="tel" dir="ltr" @else dir="auto" @endif autocomplete="off" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-note request-{{ $name }}-error">
                                @endif
                                <p id="request-{{ $name }}-note" class="form-text mb-0">@if(($notes[$name] ?? null) !== null)<span class="fw-medium">{{ __('visa_change_ui.note') }}:</span> <span class="visa-request-notes" dir="auto">{{ $notes[$name] }}</span>@endif</p>
                                @include('visa.requests._error', ['field' => $name])
                            </div>
                        @endforeach
                        @if($group === 'financial' && ($isSelected('sale_amount') || $isSelected('cost_amount')))
                            @include('visa.requests._profit', ['fixed' => array_filter([
                                'sale_amount' => $isSelected('sale_amount') ? null : $current('sale_amount'),
                                'cost_amount' => $isSelected('cost_amount') ? null : $current('cost_amount'),
                                'currency_code' => $isSelected('currency_code') ? null : $current('currency_code'),
                            ], fn (?string $fixedValue): bool => $fixedValue !== null)])
                        @endif
                            </div>
                    @if($group === 'financial' && $showAck)
                        <div class="form-check mt-5">
                            <input class="form-check-input @error('currency_only_confirmed') is-invalid @enderror" type="checkbox" name="currency_only_confirmed" value="1" id="request-currency_only_confirmed" @checked($currency_only_confirmed) aria-describedby="request-currency_only_confirmed-help request-currency_only_confirmed-error">
                            <label class="form-check-label" for="request-currency_only_confirmed">{{ __('visa_change_ui.currency_only') }}</label>
                            <p id="request-currency_only_confirmed-help" class="form-text mb-0">{{ __('visa_change_ui.currency_help') }}</p>
                            @include('visa.requests._error', ['field' => 'currency_only_confirmed'])
                        </div>
                    @endif
                        </fieldset>
                    @endforeach
                    <div class="mt-5">
                        <label class="form-label" for="request-employee_note">{{ __('visa_change_ui.employee_note') }}</label>
                        <textarea class="form-control @error('employee_note') is-invalid @enderror" id="request-employee_note" name="employee_note" rows="3" dir="auto" aria-invalid="{{ $invalid('employee_note') }}" aria-describedby="request-employee_note-error">{{ $employee_note }}</textarea>
                        @include('visa.requests._error', ['field' => 'employee_note'])
                    </div>
                </div>
            </section>

            @if($isSelected(\App\Visa\VisaFileCandidate::FIELD))
                <section class="card visa-request-wide" aria-labelledby="change-files-edit-title">
                    <div class="card-header"><h2 id="change-files-edit-title" class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.fields.attachments') }}</h2></div>
                    <div class="card-body">
                        @include('visa.requests._file_intake', ['files' => $resubmit ? ($item->anchor_files ?? []) : $item->files, 'keep' => $keep ?? [], 'redrawn' => $redrawn ?? false, 'note' => $notes[\App\Visa\VisaFileCandidate::FIELD] ?? null])
                    </div>
                </section>
            @endif
            <section class="card visa-request-wide" aria-labelledby="change-context-title">
                <div class="card-header"><h2 id="change-context-title" class="h5 mb-0"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __($resubmit ? 'visa_change_ui.context_anchor' : 'visa_change_ui.context') }}</h2></div>
                <div class="card-body">
                    {{-- Read-only context: no form control and no name, so nothing here can be submitted. --}}
                    <dl class="visa-request-choices mb-0">
                        @foreach(\App\Visa\VisaChangeRequests::FIELDS as $field)
                            @continue($isSelected($field) || $field === \App\Visa\VisaFileCandidate::FIELD || (! $hasRoute && in_array($field, ['transport_from', 'transport_to'], true))
                                || (in_array($field, \App\Visa\VisaVersionChange::REFUND, true) && ($context['status'] ?? null) !== 'rejected'))
                            <div class="visa-request-choice @if(in_array($field, ['initial_notes', 'passports'], true)) visa-request-wide @endif"><dt>{{ $label($field) }}</dt><dd>@include('visa.changes._value', ['field' => $field, 'value' => $context[$field] ?? null, 'names' => $contextNames[$field] ?? null])</dd></div>
                        @endforeach
                    </dl>
                </div>
            </section>
        </div>

        <div class="card mt-6">
            <div class="card-body">
                @include('visa.requests._error', ['field' => 'form', 'target' => 'request-error-summary'])
                <div class="visa-request-actions">
                    <x-vuexy-submit :label="__('visa_change_ui.submit_'.$command)" :busy-label="__('visa_change_ui.working')" icon="device-floppy" name="intent" value="save" />
                </div>
            </div>
        </div>
    </form>
    <script src="{{ asset('js/visa-refund-fields.js').'?v='.substr(hash_file('sha256', public_path('js/visa-refund-fields.js')), 0, 12) }}" defer></script>
    @if($choices !== [])
        <script src="{{ asset('js/visa-request-choices.js').'?v='.substr(hash_file('sha256', public_path('js/visa-request-choices.js')), 0, 12) }}" defer></script>
    @endif
@endif
<div class="visa-request-grid mt-6">
    @include('visa.changes._files', ['files' => $item->files])
    @include('visa.changes._history', ['changes' => $item->changes])
</div>
@endsection
