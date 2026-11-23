@extends('staff.layout')
@php
    $catalogTitle = __('visa_request_ui.create_title');
    // This page renders its own linked error summary next to the form.
    $hasLinkedErrorSummary = true;
    $mode = $state['mode'];
    // Controls stay visible whenever the submission carried a value or an error for them, so a redraw never drops input.
    $kept = fn (string $field): bool => ($old[$field] ?? '') !== '' || $errors->has($field);
    $showRoute = $route || $kept('transport_from') || $kept('transport_to');
    $showCustomSupplier = $chosen['supplier'] === null || $kept('custom_supplier_name');
    $fields = \App\Http\Controllers\VisaRequestController::IDS;
    $value = fn (string $field, string $default = ''): string => $old[$field] ?? $default;
    $invalid = fn (string $field): string => $errors->has($field) ? 'true' : 'false';
    $describe = fn (string $field, bool $help = false): string => trim(($help ? 'request-'.$field.'-help ' : '').'request-'.$field.'-error');
    $choiceFields = ['request_mode', ...array_values($fields)];
    $passportReaderAssets = \App\Visa\PassportReaderAssets::urls();
    $messages = [
        'errorsTitle' => __('visa_request_ui.errors_title'), 'fixErrors' => __('visa_request_ui.fix_errors'), 'uncertain' => __('visa_request_ui.uncertain'),
        'session' => __('visa_request_ui.session_expired'), 'tooLarge' => __('visa_request_ui.too_large'), 'forbidden' => __('visa_request.forbidden'),
        'network' => __('visa_request_ui.network'), 'unexpected' => __('visa_request_ui.unexpected'), 'unavailable' => __('visa_request_ui.unavailable'),
        'progress' => __('visa_request_ui.upload_progress'), 'saving' => __('visa_request_ui.upload_saving'),
        'renewed' => __('visa_request_ui.session_renewed'), 'renewFailed' => __('visa_request_ui.session_renew_failed'),
    ];
    $lookupMessages = [
        'loading' => __('visa_request_ui.lookup_loading'), 'empty' => __('visa_request_ui.picker_empty_search'), 'none' => __('visa_request_ui.picker_empty'),
        'failed' => __('visa_request_ui.lookup_failed'), 'short' => __('visa_request_ui.lookup_short'), 'session' => __('visa_request_ui.session_expired'),
        'forbidden' => __('visa_request.forbidden'), 'count' => __('visa_request_ui.lookup_count'), 'countryFirst' => __('visa_request_ui.choose_country_first'),
        'route' => __('visa_request_ui.route_required'),
    ];
    // Which catalog controls apply to each request type (VisaRequestInput: visa never has a service, service never a type).
    $applies = ['visa' => ['type'], 'service' => ['service'], 'other' => []];
    $select = function (string $field, array $options, string $labels) use ($value, $invalid, $describe): string {
        $html = '<select class="form-select'.(($invalid($field) === 'true') ? ' is-invalid' : '').'" id="request-'.$field.'" name="'.$field.'" required aria-invalid="'.$invalid($field).'" aria-describedby="'.$describe($field).'">';
        $html .= '<option value="">'.e(__('visa_request_ui.choose_option')).'</option>';
        foreach ($options as $option) {
            $html .= '<option value="'.e($option).'"'.($value($field) === $option ? ' selected' : '').'>'.e(__($labels.'.'.$option)).'</option>';
        }

        return $html.'</select>';
    };
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_request_ui.create_title'), 'help' => __('visa_request_ui.form_help')])
@foreach($notices as $notice)<div class="alert alert-warning" role="status"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ $notice }}</div>@endforeach
@if($outcome === 'uncertain')
    <div class="alert alert-warning" role="alert" id="request-outcome" tabindex="-1">
        <p class="mb-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_request_ui.uncertain') }}</p>
        <p class="mb-0">{{ __('visa_request_ui.uncertain_files') }}</p>
    </div>
@endif
{{-- Filled by the server after a native failure, or by the upload script after an XHR failure. --}}
<div class="alert alert-danger visa-request-summary" role="alert" tabindex="-1" id="request-error-summary" data-error-summary @if($errors->isEmpty()) hidden @endif>
    <h2 class="h6 mb-2">{{ __('visa_request_ui.errors_title') }}</h2>
    <p class="mb-2" data-error-intro>{{ __('visa_request_ui.fix_errors') }}</p>
    <ul class="mb-0" data-error-list>
        @foreach($errors->getMessages() as $field => $list)
            @foreach($list as $message)
                <li>@if($field === 'form'){{ $message }}@else<a href="#{{ in_array($field, $choiceFields, true) ? 'request-choices' : ($field === 'passport_lines' ? 'request-travelers' : 'request-'.$field) }}">{{ __('visa_request_ui.fields.'.$field) }}: {{ $message }}</a>@endif</li>
            @endforeach
        @endforeach
    </ul>
    @if($keyProblem)<p class="mt-2 mb-0">{{ __('visa_request_ui.key_problem') }} <a href="{{ $newUrl }}">{{ __('visa_request_ui.new_request') }}</a></p>@endif
</div>
@if($failed)<div class="alert alert-info" role="status"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.reselect_files') }}</div>@endif
<div class="alert alert-danger" role="alert" tabindex="-1" id="request-form-alert" hidden></div>
@include('visa.requests._fallback')
<form method="post" enctype="multipart/form-data" action="{{ route('staff.visa-requests.store', ['lang' => $locale]) }}" class="visa-request-form" data-visa-request-form data-require-supplier data-account-code="{{ $user->account_code }}" data-session-renew-url="{{ route('staff.visa-requests.create', ['lang' => $locale]) }}" data-messages="{{ json_encode($messages, JSON_UNESCAPED_UNICODE) }}">
    @csrf
    <div class="alert alert-warning" data-session-panel hidden>
        <p class="mb-3" data-session-message role="status">{{ __('visa_request_ui.session_expired') }}</p>
        <div class="visa-request-actions" data-session-actions>
            <a class="btn btn-outline-primary" href="{{ route('login', ['lang' => $locale]) }}" target="_blank" rel="noopener">{{ __('visa_request_ui.session_login') }}</a>
            <button type="button" class="btn btn-primary" data-session-renew>{{ __('visa_request_ui.session_renew') }}</button>
        </div>
    </div>
    <input type="hidden" name="idempotency_key" value="{{ $key }}">
    {{-- The submitted choice values are echoed exactly; an empty choice is disabled so it is never posted. --}}
    @foreach($choiceFields as $field)
        <input type="hidden" name="{{ $field }}" value="{{ $hidden[$field] ?? '' }}" id="request-{{ $field }}" @if(($hidden[$field] ?? '') === '') disabled @endif>
    @endforeach

    <div class="visa-request-grid">
        <section class="card visa-request-wide" aria-labelledby="request-choices-title" id="request-choices" tabindex="-1">
            <div class="card-header"><h2 id="request-choices-title" class="h5 mb-0"><i class="ti tabler-plane" aria-hidden="true"></i> {{ __('visa_request_ui.sections.request') }}</h2></div>
            <div class="card-body">
                {{-- In-place choices: shown by visa-request-choices.js, which then hides the no-JavaScript card above. --}}
                <div class="mb-5" data-visa-request-choices data-options-url="{{ route('staff.visa-requests.options') }}" data-locale="{{ $locale }}" data-messages="{{ json_encode($lookupMessages, JSON_UNESCAPED_UNICODE) }}" hidden>
                    <p class="form-label mb-2" id="choice-mode-label">{{ __('visa_request_ui.choose_mode') }}</p>
                    <div class="btn-group flex-wrap mb-5 visa-request-mode-group" role="group" aria-labelledby="choice-mode-label">
                        @foreach(\App\Visa\VisaRequestInput::MODES as $option)
                            <button type="button" class="btn {{ $option === ($hidden['request_mode'] ?? null) ? 'btn-primary' : 'btn-outline-primary' }}" data-mode="{{ $option }}" aria-pressed="{{ $option === ($hidden['request_mode'] ?? null) ? 'true' : 'false' }}">{{ __('visa_request_ui.modes.'.$option) }}</button>
                        @endforeach
                    </div>
                    <div class="row g-5">
                        @foreach($fields as $kind => $field)
                            <div class="col-md-6" data-combo-cell="{{ $kind }}" @if(in_array($kind, ['type', 'service'], true) && ! in_array($kind, $applies[$hidden['request_mode'] ?? ''] ?? [], true) && ($hidden[$field] ?? '') === '') hidden @endif>
                                @include('visa.requests._combo', ['kind' => $kind, 'field' => $field, 'row' => $chosen[$kind], 'supplierRequired' => true])
                            </div>
                        @endforeach
                    </div>
                </div>
                {{-- Ground transport is an existing catalog service of a country, not a separate request type. --}}
                <p class="form-text mb-5" id="request-transport-help"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_request_ui.transport_help') }}</p>
                @foreach($choiceFields as $field)@include('visa.requests._error', ['field' => $field, 'target' => 'request-choices'])@endforeach
                <div class="row g-5">
                    <div class="col-md-6" data-custom-supplier @if(! $showCustomSupplier) hidden @endif>
                        <label class="form-label" for="request-custom_supplier_name">{{ __('visa_request_ui.fields.custom_supplier_name') }}</label>
                        {{-- Required while no catalog supplier is chosen; VisaRequestCreation enforces the same rule for every new request. --}}
                        <input class="form-control @error('custom_supplier_name') is-invalid @enderror" id="request-custom_supplier_name" name="custom_supplier_name" value="{{ $value('custom_supplier_name') }}" maxlength="120" @if($showCustomSupplier) required @else disabled @endif dir="auto" autocomplete="off" aria-invalid="{{ $invalid('custom_supplier_name') }}" aria-describedby="{{ $describe('custom_supplier_name', true) }}">
                        <p id="request-custom_supplier_name-help" class="form-text">{{ __('visa_request_ui.custom_supplier_help') }}</p>
                        @include('visa.requests._error', ['field' => 'custom_supplier_name'])
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="request-submission_date">{{ __('visa_request_ui.fields.submission_date') }}</label>
                        <input class="form-control @error('submission_date') is-invalid @enderror" id="request-submission_date" name="submission_date" type="date" value="{{ $value('submission_date') }}" required dir="ltr" aria-invalid="{{ $invalid('submission_date') }}" aria-describedby="{{ $describe('submission_date') }}">
                        @include('visa.requests._error', ['field' => 'submission_date'])
                    </div>
                    {{-- Required only while the chosen service requires a route; the save re-checks the flag under lock. --}}
                    @foreach(['transport_from', 'transport_to'] as $field)
                        <div class="col-md-6" data-route-field @if(! $showRoute) hidden @endif>
                            <label class="form-label" for="request-{{ $field }}"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_request_ui.fields.'.$field) }}</label>
                            <input class="form-control @error($field) is-invalid @enderror" id="request-{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" maxlength="120" @if($route) required @endif @if(! $showRoute) disabled @endif dir="auto" autocomplete="off" aria-invalid="{{ $invalid($field) }}" aria-describedby="{{ $describe($field) }}">
                            @include('visa.requests._error', ['field' => $field])
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="request-customer-title">
            <div class="card-header"><h2 id="request-customer-title" class="h5 mb-0"><i class="ti tabler-users" aria-hidden="true"></i> {{ __('visa_request_ui.sections.customer') }}</h2></div>
            <div class="card-body">
                <div class="mb-5">
                    <label class="form-label" for="request-customer_type">{{ __('visa_request_ui.fields.customer_type') }}</label>
                    {!! $select('customer_type', \App\Visa\VisaRequestInput::CUSTOMER_TYPES, 'visa_request_ui.customer_types') !!}
                    @include('visa.requests._error', ['field' => 'customer_type'])
                </div>
                <div class="mb-5">
                    {{-- One name column for both types; without JavaScript the label names both, visa-request-payment.js narrows it. --}}
                    <label class="form-label" for="request-customer_name" data-customer-name-label data-label-any="{{ __('visa_request_ui.customer_name_any') }}" @foreach(\App\Visa\VisaRequestInput::CUSTOMER_TYPES as $option) data-label-{{ str_replace('_', '-', $option) }}="{{ __('visa_request_ui.customer_name_labels.'.$option) }}" @endforeach>{{ __('visa_request_ui.customer_name_any') }}</label>
                    <input class="form-control @error('customer_name') is-invalid @enderror" id="request-customer_name" name="customer_name" value="{{ $value('customer_name') }}" maxlength="200" required dir="auto" autocomplete="off" aria-invalid="{{ $invalid('customer_name') }}" aria-describedby="{{ $describe('customer_name') }}">
                    @include('visa.requests._error', ['field' => 'customer_name'])
                </div>
                <div class="mb-5">
                    <label class="form-label" for="request-phone">{{ __('visa_request_ui.fields.phone') }}</label>
                    <input class="form-control @error('phone') is-invalid @enderror" id="request-phone" name="phone" type="tel" value="{{ $value('phone') }}" maxlength="40" dir="ltr" autocomplete="off" aria-invalid="{{ $invalid('phone') }}" aria-describedby="{{ $describe('phone', true) }}">
                    <p id="request-phone-help" class="form-text">{{ __('visa_request_ui.phone_help') }}</p>
                    @include('visa.requests._error', ['field' => 'phone'])
                </div>
                <div class="mb-0" id="request-travelers" tabindex="-1">
                    <div data-visa-request-travelers data-passport-label="{{ __('visa_request_ui.traveler_passport') }}" hidden>
                        <label class="form-label" for="request-traveler-count">{{ __('visa_request_ui.traveler_count') }}</label>
                        <select class="form-select mb-4" id="request-traveler-count" data-traveler-count>
                            @for($number = 1; $number <= 20; $number++)<option value="{{ $number }}">{{ $number }}</option>@endfor
                        </select>
                        <div class="row g-4" data-traveler-fields></div>
                        <p class="form-text">{{ __('visa_request_ui.traveler_help') }}</p>
                        @include('visa.requests._passport_reader')
                    </div>
                    <div data-passport-native>
                    <label class="form-label" for="request-passport_lines"><i class="ti tabler-e-passport" aria-hidden="true"></i> {{ __('visa_request_ui.fields.passport_lines') }}</label>
                    <textarea class="form-control @error('passport_lines') is-invalid @enderror" id="request-passport_lines" name="passport_lines" rows="5" required dir="ltr" autocomplete="off" spellcheck="false" aria-invalid="{{ $invalid('passport_lines') }}" aria-describedby="{{ $describe('passport_lines', true) }}">{{ $value('passport_lines') }}</textarea>
                    <p id="request-passport_lines-help" class="form-text">{{ __('visa_request_ui.passport_help') }}</p>
                    </div>
                    @include('visa.requests._error', ['field' => 'passport_lines', 'target' => 'request-travelers'])
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="request-payment-title">
            <div class="card-header"><h2 id="request-payment-title" class="h5 mb-0"><i class="ti tabler-chart-bar" aria-hidden="true"></i> {{ __('visa_request_ui.sections.payment') }}</h2></div>
            <div class="card-body">
                <div class="row g-5">
                    <div class="col-sm-6">
                        <label class="form-label" for="request-payment_status">{{ __('visa_request_ui.fields.payment_status') }}</label>
                        {!! $select('payment_status', \App\Visa\VisaRequestInput::PAYMENT_STATUSES, 'visa_request_ui.payment_statuses') !!}
                        @include('visa.requests._error', ['field' => 'payment_status'])
                    </div>
                    {{-- Usable without JavaScript; visa-request-payment.js shows and requires it only for cash. The server enforces the rule. --}}
                    <div class="col-sm-6" data-cash-location>
                        <label class="form-label" for="request-cash_location">{{ __('visa_request_ui.fields.cash_location') }}</label>
                        <select class="form-select @error('cash_location') is-invalid @enderror" id="request-cash_location" name="cash_location" aria-invalid="{{ $invalid('cash_location') }}" aria-describedby="{{ $describe('cash_location', true) }}">
                            <option value="">{{ __('visa_request_ui.choose_option') }}</option>
                            @foreach(\App\Visa\VisaRequestInput::CASH_LOCATIONS as $option)<option value="{{ $option }}" @selected($value('cash_location') === $option)>{{ __('visa_request_ui.cash_locations.'.$option) }}</option>@endforeach
                        </select>
                        <p id="request-cash_location-help" class="form-text">{{ __('visa_request_ui.cash_location_help') }}</p>
                        @include('visa.requests._error', ['field' => 'cash_location'])
                    </div>
                    {{-- S14-B: method, then the channel of a transfer. S19: options are grouped by location with that location's own labels;
                         visa-request-payment.js keeps only the chosen location's options in the native list. Without JavaScript every group
                         stays visible and the server judges the combination. A posted value is reselected in its posted location's group,
                         or in the first group offering it when the location is missing, so a refused value is never silently dropped. --}}
                    @php
                        $cashPlace = fn (callable $offers): ?string => in_array($value('cash_location'), \App\Visa\VisaRequestInput::CASH_LOCATIONS, true) && $offers($value('cash_location'))
                            ? $value('cash_location') : collect(\App\Visa\VisaRequestInput::CASH_LOCATIONS)->first(fn (string $place): bool => $offers($place));
                        $methodPlace = $cashPlace(fn (string $place): bool => isset(\App\Visa\VisaRequestInput::CASH_DETAILS[$place][$value('cash_method')]));
                        $channelPlace = $cashPlace(fn (string $place): bool => in_array($value('cash_channel'), \App\Visa\VisaRequestInput::CASH_DETAILS[$place]['transfer'] ?? [], true));
                    @endphp
                    <div class="col-sm-6" data-cash-method>
                        <label class="form-label" for="request-cash_method">{{ __('visa_request_ui.fields.cash_method') }}</label>
                        <select class="form-select @error('cash_method') is-invalid @enderror" id="request-cash_method" name="cash_method" aria-invalid="{{ $invalid('cash_method') }}" aria-describedby="{{ $describe('cash_method', true) }}">
                            <option value="">{{ __('visa_request_ui.choose_option') }}</option>
                            @foreach(\App\Visa\VisaRequestInput::CASH_DETAILS as $place => $methods)
                                <optgroup label="{{ __('visa_request_ui.cash_locations.'.$place) }}" data-location="{{ $place }}">
                                    @foreach(array_keys($methods) as $option)<option value="{{ $option }}" @selected($methodPlace === $place && $value('cash_method') === $option)>{{ __('visa_request_ui.cash_methods.'.$place.'.'.$option) }}</option>@endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <p id="request-cash_method-help" class="form-text">{{ __('visa_request_ui.cash_method_help') }}</p>
                        @include('visa.requests._error', ['field' => 'cash_method'])
                    </div>
                    <div class="col-sm-6" data-cash-channel>
                        <label class="form-label" for="request-cash_channel">{{ __('visa_request_ui.fields.cash_channel') }}</label>
                        <select class="form-select @error('cash_channel') is-invalid @enderror" id="request-cash_channel" name="cash_channel" aria-invalid="{{ $invalid('cash_channel') }}" aria-describedby="{{ $describe('cash_channel', true) }}">
                            <option value="">{{ __('visa_request_ui.choose_option') }}</option>
                            @foreach(\App\Visa\VisaRequestInput::CASH_DETAILS as $place => $methods)
                                @continue(($methods['transfer'] ?? []) === [])
                                <optgroup label="{{ __('visa_request_ui.cash_locations.'.$place) }}" data-location="{{ $place }}">
                                    @foreach($methods['transfer'] as $option)<option value="{{ $option }}" @selected($channelPlace === $place && $value('cash_channel') === $option)>{{ __('visa_request_ui.cash_channels.'.$option) }}</option>@endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <p id="request-cash_channel-help" class="form-text">{{ __('visa_request_ui.cash_channel_help') }}</p>
                        @include('visa.requests._error', ['field' => 'cash_channel'])
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="request-currency_code">{{ __('visa_request_ui.fields.currency_code') }}</label>
                        <select class="form-select @error('currency_code') is-invalid @enderror" id="request-currency_code" name="currency_code" required dir="ltr" aria-invalid="{{ $invalid('currency_code') }}" aria-describedby="{{ $describe('currency_code') }}">
                            <option value="">{{ __('visa_request_ui.choose_option') }}</option>
                            @foreach(\App\Visa\VisaRequestInput::CURRENCIES as $currency)<option value="{{ $currency }}" @selected($value('currency_code') === $currency)>{{ $currency }}</option>@endforeach
                        </select>
                        @include('visa.requests._error', ['field' => 'currency_code'])
                    </div>
                    <p id="request-amount-help" class="form-text col-12 my-0">{{ __('visa_request_ui.amount_help') }}</p>
                    @foreach(['sale_amount', 'cost_amount'] as $field)
                        <div class="col-sm-6">
                            <label class="form-label" for="request-{{ $field }}">{{ __('visa_request_ui.fields.'.$field) }}</label>
                            <input class="form-control @error($field) is-invalid @enderror" id="request-{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" inputmode="decimal" pattern="(0|[1-9][0-9]{0,14})(\.[0-9]{1,3})?" maxlength="19" required dir="ltr" autocomplete="off" aria-invalid="{{ $invalid($field) }}" aria-describedby="request-amount-help {{ $describe($field) }}">
                            @include('visa.requests._error', ['field' => $field])
                        </div>
                    @endforeach
                    @include('visa.requests._profit')
                </div>
            </div>
        </section>

        <section class="card visa-request-wide" aria-labelledby="request-files-title">
            <div class="card-header"><h2 id="request-files-title" class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.sections.files_notes') }}</h2></div>
            <div class="card-body">
                <div class="row g-5">
                    <div class="col-lg-6">
                        <label class="form-label" for="request-attachments">{{ __('visa_request_ui.fields.attachments') }}</label>
                        <input class="form-control @error('attachments') is-invalid @enderror" id="request-attachments" name="attachments[]" type="file" multiple required accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" aria-invalid="{{ $invalid('attachments') }}" aria-describedby="{{ $describe('attachments', true) }} request-pending-help">
                        <p id="request-attachments-help" class="form-text">{{ __('visa_request_ui.attachments_help') }}</p>
                        <p id="request-pending-help" class="form-text">{{ __('visa_request_ui.pending_help') }}</p>
                        @include('visa.requests._error', ['field' => 'attachments'])
                    </div>
                    <div class="col-lg-6">
                        <label class="form-label" for="request-initial_notes">{{ __('visa_request_ui.fields.initial_notes') }}</label>
                        <textarea class="form-control @error('initial_notes') is-invalid @enderror" id="request-initial_notes" name="initial_notes" rows="5" required dir="auto" aria-invalid="{{ $invalid('initial_notes') }}" aria-describedby="{{ $describe('initial_notes') }}">{{ $value('initial_notes') }}</textarea>
                        @include('visa.requests._error', ['field' => 'initial_notes'])
                    </div>
                </div>
            </div>
        </section>
    </div>

    <div class="card mt-6">
        <div class="card-body">
            @include('visa.requests._error', ['field' => 'form', 'target' => 'request-error-summary'])
            {{-- Real transferred bytes only; 100% means the server is saving, not that files are scanned. --}}
            <div class="visa-request-progress mb-4" data-upload-progress hidden>
                <div class="progress" role="progressbar" aria-labelledby="request-upload-text" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" data-upload-bar>
                    <div class="progress-bar" style="width: 0%"></div>
                </div>
                <p class="small mt-2 mb-0" id="request-upload-text" aria-live="polite" data-upload-text></p>
            </div>
            <div class="visa-request-actions">
                <x-vuexy-submit :label="__('visa_request_ui.submit')" :busy-label="__('visa_request_ui.submitting')" icon="circle-check" />
            </div>
        </div>
    </div>
</form>
<script src="{{ asset('js/visa-request-form.js').'?v='.substr(hash_file('sha256', public_path('js/visa-request-form.js')), 0, 12) }}" defer></script>
<script src="{{ asset('js/visa-request-choices.js').'?v='.substr(hash_file('sha256', public_path('js/visa-request-choices.js')), 0, 12) }}" defer></script>
<script src="{{ asset('js/visa-request-travelers.js').'?v='.substr(hash_file('sha256', public_path('js/visa-request-travelers.js')), 0, 12) }}" defer></script>
{{-- After the traveler fields exist; the reader's heavy libraries load only when a file is chosen. --}}
@if($passportReaderAssets !== null)<script src="{{ asset('js/visa-passport-reader.js').'?v='.substr(hash_file('sha256', public_path('js/visa-passport-reader.js')), 0, 12) }}" defer></script>@endif
<script src="{{ asset('js/visa-request-payment.js').'?v='.substr(hash_file('sha256', public_path('js/visa-request-payment.js')), 0, 12) }}" defer></script>
@endsection
