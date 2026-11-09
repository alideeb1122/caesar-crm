@extends('staff.layout')
@php
    $catalogTitle = __('visa_review_ui.correction_title', ['id' => $item->public_id]);
    $hasLinkedErrorSummary = true;
    $round = $item->round;
    $open = $round !== null && $item->base !== null;
    $selected = $open ? array_column($round->fields, 'key') : [];
    $notes = $open ? array_column($round->fields, 'note', 'key') : [];
    $isSelected = fn (string $field): bool => in_array($field, $selected, true);
    // Selected fields show the form value (posted or the approved start); unselected ones only the approved value.
    $current = fn (string $field): string => $isSelected($field) ? ($values[$field] ?? '') : (is_array($item->base[$field] ?? null) ? '' : (string) ($item->base[$field] ?? ''));
    $label = fn (string $field): string => __('visa_request_ui.fields.'.($field === 'passports' ? 'passport_lines' : $field));
    $invalid = fn (string $field): string => $errors->has($field) ? 'true' : 'false';
    $choiceFields = ['request_mode', ...array_values(\App\Http\Controllers\VisaRequestController::IDS)];
    $kinds = array_flip(\App\Http\Controllers\VisaRequestController::IDS);
    $choices = array_values(array_intersect($choiceFields, $selected));
    $lookupMessages = [
        'loading' => __('visa_request_ui.lookup_loading'), 'empty' => __('visa_request_ui.picker_empty_search'), 'none' => __('visa_request_ui.picker_empty'),
        'failed' => __('visa_request_ui.lookup_failed'), 'short' => __('visa_request_ui.lookup_short'), 'session' => __('visa_request_ui.session_expired'),
        'forbidden' => __('visa_request.forbidden'), 'count' => __('visa_request_ui.lookup_count'), 'countryFirst' => __('visa_request_ui.choose_country_first'),
        'route' => __('visa_request_ui.route_required'),
    ];
    $enums = [
        'payment_status' => [\App\Visa\VisaRequestInput::PAYMENT_STATUSES, 'payment_statuses'], 'cash_location' => [\App\Visa\VisaRequestInput::CASH_LOCATIONS, 'cash_locations'],
        'cash_method' => [\App\Visa\VisaRequestInput::CASH_METHODS, 'cash_method_options'], 'cash_channel' => [\App\Visa\VisaRequestInput::CASH_CHANNELS, 'cash_channel_options'],
        'customer_type' => [\App\Visa\VisaRequestInput::CUSTOMER_TYPES, 'customer_types'], 'currency_code' => [\App\Visa\VisaRequestInput::CURRENCIES, null],
    ];
    $lines = ['custom_supplier_name' => 120, 'transport_from' => 120, 'transport_to' => 120, 'customer_name' => 200, 'phone' => 40];
    $stale = $errors->has('expected_round') || $errors->has('expected_version');
    $chosenName = fn (string $kind): ?object => $chosen[$kind] ?? null;
    // The catalog stores both route values exactly when the recorded service requires them, so an empty pair is not part of this request.
    $hasRoute = $open && (($item->base['transport_from'] ?? null) !== null || ($item->base['transport_to'] ?? null) !== null);
    $routeReturned = $isSelected('transport_from') || $isSelected('transport_to');
    // A service change can add or remove the route requirement; without the route fields returned that save is refused, so say it first.
    $routeNote = $open && ! $routeReturned && ($isSelected('service_id') || ($hasRoute && ($isSelected('request_mode') || $isSelected('country_id'))));
    $amounts = $isSelected('sale_amount') || $isSelected('cost_amount');
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_review_ui.correction_title', ['id' => $item->public_id]), 'help' => __('visa_review_ui.correction_help')])
<div class="visa-request-toolbar mb-6">
    <span class="badge bg-label-primary">{{ __('visa_request_ui.statuses.'.$item->status) }}</span>
    <a class="btn btn-text-secondary" href="{{ route('staff.visa-requests.show', ['publicId' => $item->public_id, 'lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_review_ui.back_detail') }}</a>
</div>
@if(! $open)
    @if($outcome === 'uncertain')
        <div class="alert alert-warning" role="alert">{{ __('visa_review_ui.uncertain') }}</div>
    @endif
    @if($errors->isNotEmpty())
        <div class="alert alert-danger" role="alert">
            <h2 class="h6 mb-2">{{ __('visa_review_ui.errors_title') }}</h2>
            <ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </div>
    @endif
    <div class="alert alert-info" role="status">{{ __($item->unsupported ? 'visa_review_ui.correction_unsupported' : 'visa_review_ui.correction_none') }}</div>
@else
    <div class="alert alert-warning" role="status">
        <p class="mb-1 fw-medium">{{ __('visa_review_ui.correction_waiting', ['round' => $round->round_number]) }}</p>
        <p class="mb-0"><span class="fw-medium">{{ __('visa_review_ui.head_reason') }}:</span> <span class="visa-request-notes" dir="auto">{{ $round->return_reason }}</span></p>
    </div>
    @if($outcome === 'uncertain')
        <div class="alert alert-warning" role="alert" id="correction-outcome" tabindex="-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_review_ui.uncertain') }}</div>
    @endif
    @if($errors->isNotEmpty())
        <div class="alert alert-danger visa-request-summary" role="alert" tabindex="-1" id="request-error-summary">
            <h2 class="h6 mb-2">{{ __('visa_review_ui.errors_title') }}</h2>
            <p class="mb-2">{{ __('visa_review_ui.fix_errors') }}</p>
            <ul class="mb-0">
                @foreach($errors->getMessages() as $field => $list)
                    @foreach($list as $message)
                        <li>
                            @if($isSelected($field))<a href="#{{ in_array($field, $choiceFields, true) ? 'correction-choices' : 'request-'.$field }}">{{ $label($field) }}: {{ $message }}</a>
                            @elseif(in_array($field, \App\Visa\VisaRequestInput::FIELDS, true)){{ $label($field) }}: {{ $message }} {{ __('visa_review_ui.unselected_error') }}
                            @else{{ $message }}@endif
                        </li>
                    @endforeach
                @endforeach
            </ul>
            @if($stale)<p class="mt-2 mb-0">{{ __('visa_review_ui.stale_help') }} <a href="{{ route('staff.visa-requests.correction', ['publicId' => $item->public_id, 'lang' => $locale]) }}">{{ __('visa_review_ui.reload') }}</a></p>@endif
        </div>
    @endif

    <form method="post" action="{{ route('staff.visa-requests.resubmit', ['publicId' => $item->public_id, 'lang' => $locale]) }}" class="visa-request-form" enctype="multipart/form-data" data-visa-request-form>
        {{-- No data-busy-form: the shared handler would label every no-JavaScript picker post as saving; the key already makes a repeated save safe. --}}
        @csrf
        {{-- Without JavaScript, Enter in a field uses the first submit button; outside the picker that is the real save. --}}
        @if($picker === null)<noscript><button type="submit" name="intent" value="save" class="visually-hidden" tabindex="-1" aria-hidden="true">{{ __('visa_review_ui.submit') }}</button></noscript>@endif
        <input type="hidden" name="idempotency_key" value="{{ $key }}">
        <input type="hidden" name="expected_round" value="{{ $expected_round }}">
        <input type="hidden" name="expected_version" value="{{ $expected_version }}">
        {{-- Choice values: a selected one is posted even when empty (data-keep-empty); an unselected one has no name and is context only. --}}
        @foreach($choiceFields as $field)
            <input type="hidden" id="request-{{ $field }}" value="{{ $current($field) }}" @if($isSelected($field)) name="values[{{ $field }}]" data-keep-empty @endif>
        @endforeach

        @if($picker !== null)
            {{-- No-JavaScript picker, redrawn by a POST of this whole form; picking only fills the chosen ID and saves nothing. --}}
            <section class="card mb-6 visa-request-picker" aria-labelledby="picker-title" id="correction-picker">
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

        <div class="visa-request-grid">
            <section class="card visa-request-wide" aria-labelledby="correction-editable-title">
                <div class="card-header"><h2 id="correction-editable-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_review_ui.editable') }}</h2></div>
                <div class="card-body">
                    @if($choices !== [])
                        <div id="correction-choices" tabindex="-1" class="mb-5">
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
                                                @if(($notes[$field] ?? null) !== null)<p class="form-text mb-0"><span class="fw-medium">{{ __('visa_review_ui.note') }}:</span> <span class="visa-request-notes" dir="auto">{{ $notes[$field] }}</span></p>@endif
                                            </div>
                                        @endif
                                    @endforeach
                                </div>
                            </div>
                            <noscript>
                                <p class="text-warning-emphasis small"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_review_ui.picker_fallback') }}</p>
                                @if($isSelected('request_mode'))
                                    <p class="form-label mb-2">{{ __('visa_review_ui.mode_fallback') }}</p>
                                    <div class="visa-request-actions mb-4">
                                        @foreach(\App\Visa\VisaRequestInput::MODES as $option)
                                            <button type="submit" name="intent" value="mode:{{ $option }}" class="btn btn-sm {{ $option === $current('request_mode') ? 'btn-primary' : 'btn-outline-primary' }}" aria-pressed="{{ $option === $current('request_mode') ? 'true' : 'false' }}">{{ __('visa_request_ui.modes.'.$option) }}</button>
                                        @endforeach
                                    </div>
                                    @if(($notes['request_mode'] ?? null) !== null)<p class="form-text"><span class="fw-medium">{{ __('visa_review_ui.note') }}:</span> <span class="visa-request-notes" dir="auto">{{ $notes['request_mode'] }}</span></p>@endif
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
                            @if($routeNote)<p class="form-text mb-0" id="correction-route-note"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_review_ui.route_not_returned') }}</p>@endif
                            @foreach($choices as $field)@include('visa.requests._error', ['field' => $field, 'target' => 'correction-choices'])@endforeach
                        </div>
                    @endif

                    <div class="row g-5">
                        @foreach($round->fields as $field)
                            @continue(in_array($field->key, $choiceFields, true) || $field->key === \App\Visa\VisaFileCandidate::FIELD)
                            @php($name = $field->key)
                            <div class="{{ in_array($name, ['initial_notes', 'passports'], true) ? 'col-12' : 'col-md-6' }}">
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
                                    <input class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" value="{{ $current($name) }}" inputmode="decimal" maxlength="19" dir="ltr" autocomplete="off" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-note request-{{ $name }}-error">
                                @elseif($name === 'initial_notes')
                                    <textarea class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" rows="5" dir="auto" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-note request-{{ $name }}-error">{{ $current($name) }}</textarea>
                                @elseif($name === 'passports')
                                    <textarea class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" rows="5" dir="ltr" autocomplete="off" spellcheck="false" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-help request-{{ $name }}-note request-{{ $name }}-error">{{ $current($name) }}</textarea>
                                    <p id="request-{{ $name }}-help" class="form-text mb-0">{{ __('visa_request_ui.passport_help') }}</p>
                                @else
                                    <input class="form-control @error($name) is-invalid @enderror" id="request-{{ $name }}" name="values[{{ $name }}]" value="{{ $current($name) }}" maxlength="{{ $lines[$name] ?? 200 }}" @if($name === 'phone') type="tel" dir="ltr" @else dir="auto" @endif autocomplete="off" aria-invalid="{{ $invalid($name) }}" aria-describedby="request-{{ $name }}-note request-{{ $name }}-error">
                                @endif
                                <p id="request-{{ $name }}-note" class="form-text mb-0">@if($field->note !== null)<span class="fw-medium">{{ __('visa_review_ui.note') }}:</span> <span class="visa-request-notes" dir="auto">{{ $field->note }}</span>@endif</p>
                                @include('visa.requests._error', ['field' => $name])
                            </div>
                        @endforeach
                        @if($amounts)
                            @include('visa.requests._profit', ['fixed' => array_filter([
                                'sale_amount' => $isSelected('sale_amount') ? null : $current('sale_amount'),
                                'cost_amount' => $isSelected('cost_amount') ? null : $current('cost_amount'),
                                'currency_code' => $isSelected('currency_code') ? null : $current('currency_code'),
                            ], fn (?string $fixedValue): bool => $fixedValue !== null)])
                        @endif
                    </div>
                    @foreach($round->fields as $field)
                        @if($field->key === \App\Visa\VisaFileCandidate::FIELD)
                            @include('visa.requests._file_intake', ['files' => $item->base_files ?? [], 'keep' => $keep ?? [], 'redrawn' => ($keep ?? null) !== null && ($redrawn ?? false), 'note' => $field->note])
                        @endif
                    @endforeach
                </div>
            </section>

            <section class="card visa-request-wide" aria-labelledby="correction-context-title">
                <div class="card-header"><h2 id="correction-context-title" class="h5 mb-0"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('visa_review_ui.context') }}</h2></div>
                <div class="card-body">
                    {{-- Read-only context: no form control and no name, so nothing here can be submitted. --}}
                    <dl class="visa-request-choices mb-0">
                        @foreach(\App\Visa\VisaRequestInput::FIELDS as $field)
                            {{-- No empty departure/destination rows for a request whose service has no route. --}}
                            @continue($isSelected($field) || (! $hasRoute && in_array($field, ['transport_from', 'transport_to'], true)))
                            <div class="visa-request-choice @if(in_array($field, ['initial_notes', 'passports'], true)) visa-request-wide @endif"><dt>{{ $label($field) }}</dt><dd>@include('visa.reviews._value', ['field' => $field, 'value' => $item->base[$field], 'names' => $item->base_names[$field] ?? null])</dd></div>
                        @endforeach
                    </dl>
                </div>
            </section>
        </div>

        <div class="card mt-6">
            <div class="card-body">
                @include('visa.requests._error', ['field' => 'form', 'target' => 'request-error-summary'])
                <div class="visa-request-actions">
                    <x-vuexy-submit :label="__('visa_review_ui.submit')" :busy-label="__('visa_review_ui.working')" icon="device-floppy" name="intent" value="save" />
                </div>
            </div>
        </div>
    </form>
    @if($choices !== [])
        <script src="{{ asset('js/visa-request-choices.js').'?v='.substr(hash_file('sha256', public_path('js/visa-request-choices.js')), 0, 12) }}" defer></script>
    @endif
@endif
<div class="mt-6">@include('visa.reviews._rounds', ['rounds' => $item->rounds])</div>
@endsection
