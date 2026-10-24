{{--
    Native GET search and filters of a VisaRequestSearch list. $action is the list URL without a query; only choices from the
    reader's own scope ($options) are offered, and the validated $filters are redrawn. Works without JavaScript.
--}}
@php
    $id = fn (string $field): string => 'requests-filter-'.$field;
    $label = fn (object $row): string => isset($row->unavailable) ? __('visa_workspace.unavailable_choice') : ((($locale === 'ar' ? $row->name_ar : $row->name_en) ?: ($row->name_ar ?: $row->name_en)) ?? '');
@endphp
<form method="get" action="{{ $action }}" class="visa-request-search mb-4" role="search" aria-labelledby="requests-filters-title">
    <h3 id="requests-filters-title" class="h6 mb-1">{{ __('visa_workspace.filters_title') }}</h3>
    <p id="requests-filters-help" class="text-body-secondary small mb-3">{{ __('visa_workspace.search_help') }}</p>
    <input type="hidden" name="lang" value="{{ $locale }}">
    <div class="visa-request-search-grid">
        <div class="visa-request-search-wide">
            <label class="form-label" for="{{ $id('q') }}">{{ __('visa_workspace.filter.q') }}</label>
            <input class="form-control @if(in_array('q', $invalid, true)) is-invalid @endif" type="search" id="{{ $id('q') }}" name="q" value="{{ $filters['q'] }}" maxlength="120" autocomplete="off" dir="auto" aria-describedby="requests-filters-help">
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
        @foreach(['from', 'to'] as $field)
            <div>
                <label class="form-label" for="{{ $id($field) }}">{{ __('visa_workspace.filter.'.$field) }}</label>
                <input class="form-control @if(in_array($field, $invalid, true)) is-invalid @endif" type="date" id="{{ $id($field) }}" name="{{ $field }}" value="{{ $filters[$field] }}" dir="ltr">
            </div>
        @endforeach
        @if(array_key_exists('employee', $filters) && $options['employees'] !== [])
            <div>
                <label class="form-label" for="{{ $id('employee') }}">{{ __('visa_workspace.filter.employee') }}</label>
                <select class="form-select" id="{{ $id('employee') }}" name="employee">
                    <option value="">{{ __('visa_workspace.any') }}</option>
                    @foreach($options['employees'] as $person)<option value="{{ $person->id }}" @selected($filters['employee'] === (int) $person->id)>{{ isset($person->unavailable) ? __('visa_workspace.unavailable_choice') : ((($locale === 'ar' ? $person->display_name_ar : $person->display_name_en) ?: ($person->display_name_ar ?: $person->display_name_en)) ?: __('visa_request_ui.unknown_actor')) }}</option>@endforeach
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
        <div>
            <label class="form-label" for="{{ $id('per_page') }}">{{ __('visa_request_ui.per_page') }}</label>
            <select class="form-select @if(in_array('per_page', $invalid, true)) is-invalid @endif" id="{{ $id('per_page') }}" name="per_page">
                @foreach(\App\Visa\EmployeeVisaRequests::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $filters['per_page'])>{{ $size }}</option>@endforeach
            </select>
        </div>
    </div>
    <div class="visa-request-actions mt-3">
        <button class="btn btn-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('visa_workspace.apply') }}</button>
        <a class="btn btn-outline-secondary" href="{{ $action }}?lang={{ $locale }}">{{ __('visa_workspace.reset') }}</a>
    </div>
</form>
@if($invalid !== [])
    <div class="alert alert-warning" role="alert">{{ __('visa_workspace.invalid', ['fields' => implode($locale === 'ar' ? '، ' : ', ', array_map(fn (string $field): string => __('visa_workspace.filter.'.$field), $invalid))]) }}</div>
@endif
<p class="text-body-secondary small mb-3" role="status">{{ __('visa_workspace.results', ['total' => $items->total()]) }}</p>
