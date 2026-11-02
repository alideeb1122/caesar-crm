@extends('owner.layout')
@section('content')
@php($ownerName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar))
<div class="page-heading"><div><p class="text-primary fw-medium mb-2">{{ __('owner_preview.executive') }}</p><h1>{{ __(now('Asia/Damascus')->hour < 12 ? 'ui_reference.morning' : 'ui_reference.evening', ['name' => $ownerName]) }}</h1><p class="text-body-secondary mb-0">{{ __('ui_reference.subtitle') }}</p></div></div>
<p class="alert alert-primary mb-6"><i class="ti tabler-alert-circle me-2" aria-hidden="true"></i>{{ __('ui_reference.source_note') }}</p>
@if (isset($recoveryCodesRemaining) && $recoveryCodesRemaining === 0)
    <p class="alert alert-warning mb-6" data-recovery-codes-setup><i class="ti tabler-list-check me-2" aria-hidden="true"></i>{{ __('password_recovery.codes_setup_notice') }} <a href="{{ route('owner.recovery-codes', ['lang' => $locale]) }}">{{ __('password_recovery.codes_setup_action') }}</a></p>
@endif
@isset($dashboard)
    @include('dashboards._executive', ['reader' => 'owner', 'action' => route('owner.home'), 'links' => [
        'visa' => route('owner.page', ['page' => 'visa', 'lang' => $locale]), 'tickets' => route('owner.reservation-tickets.index', ['lang' => $locale]),
        'ground' => route('owner.reservation-ground.index', ['lang' => $locale]), 'finance' => $financeDeliveryUrl]])
@endisset
<div class="row g-6">
    <section class="col-12 col-xl-7"><div class="card h-100"><div class="card-header"><h2 class="mb-0">{{ __('owner_preview.operations') }}</h2></div>
        <div class="list-group list-group-flush">
            @foreach(['visa' => 'e-passport', 'reservations' => 'plane', 'transport' => 'bus', 'hr' => 'clock'] as $module => $icon)
                <a class="list-group-item list-group-item-action module-link" href="{{ $workspaceUrls[$module] }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i><span><strong>{{ __('owner_preview.'.$module) }}</strong><small>{{ $module === 'hr' ? __('ui_reference.pending') : __('executive_dashboard.open') }}</small></span><i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i></a>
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
