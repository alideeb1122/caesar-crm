@extends($shellLayout ?? 'staff.layout')
@php
    $catalogTitle = __('visa_admin.title', ['id' => $item->public_id]);
    $hasLinkedErrorSummary = true;
    $base = $item->base ?? [];
    $isTicked = fn (string $field): bool => in_array($field, $change, true);
    // A posted value is redrawn as typed; otherwise the field starts from the current approved value.
    $formValue = fn (string $field): string => array_key_exists($field, $values) ? $values[$field]
        : (is_array($base[$field] ?? null) ? implode("\n", $base[$field]) : (string) ($base[$field] ?? ''));
    $label = fn (string $field): string => match ($field) {
        'status' => __('visa_change_ui.status_field'), 'customer_name' => __('visa_request_ui.customer_name_any'),
        default => __('visa_request_ui.fields.'.($field === 'passports' ? 'passport_lines' : $field)),
    };
    $enums = [
        'status' => [\App\Visa\VisaChangeRequests::STATUSES, 'statuses'], 'request_mode' => [\App\Visa\VisaRequestInput::MODES, 'modes'],
        'payment_status' => [\App\Visa\VisaRequestInput::PAYMENT_STATUSES, 'payment_statuses'], 'cash_location' => [\App\Visa\VisaRequestInput::CASH_LOCATIONS, 'cash_locations'],
        'cash_method' => [\App\Visa\VisaRequestInput::CASH_METHODS, 'cash_method_options'], 'cash_channel' => [\App\Visa\VisaRequestInput::CASH_CHANNELS, 'cash_channel_options'],
        'customer_type' => [\App\Visa\VisaRequestInput::CUSTOMER_TYPES, 'customer_types'], 'currency_code' => [\App\Visa\VisaRequestInput::CURRENCIES, null],
    ];
    $catalog = ['country_id' => 'country', 'visa_type_id' => 'type', 'service_id' => 'service', 'supplier_id' => 'supplier'];
    $lines = ['custom_supplier_name' => 120, 'transport_from' => 120, 'transport_to' => 120, 'customer_name' => 200, 'phone' => 40];
    // Every correctable field appears in exactly one group.
    $groups = [
        __('visa_change_ui.groups.status_notes') => ['status', ...\App\Visa\VisaVersionChange::REFUND, 'initial_notes'],
        __('visa_admin.choices') => ['request_mode', 'country_id', 'visa_type_id', 'service_id', 'supplier_id'],
        __('visa_change_ui.groups.financial') => ['payment_status', 'cash_location', 'cash_method', 'cash_channel', 'currency_code', 'sale_amount', 'cost_amount'],
        __('visa_change_ui.groups.customer') => ['customer_type', 'customer_name', 'phone', 'submission_date'],
        __('visa_change_ui.groups.travelers') => ['passports'],
        __('visa_change_ui.groups.transport') => ['custom_supplier_name', 'transport_from', 'transport_to'],
    ];
    $optionName = fn (object $row): string => ($locale === 'en' ? ($row->name_en ?: $row->name_ar) : ($row->name_ar ?: $row->name_en)) ?? '';
    $countries = collect($item->options['country'] ?? [])->keyBy('id');
    $blocked = match (true) {
        $item->base === null => 'blocked.unsupported',
        ! $item->locked => 'blocked.not_locked',
        $item->review_open => 'blocked.review_active',
        ! in_array($item->finance, ['delivered', 'failed_attention'], true) => 'finance.'.$item->finance,
        ! $item->ready => 'blocked.not_ready',
        default => null,
    };
    $stale = $errors->has('expected_version') || $errors->has('expected_notification_id');
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_admin.title', ['id' => $item->public_id]), 'help' => __('visa_admin.help')])
<div class="visa-request-toolbar mb-6">
    <div class="visa-request-actions">
        <span class="badge bg-label-primary">@include('visa.changes._value', ['field' => 'status', 'value' => $item->status])</span>
        <span class="badge bg-label-secondary">{{ __('visa_admin.version', ['version' => $item->current_version]) }}</span>
    </div>
    <a class="btn btn-text-secondary" href="{{ $back }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __($asOwner ? 'visa_admin.back_owner' : 'visa_admin.back_head') }}</a>
</div>
@if($asOwner)
    <div class="alert alert-warning" role="note"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_admin.owner_notice') }}</div>
@endif
@if($outcome === 'uncertain')
    <div class="alert alert-warning" role="alert" id="admin-outcome" tabindex="-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_admin.uncertain') }}</div>
@endif
@if($errors->isNotEmpty())
    <div class="alert alert-danger visa-request-summary" role="alert" tabindex="-1" id="request-error-summary">
        <h2 class="h6 mb-2">{{ __('visa_change_ui.errors_title') }}</h2>
        <p class="mb-2">{{ __('visa_change_ui.fix_errors') }}</p>
        <ul class="mb-0">
            @foreach($errors->getMessages() as $key => $list)
                @foreach($list as $message)
                    <li>@if($item->open && in_array($key, [...\App\Visa\VisaAdministrativeCorrection::FIELDS, 'reason', 'currency_only_confirmed'], true))<a href="#request-{{ $key }}">@if(in_array($key, \App\Visa\VisaAdministrativeCorrection::FIELDS, true)){{ $label($key) }}: @endif{{ $message }}</a>@else{{ $message }}@endif</li>
                @endforeach
            @endforeach
        </ul>
        @if($stale)<p class="mt-2 mb-0">{{ __('visa_change_ui.stale_help') }} <a href="{{ $reload }}">{{ __('visa_change_ui.reload') }}</a></p>@endif
    </div>
@endif

<section class="card mb-6" aria-labelledby="admin-eligibility-title">
    <div class="card-header"><h2 id="admin-eligibility-title" class="h5 mb-0"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('visa_admin.eligibility_title') }}</h2></div>
    <div class="card-body">
        <dl class="visa-request-choices mb-4">
            <div class="visa-request-choice"><dt>{{ __('visa_admin.current_version') }}</dt><dd>{{ $item->current_version }}</dd></div>
            <div class="visa-request-choice"><dt>{{ __('visa_admin.department') }}</dt><dd>@include('visa.requests._names', ['ar' => $item->department_name_ar, 'en' => $item->department_name_en])</dd></div>
            <div class="visa-request-choice"><dt>{{ __('visa_admin.creator') }}</dt><dd>@include('visa.requests._names', ['ar' => \App\Identity\AccountName::honorific($item->creator_name_ar, $locale), 'en' => $item->creator_name_en])</dd></div>
            <div class="visa-request-choice"><dt>{{ __('visa_admin.lock') }}</dt><dd>{{ __($item->locked ? 'visa_admin.locked' : 'visa_admin.unlocked') }}</dd></div>
            <div class="visa-request-choice"><dt>{{ __('visa_admin.review') }}</dt><dd>{{ __($item->review_open ? 'visa_admin.review_open' : 'visa_admin.review_none') }}</dd></div>
            <div class="visa-request-choice"><dt>{{ __('visa_admin.finance_title') }}</dt><dd>{{ $item->notice === null ? __('visa_admin.notice_none') : __('visa_admin.notice', ['id' => $item->notice->id, 'status' => __('visa_admin.notice_statuses.'.$item->notice->status)]) }}</dd></div>
            <div class="visa-request-choice"><dt>{{ __('visa_admin.files_state') }}</dt><dd>{{ __($item->ready ? 'visa_admin.files_ready' : 'visa_admin.files_not_ready') }}</dd></div>
        </dl>
        @if($blocked !== null)
            <div class="alert alert-warning mb-0" role="status" id="admin-blocked"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_admin.'.$blocked) }}</div>
        @else
            <div class="alert alert-info mb-0" role="status">{{ __($item->finance === 'failed_attention' ? 'visa_admin.allowed_failed' : 'visa_admin.allowed_delivered') }}</div>
        @endif
    </div>
</section>

<section class="card mb-6" aria-labelledby="admin-files-title">
    <div class="card-header"><h2 id="admin-files-title" class="h5 mb-1"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_admin.files_title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_admin.files_limit') }}</p></div>
    <div class="card-body">
        @if($item->files === [])
            <p class="mb-0" role="status">{{ __('visa_change_ui.files_empty') }}</p>
        @else
            @include('visa.requests._file_items', ['files' => $item->files, 'publicId' => $item->public_id, 'keep' => null])
        @endif
    </div>
</section>

@if($item->open)
    <form method="post" action="{{ $action }}" class="visa-request-form" data-busy-form data-visa-refund-form data-current-status="{{ $item->status }}">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ $key }}">
        <input type="hidden" name="expected_version" value="{{ $expected_version }}">
        <input type="hidden" name="expected_notification_id" value="{{ $expected_notification_id }}">
        <section class="card mb-6" aria-labelledby="admin-form-title">
            <div class="card-header"><h2 id="admin-form-title" class="h5 mb-1"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_admin.form_title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_admin.form_help') }}</p></div>
            <div class="card-body">
                @include('visa.requests._error', ['field' => 'values', 'target' => 'admin-form-title'])
                @foreach($groups as $legend => $members)
                    <fieldset class="visa-change-group mb-5">
                        <legend class="h6 mb-3">{{ $legend }}</legend>
                        @if(in_array('country_id', $members, true))<p class="form-text mb-3">{{ __('visa_admin.choices_help') }}</p>@endif
                        <div class="row g-5">
                            @foreach($members as $field)
                            <div class="{{ in_array($field, ['initial_notes', 'passports'], true) ? 'col-12' : 'col-md-6' }}" @if(in_array($field, \App\Visa\VisaVersionChange::REFUND, true)) data-visa-refund-field @endif>
                                    <div class="form-check mb-1">
                                        <input class="form-check-input" type="checkbox" name="change[]" value="{{ $field }}" id="change-{{ $field }}" @checked($isTicked($field))>
                                        <label class="form-check-label fw-medium" for="change-{{ $field }}">{{ __('visa_admin.correct_field', ['field' => $label($field)]) }}</label>
                                    </div>
                                    <p class="small text-body-secondary mb-2"><span class="fw-medium">{{ __('visa_admin.current_value') }}:</span> @include('visa.changes._value', ['field' => $field, 'value' => $base[$field] ?? null, 'names' => $item->base_names[$field] ?? null])</p>
                                    <label class="visually-hidden" for="request-{{ $field }}">{{ __('visa_admin.new_value', ['field' => $label($field)]) }}</label>
                                    @php($described = 'aria-invalid="'.($errors->has($field) ? 'true' : 'false').'" aria-describedby="request-'.$field.'-error"')
                                    @if(isset($catalog[$field]))
                                        <select class="form-select @error($field) is-invalid @enderror" id="request-{{ $field }}" name="values[{{ $field }}]" {!! $described !!}>
                                            <option value="">{{ __('visa_admin.not_chosen') }}</option>
                                            @foreach($item->options[$catalog[$field]] as $row)
                                                <option value="{{ $row->id }}" @selected($formValue($field) === (string) $row->id)>{{ $optionName($row) }}@if(isset($row->country_id) && $countries->has($row->country_id)) — {{ $optionName($countries[$row->country_id]) }}@endif @if($row->status !== 'active')({{ __('visa_admin.inactive_kept') }})@endif</option>
                                            @endforeach
                                        </select>
                                    @elseif(isset($enums[$field]))
                                        @php([$options, $labels] = $enums[$field])
                                        <select class="form-select @error($field) is-invalid @enderror" id="request-{{ $field }}" name="values[{{ $field }}]" @if($labels === null) dir="ltr" @endif {!! $described !!}>
                                            <option value="">{{ __('visa_request_ui.choose_option') }}</option>
                                            @foreach($options as $option)<option value="{{ $option }}" @selected($formValue($field) === $option)>{{ $labels === null ? $option : __('visa_request_ui.'.$labels.'.'.$option) }}</option>@endforeach
                                            @if($formValue($field) !== '' && ! in_array($formValue($field), $options, true))<option value="{{ $formValue($field) }}" selected>{{ $formValue($field) }} ({{ __('visa_request_ui.legacy_value') }})</option>@endif
                                        </select>
                                    @elseif($field === 'submission_date')
                                        <input class="form-control @error($field) is-invalid @enderror" id="request-{{ $field }}" name="values[{{ $field }}]" type="date" value="{{ $formValue($field) }}" dir="ltr" {!! $described !!}>
                                    @elseif(in_array($field, ['sale_amount', 'cost_amount', ...\App\Visa\VisaVersionChange::REFUND], true))
                                        <input class="form-control @error($field) is-invalid @enderror" id="request-{{ $field }}" name="values[{{ $field }}]" value="{{ $formValue($field) }}" inputmode="decimal" maxlength="19" dir="ltr" autocomplete="off" {!! $described !!}>
                                        @if(in_array($field, \App\Visa\VisaVersionChange::REFUND, true))<p class="form-text mb-0">{{ __('visa_change_ui.refund_help') }}</p>@endif
                                    @elseif(in_array($field, ['initial_notes', 'passports'], true))
                                        <textarea class="form-control @error($field) is-invalid @enderror" id="request-{{ $field }}" name="values[{{ $field }}]" rows="4" dir="{{ $field === 'passports' ? 'ltr' : 'auto' }}" autocomplete="off" @if($field === 'passports') spellcheck="false" @endif {!! $described !!}>{{ $formValue($field) }}</textarea>
                                        @if($field === 'passports')<p class="form-text mb-0">{{ __('visa_request_ui.passport_help') }}</p>@endif
                                    @else
                                        <input class="form-control @error($field) is-invalid @enderror" id="request-{{ $field }}" name="values[{{ $field }}]" value="{{ $formValue($field) }}" maxlength="{{ $lines[$field] ?? 200 }}" @if($field === 'phone') type="tel" dir="ltr" @else dir="auto" @endif autocomplete="off" {!! $described !!}>
                                    @endif
                                    @include('visa.requests._error', ['field' => $field])
                                </div>
                            @endforeach
                        </div>
                        @if(in_array('currency_code', $members, true))
                            <p class="form-text mt-3 mb-0">{{ __('visa_change_ui.profit_help') }}</p>
                            <div class="form-check mt-3">
                                <input class="form-check-input @error('currency_only_confirmed') is-invalid @enderror" type="checkbox" name="currency_only_confirmed" value="1" id="request-currency_only_confirmed" @checked($currency_only_confirmed) aria-describedby="request-currency_only_confirmed-help request-currency_only_confirmed-error">
                                <label class="form-check-label" for="request-currency_only_confirmed">{{ __('visa_change_ui.currency_only') }}</label>
                                <p id="request-currency_only_confirmed-help" class="form-text mb-0">{{ __('visa_change_ui.currency_help') }}</p>
                                @include('visa.requests._error', ['field' => 'currency_only_confirmed'])
                            </div>
                        @endif
                    </fieldset>
                @endforeach
                <div class="mt-5">
                    <label class="form-label" for="request-reason">{{ __('visa_admin.reason') }}</label>
                    <textarea class="form-control @error('reason') is-invalid @enderror" id="request-reason" name="reason" rows="3" dir="auto" required maxlength="{{ \App\Visa\VisaAdministrativeCorrection::REASON_CHARS }}" aria-invalid="{{ $errors->has('reason') ? 'true' : 'false' }}" aria-describedby="request-reason-help request-reason-error">{{ $reason }}</textarea>
                    <p id="request-reason-help" class="form-text mb-0">{{ __('visa_admin.reason_help', ['max' => \App\Visa\VisaAdministrativeCorrection::REASON_CHARS]) }}</p>
                    @include('visa.requests._error', ['field' => 'reason'])
                </div>
            </div>
        </section>
        <div class="card">
            <div class="card-body">
                <div class="visa-request-actions">
                    <x-vuexy-submit :label="__('visa_admin.submit')" :busy-label="__('visa_admin.working')" icon="device-floppy" />
                </div>
            </div>
        </div>
    </form>
    <script src="{{ asset('js/visa-refund-fields.js').'?v='.substr(hash_file('sha256', public_path('js/visa-refund-fields.js')), 0, 12) }}" defer></script>
@endif
@endsection
