@extends('staff.layout')
@php
    $catalogTitle = __('visa_catalog.edit_title', ['name' => $item->name_ar]).' | '.__('visa_catalog.catalog_title');
    $value = fn (string $field, mixed $default = null) => old($field, $item->{$field} ?? null);
    $parentInactive = $country !== null && $country->status !== 'active';
    $listUrl = route('staff.visa-catalog.index', ['kind' => $kind, 'lang' => $locale, ...($country ? ['country_id' => $country->id] : [])]);
@endphp
@section('content')
@include('visa.catalog._header', ['heading' => __('visa_catalog.edit_title', ['name' => $item->name_ar]), 'help' => __('visa_catalog.kinds.'.$kind)])
<div class="visa-catalog-grid">
    <section class="card visa-catalog-form" aria-labelledby="catalog-edit-title">
        <div class="card-header">
            <h2 id="catalog-edit-title" class="mb-1"><i class="ti tabler-settings" aria-hidden="true"></i> {{ __('visa_catalog.edit') }}</h2>
            <div class="visa-catalog-parent">@include('visa.catalog._names', ['row' => $item]) @include('visa.catalog._status', ['status' => $item->status])</div>
        </div>
        <div class="card-body">
            @if($country)
                <div class="mb-5">
                    <p class="form-label mb-1">{{ __('visa_catalog.country_id') }}</p>
                    <div class="visa-catalog-parent">@include('visa.catalog._names', ['row' => $country]) @include('visa.catalog._status', ['status' => $country->status])</div>
                    <p class="form-text">{{ __('visa_catalog.country_fixed_help') }}</p>
                </div>
            @endif
            <form method="post" data-busy-form action="{{ route('staff.visa-catalog.update', ['kind' => $kind, 'id' => $item->id, 'lang' => $locale]) }}">
                @csrf
                @include('visa.catalog._fields', ['prefix' => 'edit'])
                <div class="visa-catalog-form-actions">
                    <x-vuexy-submit :label="__('visa_catalog.save')" :busy-label="__('visa_catalog.working')" icon="device-floppy" />
                </div>
            </form>
        </div>
    </section>
    <aside class="card" aria-label="{{ __('visa_catalog.actions') }}">
        <div class="card-body visa-catalog-actions">
            <a class="btn btn-outline-primary" href="{{ route('staff.visa-catalog.activity', ['kind' => $kind, 'id' => $item->id, 'lang' => $locale]) }}"><i class="ti tabler-history" aria-hidden="true"></i>{{ __('visa_catalog.history') }}</a>
            <a class="btn btn-text-secondary" href="{{ $listUrl }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_catalog.back') }}</a>
        </div>
    </aside>
</div>
@endsection
