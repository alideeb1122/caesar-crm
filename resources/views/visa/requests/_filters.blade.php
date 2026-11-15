{{--
    Native GET search and filters of a VisaRequestSearch list. $action is the list URL without a query; only choices from the
    reader's own scope ($options) are offered, and the validated $filters are redrawn. Works without JavaScript: search, view
    and status stay in sight, the rest fold into a native "advanced filters" disclosure that opens by itself while one of them
    is in use or refused. Each narrowing filter in use is listed with a plain link that drops only it (same query otherwise,
    from VisaRequestSearch::context). Page size is among the advanced choices and uses the form's single Apply button.
--}}
@php
    $id = fn (string $field): string => 'requests-filter-'.$field;
    $label = fn (object $row): string => isset($row->unavailable) ? __('visa_workspace.unavailable_choice') : ((($locale === 'ar' ? $row->name_ar : $row->name_en) ?: ($row->name_ar ?: $row->name_en)) ?? '');
    $personName = fn (object $row): string => isset($row->unavailable) ? __('visa_workspace.unavailable_choice') : ((($locale === 'ar' ? $row->display_name_ar : $row->display_name_en) ?: ($row->display_name_ar ?: $row->display_name_en)) ?: __('visa_request_ui.unknown_actor'));
    // S19: search, view, review stage and status are the first-line choices; only these narrowing filters fold away.
    $shown = ['payment', 'from', 'to', 'per_page'];
    if (array_key_exists('employee', $filters) && $options['employees'] !== []) $shown[] = 'employee';
    foreach (['country' => 'countries', 'supplier' => 'suppliers'] as $field => $list) {
        if ($options[$list] !== []) $shown[] = $field;
    }
    $active = array_filter(array_diff($shown, ['per_page']), fn (string $field): bool => ($filters[$field] ?? null) !== null && $filters[$field] !== '');
    $moreOpen = $active !== [] || array_intersect($shown, $invalid) !== [];
    // S14-B: payment kind, or the exact cash location -> method -> channel; currencies stay separate.
    $paymentLabel = function (string $value): string {
        $parts = explode('.', $value);
        if (count($parts) === 1) return __('visa_request_ui.payment_statuses.'.$value);
        if ($parts === ['cash', 'unrecorded']) return __('visa_request_ui.payment_statuses.cash_customer').' — '.__('visa_request_ui.fields.cash_method').': '.__('visa_request_ui.cash_detail_unknown');
        return implode(' — ', array_filter([__('visa_request_ui.cash_locations.'.$parts[0]), __('visa_request_ui.cash_methods.'.$parts[0].'.'.$parts[1]), isset($parts[2]) ? __('visa_request_ui.cash_channels.'.$parts[2]) : null]));
    };
    // S14-C1: the narrowing filters in use, each with its readable value and a link without it (page size and view are kept).
    $context = \App\Visa\VisaRequestSearch::context($filters);
    $chosen = function (string $list, int $value) use ($options, $label, $personName): string {
        foreach ($options[$list] as $row) {
            if ((int) $row->id === $value) return $list === 'employees' ? $personName($row) : $label($row);
        }
        return __('visa_workspace.unavailable_choice');
    };
    $chips = [];
    foreach (array_diff_key($context, ['per_page' => true, 'view' => true]) as $field => $value) {
        $chips[$field] = match ($field) {
            'status' => __('visa_request_ui.statuses.'.$value),
            'stage' => __('visa_workspace.stage_options.'.$value),
            'payment' => $paymentLabel($value),
            'employee' => $chosen('employees', (int) $value),
            'country' => $chosen('countries', (int) $value),
            'supplier' => $chosen('suppliers', (int) $value),
            default => $value,
        };
    }
    $without = fn (string $field): string => $action.'?'.http_build_query(['lang' => $locale] + array_diff_key($context, [$field => true]));
@endphp
<form method="get" action="{{ $action }}" class="visa-request-search mb-3" id="requests-filters" role="search" aria-labelledby="requests-filters-title">
    <h3 id="requests-filters-title" class="visually-hidden">{{ __('visa_workspace.filters_title') }}</h3>
    <input type="hidden" name="lang" value="{{ $locale }}">
    <div class="visa-request-search-main">
        <div class="visa-request-search-wide">
            <label class="form-label" for="{{ $id('q') }}">{{ __('visa_workspace.filter.q') }}</label>
            <div class="input-group input-group-merge">
                <span class="input-group-text" aria-hidden="true"><i class="ti tabler-search"></i></span>
                <input class="form-control @if(in_array('q', $invalid, true)) is-invalid @endif" type="search" id="{{ $id('q') }}" name="q" value="{{ $filters['q'] }}" maxlength="120" autocomplete="off" dir="auto" placeholder="{{ __('visa_workspace.search_placeholder') }}" aria-describedby="requests-filters-help">
            </div>
        </div>
        @if(array_key_exists('view', $filters))
            <div>
                <label class="form-label" for="{{ $id('view') }}">{{ __('visa_workspace.filter.view') }}</label>
                <select class="form-select" id="{{ $id('view') }}" name="view">
                    @foreach(\App\Visa\VisaRequestSearch::VIEWS as $value)<option value="{{ $value }}" @selected($filters['view'] === $value)>{{ __('visa_workspace.views.'.$value) }}</option>@endforeach
                </select>
            </div>
        @endif
        <div>
            <label class="form-label" for="{{ $id('stage') }}">{{ __('visa_workspace.filter.stage') }}</label>
            <select class="form-select" id="{{ $id('stage') }}" name="stage">
                <option value="">{{ __('visa_workspace.any') }}</option>
                @foreach(\App\Visa\VisaRequestSearch::STAGES as $value)<option value="{{ $value }}" @selected($filters['stage'] === $value)>{{ __('visa_workspace.stage_options.'.$value) }}</option>@endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="{{ $id('status') }}">{{ __('visa_workspace.filter.status') }}</label>
            <select class="form-select" id="{{ $id('status') }}" name="status">
                <option value="">{{ __('visa_workspace.any') }}</option>
                @foreach(\App\Visa\VisaRequestSearch::STATUSES as $value)<option value="{{ $value }}" @selected($filters['status'] === $value)>{{ __('visa_request_ui.statuses.'.$value) }}</option>@endforeach
            </select>
        </div>
        <div class="visa-request-search-submit">
            <span class="form-label" aria-hidden="true">&nbsp;</span>
            <div class="visa-request-actions">
                <button class="btn btn-primary" type="submit" data-filter-apply><i class="ti tabler-search" aria-hidden="true"></i>{{ __('visa_workspace.apply') }}</button>
                @if($chips !== [] || $invalid !== [])<a class="btn btn-text-secondary" href="{{ $action }}?lang={{ $locale }}" data-filter-reset>{{ __('visa_workspace.reset') }}</a>@endif
            </div>
        </div>
    </div>
    <p id="requests-filters-help" class="form-text visa-request-search-help mt-2 mb-0">{{ __('visa_workspace.search_help') }}</p>
    <details class="visa-request-search-more" @if($moreOpen) open @endif>
        <summary><i class="ti tabler-adjustments-horizontal" aria-hidden="true"></i><span>{{ __('visa_workspace.advanced_filters') }}</span>
            @if($active !== [])<span class="badge bg-label-primary" data-active-filters="{{ count($active) }}">{{ __('visa_workspace.active_filters', ['count' => count($active)]) }}</span>@endif
            <i class="ti tabler-chevron-down visa-request-search-chevron" aria-hidden="true"></i></summary>
        <div class="visa-request-search-grid">
            <div>
                <label class="form-label" for="{{ $id('per_page') }}">{{ __('visa_request_ui.per_page') }}</label>
                <select class="form-select @if(in_array('per_page', $invalid, true)) is-invalid @endif" id="{{ $id('per_page') }}" name="per_page">
                    @foreach(\App\Visa\EmployeeVisaRequests::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $filters['per_page'])>{{ $size }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="form-label" for="{{ $id('payment') }}">{{ __('visa_workspace.filter.payment') }}</label>
                <select class="form-select @if(in_array('payment', $invalid, true)) is-invalid @endif" id="{{ $id('payment') }}" name="payment">
                    <option value="">{{ __('visa_workspace.any') }}</option>
                    @foreach(\App\Visa\VisaRequestSearch::paymentFilters() as $value)<option value="{{ $value }}" @selected(($filters['payment'] ?? null) === $value)>{{ $paymentLabel($value) }}</option>@endforeach
                </select>
            </div>
            @foreach(['from', 'to'] as $field)
                <div>
                    <label class="form-label" for="{{ $id($field) }}">{{ __('visa_workspace.filter.'.$field) }}</label>
                    <input class="form-control @if(in_array($field, $invalid, true)) is-invalid @endif" type="date" id="{{ $id($field) }}" name="{{ $field }}" value="{{ $filters[$field] }}" dir="ltr">
                </div>
            @endforeach
            @if(in_array('employee', $shown, true))
                <div>
                    <label class="form-label" for="{{ $id('employee') }}">{{ __('visa_workspace.filter.employee') }}</label>
                    <select class="form-select" id="{{ $id('employee') }}" name="employee">
                        <option value="">{{ __('visa_workspace.any') }}</option>
                        @foreach($options['employees'] as $person)<option value="{{ $person->id }}" @selected($filters['employee'] === (int) $person->id)>{{ $personName($person) }}</option>@endforeach
                    </select>
                </div>
            @endif
            @foreach(['country' => 'countries', 'supplier' => 'suppliers'] as $field => $list)
                @if($options[$list] !== [])
                    <div>
                        <label class="form-label" for="{{ $id($field) }}">{{ __('visa_workspace.filter.'.$field) }}</label>
                        <select class="form-select" id="{{ $id($field) }}" name="{{ $field }}">
                            <option value="">{{ __('visa_workspace.any') }}</option>
                            @foreach($options[$list] as $choice)<option value="{{ $choice->id }}" @selected($filters[$field] === (int) $choice->id)>{{ $label($choice) }}</option>@endforeach
                        </select>
                    </div>
                @endif
            @endforeach
        </div>
    </details>
</form>
@if($invalid !== [])
    <div class="alert alert-warning" role="alert">{{ __('visa_workspace.invalid', ['fields' => implode($locale === 'ar' ? '، ' : ', ', array_map(fn (string $field): string => __('visa_workspace.filter.'.$field), $invalid))]) }}</div>
@endif
@if($chips !== [])
    <div class="visa-request-chips mb-3" data-filter-chips>
        <h3 class="visa-request-chips-title" id="requests-chips-title">{{ __('visa_workspace.current_filters') }}</h3>
        <ul class="visa-request-chip-list" aria-labelledby="requests-chips-title">
            @foreach($chips as $field => $value)
                <li><a class="visa-request-chip" href="{{ $without($field) }}" data-filter-chip="{{ $field }}"><span><span class="visa-request-chip-label">{{ __('visa_workspace.filter.'.$field) }}:</span> <bdi dir="{{ in_array($field, ['from', 'to'], true) ? 'ltr' : 'auto' }}">{{ $value }}</bdi></span><i class="ti tabler-x" aria-hidden="true"></i><span class="visually-hidden">— {{ __('visa_workspace.remove_filter') }}</span></a></li>
            @endforeach
        </ul>
    </div>
@endif
<div class="visa-request-results mb-3">
    <p class="text-body-secondary small mb-0" role="status">{{ __('visa_workspace.results', ['total' => $items->total()]) }}</p>
</div>
