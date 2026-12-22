@extends('staff.layout')
@php
    $catalogTitle = __('visa_catalog.kinds.'.$kind).' | '.__('visa_catalog.catalog_title');
    $picker = $listKind !== $kind;
    $filtered = isset($filters['search']) || isset($filters['status']);
    $value = fn (string $field, mixed $default = null) => old($field, $draft[$field] ?? $default);
    $parentInactive = $country !== null && $country->status !== 'active';
    $context = ['kind' => $kind, 'lang' => $locale, ...($country ? ['country_id' => $country->id] : [])];
@endphp
@section('content')
@include('visa.catalog._header', ['heading' => __('visa_catalog.catalog_title'), 'help' => __('visa_catalog.catalog_help')])
<div class="visa-catalog-grid">
    <section class="card visa-catalog-list" aria-labelledby="catalog-list-title">
        <div class="card-header">
            <h2 id="catalog-list-title" class="mb-1">{{ $picker ? __('visa_catalog.choose_country') : __('visa_catalog.kinds.'.$kind) }}</h2>
            @if($picker)<p class="mb-0 text-body-secondary">{{ __('visa_catalog.choose_country_help') }}</p>@endif
            @if($country)
                <div class="visa-catalog-parent mt-3">
                    <span class="text-body-secondary small">{{ __('visa_catalog.selected_country') }}</span>
                    <div>@include('visa.catalog._names', ['row' => $country])</div>
                    @include('visa.catalog._status', ['status' => $country->status])
                    <a class="btn btn-sm btn-text-primary" href="{{ route('staff.visa-catalog.index', ['kind' => $kind, 'lang' => $locale]) }}">{{ __('visa_catalog.change_country') }}</a>
                </div>
                @if($parentInactive)<p class="alert alert-warning mt-3 mb-0"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_catalog.country_inactive_help') }}</p>@endif
            @endif
        </div>
        <div class="card-body">
            {{-- GET forms drop the action query, so the non-secret locale and selected country travel as fields. --}}
            <form method="get" action="{{ route('staff.visa-catalog.index', ['kind' => $kind]) }}" class="visa-catalog-filters" role="search" aria-label="{{ __('visa_catalog.filters') }}">
                <input type="hidden" name="lang" value="{{ $locale }}">
                @if($country)<input type="hidden" name="country_id" value="{{ $country->id }}">@endif
                <div>
                    <label class="form-label" for="catalog-search">{{ __('visa_catalog.search') }}</label>
                    <input class="form-control" type="search" id="catalog-search" name="search" maxlength="120" value="{{ $filters['search'] ?? '' }}" autocomplete="off">
                </div>
                <div>
                    <label class="form-label" for="catalog-status">{{ __('visa_catalog.status') }}</label>
                    <select class="form-select" id="catalog-status" name="status">
                        <option value="">{{ __('visa_catalog.any_status') }}</option>
                        @foreach(['active', 'inactive'] as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? null) === $status)>{{ __('visa_catalog.statuses.'.$status) }}</option>@endforeach
                    </select>
                </div>
                <div class="visa-catalog-filter-actions">
                    <button class="btn btn-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('visa_catalog.apply') }}</button>
                    @if($filtered)<a class="btn btn-text-secondary" href="{{ route('staff.visa-catalog.index', $context) }}">{{ __('visa_catalog.clear') }}</a>@endif
                </div>
            </form>
            @if($items->isEmpty())
                <x-motion-scene :name="$filtered ? 'search' : 'empty'" />
                <p class="visa-catalog-empty mb-0" role="status">{{ __($filtered ? 'visa_catalog.empty_filtered' : 'visa_catalog.empty') }}</p>
            @else
                <div class="visa-catalog-table-wrap">
                    <table class="table visa-catalog-table">
                        <caption class="visually-hidden">{{ $picker ? __('visa_catalog.choose_country') : __('visa_catalog.kinds.'.$kind) }}</caption>
                        <thead><tr>
                            <th scope="col">{{ __('visa_catalog.name') }}</th>
                            <th scope="col">{{ __('visa_catalog.display_order') }}</th>
                            <th scope="col">{{ __('visa_catalog.status') }}</th>
                            @if($listKind === 'service')<th scope="col">{{ __('visa_catalog.requires_transport_route') }}</th>@endif
                            <th scope="col">{{ __('visa_catalog.actions') }}</th>
                        </tr></thead>
                        <tbody class="table-border-bottom-0">
                        @foreach($items as $row)
                            <tr>
                                <td data-label="{{ __('visa_catalog.name') }}">@include('visa.catalog._names', ['row' => $row])</td>
                                <td data-label="{{ __('visa_catalog.display_order') }}"><span dir="ltr">{{ $row->display_order }}</span></td>
                                <td data-label="{{ __('visa_catalog.status') }}">@include('visa.catalog._status', ['status' => $row->status])</td>
                                @if($listKind === 'service')<td data-label="{{ __('visa_catalog.requires_transport_route') }}">{{ __('visa_catalog.route_values.'.((int) $row->requires_transport_route === 1 ? '1' : '0')) }}</td>@endif
                                <td data-label="{{ __('visa_catalog.actions') }}">
                                    <div class="visa-catalog-actions">
                                        @if($picker)
                                            <a class="btn btn-sm btn-primary" href="{{ route('staff.visa-catalog.index', ['kind' => $kind, 'country_id' => $row->id, 'lang' => $locale]) }}">{{ __('visa_catalog.select_country') }}<span class="visually-hidden">: {{ $row->name_ar }}</span></a>
                                        @else
                                            <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-catalog.edit', ['kind' => $kind, 'id' => $row->id, 'lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __('visa_catalog.edit') }}<span class="visually-hidden">: {{ $row->name_ar }}</span></a>
                                            <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-catalog.activity', ['kind' => $kind, 'id' => $row->id, 'lang' => $locale]) }}"><i class="ti tabler-history" aria-hidden="true"></i>{{ __('visa_catalog.history') }}<span class="visually-hidden">: {{ $row->name_ar }}</span></a>
                                            @if($kind === 'country')
                                                @foreach(['type' => 'show_types', 'service' => 'show_services'] as $child => $label)
                                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-catalog.index', ['kind' => $child, 'country_id' => $row->id, 'lang' => $locale]) }}"><i class="ti tabler-{{ $child === 'type' ? 'e-passport' : 'list-check' }}" aria-hidden="true"></i>{{ __('visa_catalog.'.$label) }}<span class="visually-hidden">: {{ $row->name_ar }}</span></a>
                                                @endforeach
                                            @endif
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @include('visa.catalog._pagination', ['paginator' => $items])
        </div>
    </section>
    <section class="card visa-catalog-form" aria-labelledby="catalog-create-title">
        <div class="card-header"><h2 id="catalog-create-title" class="mb-0"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('visa_catalog.add.'.$kind) }}</h2></div>
        <div class="card-body">
            @if($similar !== null)
                <div class="alert {{ $similar === [] ? 'alert-success' : 'alert-warning' }} visa-catalog-similar" role="status" id="catalog-similar" tabindex="-1">
                    <h3 class="h6 mb-1"><i class="ti tabler-{{ $similar === [] ? 'circle-check' : 'alert-circle' }}" aria-hidden="true"></i> {{ __('visa_catalog.similar_title') }}</h3>
                    <p class="mb-2">{{ __($similar === [] ? 'visa_catalog.similar_none' : 'visa_catalog.similar_help') }}</p>
                    @if($similar !== [])
                        <ul class="list-unstyled mb-0">
                            @foreach($similar as $row)
                                <li class="visa-catalog-similar-row">
                                    <div>@include('visa.catalog._names', ['row' => $row])</div>
                                    @include('visa.catalog._status', ['status' => $row->status])
                                    <a href="{{ route('staff.visa-catalog.edit', ['kind' => $kind, 'id' => $row->id, 'lang' => $locale]) }}">{{ __('visa_catalog.edit') }}<span class="visually-hidden">: {{ $row->name_ar }}</span></a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
            @if($picker)
                <p class="mb-0">{{ __('visa_catalog.choose_country_help') }}</p>
            @else
                <form method="post" data-busy-form action="{{ route('staff.visa-catalog.store', ['kind' => $kind, 'lang' => $locale]) }}" aria-describedby="catalog-create-help">
                    @csrf
                    <p id="catalog-create-help" class="form-text mt-0 mb-4">{{ __('visa_catalog.create_help') }}</p>
                    @if($country)
                        {{-- The parent is the country selected from the list, so no option is ever silently truncated. --}}
                        <div class="mb-5">
                            <label class="form-label" for="create-country_id">{{ __('visa_catalog.country_id') }}</label>
                            <select class="form-select @error('country_id') is-invalid @enderror" id="create-country_id" name="country_id" required aria-invalid="{{ $errors->has('country_id') ? 'true' : 'false' }}" aria-describedby="create-country_id-help{{ $errors->has('country_id') ? ' create-country_id-error' : '' }}">
                                <option value="{{ $country->id }}" selected>{{ $country->name_ar }}{{ $country->name_en ? ' — '.$country->name_en : '' }}</option>
                            </select>
                            <p id="create-country_id-help" class="form-text">{{ __('visa_catalog.country_fixed_help') }}</p>
                            @error('country_id')<p id="create-country_id-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    @include('visa.catalog._fields', ['prefix' => 'create'])
                    <div class="visa-catalog-form-actions">
                        <x-vuexy-submit :label="__('visa_catalog.save')" :busy-label="__('visa_catalog.working')" icon="device-floppy" />
                        <button class="btn btn-outline-secondary" type="submit" formnovalidate formaction="{{ route('staff.visa-catalog.check', $context) }}"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('visa_catalog.check') }}</button>
                    </div>
                </form>
            @endif
        </div>
    </section>
</div>
@endsection
