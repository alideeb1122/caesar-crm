@extends('owner.layout')
@section('content')
@php($ownerName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar))
<div class="page-heading"><div><p class="text-primary fw-medium mb-2">{{ __('owner_preview.executive') }}</p><h1>{{ __(now('Asia/Damascus')->hour < 12 ? 'ui_reference.morning' : 'ui_reference.evening', ['name' => $ownerName]) }}</h1><p class="text-body-secondary mb-0">{{ __('ui_reference.subtitle') }}</p></div></div>
<p class="alert alert-primary mb-6"><i class="ti tabler-alert-circle me-2" aria-hidden="true"></i>{{ __('ui_reference.source_note') }}</p>
@if (isset($recoveryCodesRemaining) && $recoveryCodesRemaining === 0)
    <p class="alert alert-warning mb-6" data-recovery-codes-setup><i class="ti tabler-list-check me-2" aria-hidden="true"></i>{{ __('password_recovery.codes_setup_notice') }} <a href="{{ route('owner.recovery-codes', ['lang' => $locale]) }}">{{ __('password_recovery.codes_setup_action') }}</a></p>
@endif
<div class="row g-6 mb-6">
    @foreach(['visa' => 'e-passport', 'reservations' => 'plane', 'transport' => 'bus', 'hr' => 'clock'] as $module => $icon)
        <section class="col-12 col-sm-6 col-xl-3"><div class="card h-100"><div class="card-body">
            <span class="avatar bg-label-primary rounded mb-4"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i></span>
            <h2 class="card-title mb-2">{{ __('owner_preview.'.$module) }}</h2>
            <p class="text-body-secondary small mb-4">{{ __('ui_reference.pending') }}</p>
            <p class="h5 mb-0">{{ __('ui_reference.unavailable') }}</p>
        </div></div></section>
    @endforeach
</div>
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
