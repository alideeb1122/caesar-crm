@php
    $mode = $state['mode'];
    $rows = ['visa' => ['country' => true, 'type' => true, 'supplier' => false], 'service' => ['country' => true, 'service' => true, 'supplier' => false],
        'other' => ['country' => false, 'supplier' => false]][$mode] ?? [];
    $fields = \App\Http\Controllers\VisaRequestController::IDS;
    // Changing the country clears the type/service chosen under the previous one.
    $choose = fn (string $kind, ?int $id): array => [$fields[$kind] => $id, 'picker' => null, 'q' => null, 'page' => null]
        + ($kind === 'country' ? ['visa_type_id' => null, 'service_id' => null] : []);
@endphp
{{--
    Without JavaScript the catalog choices are made here by plain GET links and a GET search, outside the POST form so
    forms never nest. The request script hides this card and uses the in-place controls instead.
--}}
<section class="card mb-6" aria-labelledby="fallback-title" data-choices-fallback>
    <div class="card-header">
        <h2 id="fallback-title" class="h5 mb-1"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_request_ui.selection_title') }}</h2>
        <p class="mb-0 text-warning-emphasis small" id="fallback-warning"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_request_ui.fallback_warning') }}</p>
    </div>
    <div class="card-body">
        <h3 class="h6" id="mode-title">{{ __('visa_request_ui.choose_mode') }}</h3>
        <ul class="nav nav-pills flex-wrap gap-2 mb-2 visa-request-modes" aria-labelledby="mode-title">
            @foreach(\App\Visa\VisaRequestInput::MODES as $option)
                <li class="nav-item"><a class="nav-link {{ $option === $mode ? 'active' : '' }}" href="{{ $link(['mode' => $option, 'picker' => null, 'q' => null, 'page' => null]) }}" @if($option === $mode) aria-current="true" @endif aria-describedby="fallback-warning">{{ __('visa_request_ui.modes.'.$option) }}</a></li>
            @endforeach
        </ul>
        @if($mode)<p class="form-text mt-0 mb-5">{{ __('visa_request_ui.mode_help.'.$mode) }}</p>@endif
        @if($rows !== [])
            <dl class="visa-request-choices">
                @foreach($rows as $kind => $required)
                    @php($row = $chosen[$kind])
                    <div class="visa-request-choice">
                        {{-- The supplier is required for a new request, either here or as the other supplier name on the form. --}}
                        <dt>{{ __('visa_request_ui.kinds.'.$kind) }} <span class="badge {{ $required || $kind === 'supplier' ? 'bg-label-primary' : 'bg-label-secondary' }}">{{ __($kind === 'supplier' ? 'visa_request_ui.supplier_or_other' : ($required ? 'visa_request_ui.required' : 'visa_request_ui.optional')) }}</span></dt>
                        <dd>
                            @if($row)
                                @include('visa.requests._names', ['ar' => $row->name_ar, 'en' => $row->name_en])
                                @if($kind === 'service' && (int) $row->requires_transport_route === 1)<span class="d-block small"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_request_ui.route_required') }}</span>@endif
                                @if($row->status !== 'active')<p class="text-danger small mb-0" role="status"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_request_ui.inactive_choice') }}</p>@endif
                            @else
                                <span class="text-body-secondary">{{ __('visa_request_ui.not_chosen') }}</span>
                            @endif
                            <div class="visa-request-actions">
                                @if(in_array($kind, ['type', 'service'], true) && $chosen['country'] === null)
                                    <span class="small text-body-secondary">{{ __('visa_request_ui.choose_country_first') }}</span>
                                @else
                                    <a class="btn btn-sm btn-outline-primary" href="{{ $link(['picker' => $kind, 'q' => null, 'page' => null]) }}" aria-describedby="fallback-warning">{{ __($row ? 'visa_request_ui.change' : 'visa_request_ui.choose') }}<span class="visually-hidden">: {{ __('visa_request_ui.kinds.'.$kind) }}</span></a>
                                    @if($row)<a class="btn btn-sm btn-text-secondary" href="{{ $link($choose($kind, null)) }}" aria-describedby="fallback-warning">{{ __('visa_request_ui.remove') }}<span class="visually-hidden">: {{ __('visa_request_ui.kinds.'.$kind) }}</span></a>@endif
                                @endif
                            </div>
                        </dd>
                    </div>
                @endforeach
            </dl>
        @endif
        @if($options !== null)
            <div class="visa-request-picker" aria-labelledby="picker-title" role="region">
                <h3 id="picker-title" class="h6 mb-1">{{ __('visa_request_ui.picker_title', ['kind' => __('visa_request_ui.kinds.'.$state['picker'])]) }}</h3>
                <p class="text-body-secondary small">{{ __('visa_request_ui.picker_help') }}</p>
                {{-- GET forms drop the action query, so the selection travels as non-personal hidden fields. --}}
                <form method="get" action="{{ route('staff.visa-requests.create') }}" class="visa-request-filters" role="search" aria-label="{{ __('visa_request_ui.search') }}">
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <input type="hidden" name="mode" value="{{ $mode }}">
                    @foreach($fields as $kind => $field)@if($state['ids'][$kind] !== null)<input type="hidden" name="{{ $field }}" value="{{ $state['ids'][$kind] }}">@endif @endforeach
                    <input type="hidden" name="picker" value="{{ $state['picker'] }}">
                    <div>
                        <label class="form-label" for="picker-search">{{ __('visa_request_ui.search') }}</label>
                        <input class="form-control @if($searchError) is-invalid @endif" type="search" id="picker-search" name="q" maxlength="120" value="{{ $state['q'] ?? '' }}" autocomplete="off"
                            aria-invalid="{{ $searchError ? 'true' : 'false' }}" @if($searchError) aria-describedby="picker-search-error" @endif>
                        @if($searchError)<p id="picker-search-error" class="invalid-feedback d-block">{{ $searchError }}</p>@endif
                    </div>
                    <div class="visa-request-actions">
                        <button class="btn btn-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('visa_request_ui.search_apply') }}</button>
                        @if(($state['q'] ?? '') !== '')<a class="btn btn-text-secondary" href="{{ $link(['q' => null, 'page' => null]) }}">{{ __('visa_request_ui.clear') }}</a>@endif
                        <a class="btn btn-text-secondary" href="{{ $link(['picker' => null, 'q' => null, 'page' => null]) }}">{{ __('visa_request_ui.cancel_choice') }}</a>
                    </div>
                </form>
                @if($options->isEmpty())
                    <p class="visa-request-empty mb-0" role="status">{{ __(($state['q'] ?? '') !== '' && ! $searchError ? 'visa_request_ui.picker_empty_search' : 'visa_request_ui.picker_empty') }}</p>
                @else
                    <ul class="list-unstyled mb-0 visa-request-options">
                        @foreach($options as $option)
                            <li class="visa-request-option">
                                <div>
                                    @include('visa.requests._names', ['ar' => $option->name_ar, 'en' => $option->name_en])
                                    @if($state['picker'] === 'service' && (int) $option->requires_transport_route === 1)<span class="d-block small"><i class="ti tabler-bus" aria-hidden="true"></i> {{ __('visa_request_ui.route_required') }}</span>@endif
                                </div>
                                <a class="btn btn-sm btn-primary" href="{{ $link($choose($state['picker'], (int) $option->id)) }}" @if($state['ids'][$state['picker']] === (int) $option->id) aria-current="true" @endif>{{ __('visa_request_ui.select') }}<span class="visually-hidden">: {{ $option->name_ar }}</span></a>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @include('visa.requests._pagination', ['paginator' => $options])
            </div>
        @endif
    </div>
</section>
