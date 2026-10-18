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
    $messages = [
        'errorsTitle' => __('visa_request_ui.errors_title'), 'fixErrors' => __('visa_request_ui.fix_errors'), 'uncertain' => __('visa_request_ui.uncertain'),
        'session' => __('visa_request_ui.session_expired'), 'tooLarge' => __('visa_request_ui.too_large'), 'forbidden' => __('visa_request.forbidden'),
        'network' => __('visa_request_ui.network'), 'unexpected' => __('visa_request_ui.unexpected'), 'unavailable' => __('visa_request_ui.unavailable'),
        'progress' => __('visa_request_ui.upload_progress'), 'saving' => __('visa_request_ui.upload_saving'),
        'renewed' => __('visa_request_ui.session_renewed'), 'renewFailed' => __('visa_request_ui.session_renew_failed'),
    ];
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
@include('visa.requests._header', ['heading' => __('visa_request_ui.form_title'), 'help' => __('visa_request_ui.form_help')])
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
                <li>@if($field === 'form'){{ $message }}@else<a href="#{{ in_array($field, $choiceFields, true) ? 'request-choices' : 'request-'.$field }}">{{ __('visa_request_ui.fields.'.$field) }}: {{ $message }}</a>@endif</li>
            @endforeach
        @endforeach
    </ul>
    @if($keyProblem)<p class="mt-2 mb-0">{{ __('visa_request_ui.key_problem') }} <a href="{{ $newUrl }}">{{ __('visa_request_ui.new_request') }}</a></p>@endif
</div>
@if($failed)<div class="alert alert-info" role="status"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.reselect_files') }}</div>@endif
<div class="alert alert-danger" role="alert" tabindex="-1" id="request-form-alert" hidden></div>
<form method="post" enctype="multipart/form-data" action="{{ route('staff.visa-requests.store', ['lang' => $locale]) }}" class="visa-request-form" data-visa-request-form data-account-code="{{ $user->account_code }}" data-session-renew-url="{{ route('staff.visa-requests.create', ['lang' => $locale, 'mode' => 'other', 'stage' => 'form']) }}" data-messages="{{ json_encode($messages, JSON_UNESCAPED_UNICODE) }}">
    @csrf
    <div class="alert alert-warning" data-session-panel hidden>
        <p class="mb-3" data-session-message role="status">{{ __('visa_request_ui.session_expired') }}</p>
        <div class="visa-request-actions" data-session-actions>
            <a class="btn btn-outline-primary" href="{{ route('login', ['lang' => $locale]) }}" target="_blank" rel="noopener">{{ __('visa_request_ui.session_login') }}</a>
            <button type="button" class="btn btn-primary" data-session-renew>{{ __('visa_request_ui.session_renew') }}</button>
        </div>
    </div>
    <input type="hidden" name="idempotency_key" value="{{ $key }}">
    @foreach($hidden as $field => $submitted)<input type="hidden" name="{{ $field }}" value="{{ $submitted }}">@endforeach

    <section class="card mb-6" aria-labelledby="request-choices-title" id="request-choices" tabindex="-1">
        <div class="card-header"><h2 id="request-choices-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_request_ui.sections.choices') }}</h2></div>
        <div class="card-body">
            <dl class="visa-request-choices">
                <div class="visa-request-choice"><dt>{{ __('visa_request_ui.choose_mode') }}</dt><dd>{{ $mode ? __('visa_request_ui.modes.'.$mode) : __('visa_request_ui.not_chosen') }}</dd></div>
                @foreach($fields as $kind => $field)
                    @if($chosen[$kind])
                        <div class="visa-request-choice">
                            <dt>{{ __('visa_request_ui.kinds.'.$kind) }}</dt>
                            <dd>
                                @include('visa.requests._names', ['ar' => $chosen[$kind]->name_ar, 'en' => $chosen[$kind]->name_en])
                                @if($chosen[$kind]->status !== 'active')<p class="text-danger small mb-0"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_request_ui.inactive_choice') }}</p>@endif
                            </dd>
                        </div>
                    @endif
                @endforeach
            </dl>
            @foreach($choiceFields as $field)@include('visa.requests._error', ['field' => $field, 'target' => 'request-choices'])@endforeach
            <p class="form-text" id="request-change-warning">{{ __('visa_request_ui.change_warning') }}</p>
            <a class="btn btn-outline-secondary" href="{{ $changeUrl }}" aria-describedby="request-change-warning"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_request_ui.change_selection') }}</a>
        </div>
    </section>

    <div class="visa-request-grid">
        <section class="card" aria-labelledby="request-customer-title">
            <div class="card-header"><h2 id="request-customer-title" class="h5 mb-0"><i class="ti tabler-user" aria-hidden="true"></i> {{ __('visa_request_ui.sections.customer') }}</h2></div>
            <div class="card-body">
                <div class="mb-5">
                    <label class="form-label" for="request-customer_type">{{ __('visa_request_ui.fields.customer_type') }}</label>
                    {!! $select('customer_type', \App\Visa\VisaRequestInput::CUSTOMER_TYPES, 'visa_request_ui.customer_types') !!}
                    @include('visa.requests._error', ['field' => 'customer_type'])
                </div>
                <div class="mb-5">
                    <label class="form-label" for="request-customer_name">{{ __('visa_request_ui.fields.customer_name') }}</label>
                    <input class="form-control @error('customer_name') is-invalid @enderror" id="request-customer_name" name="customer_name" value="{{ $value('customer_name') }}" maxlength="200" required dir="auto" autocomplete="off" aria-invalid="{{ $invalid('customer_name') }}" aria-describedby="{{ $describe('customer_name') }}">
                    @include('visa.requests._error', ['field' => 'customer_name'])
                </div>
                <div class="mb-0">
                    <label class="form-label" for="request-phone">{{ __('visa_request_ui.fields.phone') }}</label>
                    <input class="form-control @error('phone') is-invalid @enderror" id="request-phone" name="phone" type="tel" value="{{ $value('phone') }}" maxlength="40" dir="ltr" autocomplete="off" aria-invalid="{{ $invalid('phone') }}" aria-describedby="{{ $describe('phone', true) }}">
                    <p id="request-phone-help" class="form-text">{{ __('visa_request_ui.phone_help') }}</p>
                    @include('visa.requests._error', ['field' => 'phone'])
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="request-payment-title">
            <div class="card-header"><h2 id="request-payment-title" class="h5 mb-0"><i class="ti tabler-chart-bar" aria-hidden="true"></i> {{ __('visa_request_ui.sections.payment') }}</h2></div>
            <div class="card-body">
                <div class="mb-5">
                    <label class="form-label" for="request-payment_status">{{ __('visa_request_ui.fields.payment_status') }}</label>
                    {!! $select('payment_status', \App\Visa\VisaRequestInput::PAYMENT_STATUSES, 'visa_request_ui.payment_statuses') !!}
                    @include('visa.requests._error', ['field' => 'payment_status'])
                </div>
                <div class="mb-5">
                    <label class="form-label" for="request-submission_date">{{ __('visa_request_ui.fields.submission_date') }}</label>
                    <input class="form-control @error('submission_date') is-invalid @enderror" id="request-submission_date" name="submission_date" type="date" value="{{ $value('submission_date') }}" required dir="ltr" aria-invalid="{{ $invalid('submission_date') }}" aria-describedby="{{ $describe('submission_date') }}">
                    @include('visa.requests._error', ['field' => 'submission_date'])
                </div>
                <div class="mb-5">
                    <label class="form-label" for="request-currency_code">{{ __('visa_request_ui.fields.currency_code') }}</label>
                    <select class="form-select @error('currency_code') is-invalid @enderror" id="request-currency_code" name="currency_code" required dir="ltr" aria-invalid="{{ $invalid('currency_code') }}" aria-describedby="{{ $describe('currency_code') }}">
                        <option value="">{{ __('visa_request_ui.choose_option') }}</option>
                        @foreach(\App\Visa\VisaRequestInput::CURRENCIES as $currency)<option value="{{ $currency }}" @selected($value('currency_code') === $currency)>{{ $currency }}</option>@endforeach
                    </select>
                    @include('visa.requests._error', ['field' => 'currency_code'])
                </div>
                <p id="request-amount-help" class="form-text mt-0">{{ __('visa_request_ui.amount_help') }}</p>
                @foreach(['sale_amount', 'cost_amount'] as $field)
                    <div class="{{ $field === 'sale_amount' ? 'mb-5' : 'mb-0' }}">
                        <label class="form-label" for="request-{{ $field }}">{{ __('visa_request_ui.fields.'.$field) }}</label>
                        <input class="form-control @error($field) is-invalid @enderror" id="request-{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" inputmode="decimal" pattern="(0|[1-9][0-9]{0,14})(\.[0-9]{1,3})?" maxlength="19" required dir="ltr" autocomplete="off" aria-invalid="{{ $invalid($field) }}" aria-describedby="request-amount-help {{ $describe($field) }}">
                        @include('visa.requests._error', ['field' => $field])
                    </div>
                @endforeach
            </div>
        </section>

        @if($showCustomSupplier || $showRoute)
            <section class="card" aria-labelledby="request-supplier-title">
                <div class="card-header"><h2 id="request-supplier-title" class="h5 mb-0"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_request_ui.sections.supplier_route') }}</h2></div>
                <div class="card-body">
                    @if($showCustomSupplier)
                        <div class="{{ $showRoute ? 'mb-5' : 'mb-0' }}">
                            <label class="form-label" for="request-custom_supplier_name">{{ __('visa_request_ui.fields.custom_supplier_name') }}</label>
                            <input class="form-control @error('custom_supplier_name') is-invalid @enderror" id="request-custom_supplier_name" name="custom_supplier_name" value="{{ $value('custom_supplier_name') }}" maxlength="120" dir="auto" autocomplete="off" aria-invalid="{{ $invalid('custom_supplier_name') }}" aria-describedby="{{ $describe('custom_supplier_name', true) }}">
                            <p id="request-custom_supplier_name-help" class="form-text">{{ __('visa_request_ui.custom_supplier_help') }}</p>
                            @include('visa.requests._error', ['field' => 'custom_supplier_name'])
                        </div>
                    @endif
                    @if($showRoute)
                        {{-- Required only while the live service requires a route; the save re-checks the flag under lock. --}}
                        @foreach(['transport_from', 'transport_to'] as $field)
                            <div class="{{ $field === 'transport_from' ? 'mb-5' : 'mb-0' }}">
                                <label class="form-label" for="request-{{ $field }}">{{ __('visa_request_ui.fields.'.$field) }}</label>
                                <input class="form-control @error($field) is-invalid @enderror" id="request-{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" maxlength="120" @if($route) required @endif dir="auto" autocomplete="off" aria-invalid="{{ $invalid($field) }}" aria-describedby="{{ $describe($field) }}">
                                @include('visa.requests._error', ['field' => $field])
                            </div>
                        @endforeach
                    @endif
                </div>
            </section>
        @endif

        <section class="card" aria-labelledby="request-travelers-title">
            <div class="card-header"><h2 id="request-travelers-title" class="h5 mb-0"><i class="ti tabler-e-passport" aria-hidden="true"></i> {{ __('visa_request_ui.sections.travelers') }}</h2></div>
            <div class="card-body">
                <label class="form-label" for="request-passport_lines">{{ __('visa_request_ui.fields.passport_lines') }}</label>
                <textarea class="form-control @error('passport_lines') is-invalid @enderror" id="request-passport_lines" name="passport_lines" rows="5" required dir="ltr" autocomplete="off" spellcheck="false" aria-invalid="{{ $invalid('passport_lines') }}" aria-describedby="{{ $describe('passport_lines', true) }}">{{ $value('passport_lines') }}</textarea>
                <p id="request-passport_lines-help" class="form-text">{{ __('visa_request_ui.passport_help') }}</p>
                @include('visa.requests._error', ['field' => 'passport_lines'])
            </div>
        </section>

        <section class="card" aria-labelledby="request-notes-title">
            <div class="card-header"><h2 id="request-notes-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_request_ui.sections.notes') }}</h2></div>
            <div class="card-body">
                <label class="form-label" for="request-initial_notes">{{ __('visa_request_ui.fields.initial_notes') }}</label>
                <textarea class="form-control @error('initial_notes') is-invalid @enderror" id="request-initial_notes" name="initial_notes" rows="5" required dir="auto" aria-invalid="{{ $invalid('initial_notes') }}" aria-describedby="{{ $describe('initial_notes') }}">{{ $value('initial_notes') }}</textarea>
                @include('visa.requests._error', ['field' => 'initial_notes'])
            </div>
        </section>

        <section class="card" aria-labelledby="request-files-title">
            <div class="card-header"><h2 id="request-files-title" class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.sections.files') }}</h2></div>
            <div class="card-body">
                <label class="form-label" for="request-attachments">{{ __('visa_request_ui.fields.attachments') }}</label>
                <input class="form-control @error('attachments') is-invalid @enderror" id="request-attachments" name="attachments[]" type="file" multiple required accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" aria-invalid="{{ $invalid('attachments') }}" aria-describedby="{{ $describe('attachments', true) }} request-pending-help">
                <p id="request-attachments-help" class="form-text">{{ __('visa_request_ui.attachments_help') }}</p>
                <p id="request-pending-help" class="form-text">{{ __('visa_request_ui.pending_help') }}</p>
                @include('visa.requests._error', ['field' => 'attachments'])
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
@endsection
