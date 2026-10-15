@extends('owner.layout')
@section('content')
@php($ownerName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar))
<div class="page-heading"><div><p class="text-primary fw-medium mb-2">{{ __('owner_preview.executive') }}</p><h1>{{ __(now('Asia/Damascus')->hour < 12 ? 'ui_reference.morning' : 'ui_reference.evening', ['name' => $ownerName]) }}</h1><p class="text-body-secondary mb-0">{{ __('ui_reference.subtitle') }}</p></div></div>
<section class="card mb-6"><div class="card-body">
    <div class="d-flex align-items-center gap-3 mb-3"><span class="avatar bg-label-primary rounded"><i class="ti tabler-chart-bar" aria-hidden="true"></i></span><h2 class="mb-0">{{ __('owner_preview.company_activity') }}</h2></div>
    <p>{{ __('ui_reference.source_note') }}</p><p class="text-body-secondary mb-0">{{ __('ui_reference.pending') }}</p>
</div></section>
<div class="row g-6">
    <section class="col-12 col-xl-7"><div class="card h-100"><div class="card-header"><h2 class="mb-0">{{ __('owner_preview.operations') }}</h2></div>
        <div class="list-group list-group-flush">
            @foreach(['visa' => 'e-passport', 'reservations' => 'plane', 'transport' => 'bus', 'hr' => 'clock'] as $module => $icon)
                <a class="list-group-item list-group-item-action module-link" href="{{ $workspaceUrls[$module] }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i><span><strong>{{ __('owner_preview.'.$module) }}</strong><small>{{ __('ui_reference.pending') }}</small></span><i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i></a>
            @endforeach
        </div>
    </div></section>
    <section class="col-12 col-xl-5"><div class="card h-100"><div class="card-header"><h2 class="mb-0">{{ __('ui_reference.administration') }}</h2></div>
        <div class="list-group list-group-flush">
            @foreach([[$departmentsUrl, 'sitemap', __('owner_departments.title')], [$workspaceUrls['employees'], 'users', __('owner_accounts.title')], [$sessionsUrl, 'devices', __('owner.sessions')], [$workspaceUrls['notifications'], 'bell', __('owner_preview.notifications')]] as [$url, $icon, $label])
                <a class="list-group-item list-group-item-action module-link" href="{{ $url }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i><span>{{ $label }}</span><i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i></a>
            @endforeach
        </div>
    </div></section>
</div>
@endsection
