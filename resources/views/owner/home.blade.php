@extends('owner.layout')
@section('content')
@php($ownerName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar))
<div class="page-heading owner-home-heading"><div><p class="text-primary fw-medium mb-1">{{ __('owner_preview.executive') }}</p><h1>{{ __(now('Asia/Damascus')->hour < 12 ? 'ui_reference.morning' : 'ui_reference.evening', ['name' => $ownerName]) }}</h1><p class="text-body-secondary mb-0 owner-home-subtitle">{{ __('ui_reference.subtitle') }}</p></div></div>
@unless(isset($dashboard))
    {{-- Only a home without a summary: the summary words its own ready, invalid and unavailable states. --}}
    <p class="alert alert-primary small d-flex align-items-start gap-2 py-2 mb-6"><i class="ti tabler-alert-circle" aria-hidden="true"></i><span>{{ __('ui_reference.source_note') }}</span></p>
@endunless
@if (isset($recoveryCodesRemaining) && $recoveryCodesRemaining === 0)
    <p class="alert alert-warning mb-6" data-recovery-codes-setup><i class="ti tabler-list-check me-2" aria-hidden="true"></i>{{ __('password_recovery.codes_setup_notice') }} <a href="{{ route('owner.recovery-codes', ['lang' => $locale]) }}">{{ __('password_recovery.codes_setup_action') }}</a></p>
@endif
@isset($dashboard)
    @include('dashboards._executive', ['reader' => 'owner', 'action' => route('owner.home'), 'links' => [
        'visa' => route('owner.page', ['page' => 'visa', 'lang' => $locale]), 'tickets' => route('owner.reservation-tickets.index', ['lang' => $locale]),
        'ground' => route('owner.reservation-ground.index', ['lang' => $locale]), 'finance' => $financeDeliveryUrl,
        'attendance' => route('owner.attendance.index', ['lang' => $locale])]])
@endisset
{{-- The same places as the menu, folded by default so they never push the summary down on a phone. --}}
<details class="card owner-home-shortcuts">
    <summary class="card-header"><i class="ti tabler-list-check" aria-hidden="true"></i><span>{{ __('owner_ui.shortcuts') }}</span></summary>
    <div class="card-body owner-home-shortcut-groups">
        <section aria-labelledby="owner-home-operations"><h2 id="owner-home-operations" class="h6">{{ __('owner_preview.operations') }}</h2>
            <ul class="list-unstyled owner-home-shortcut-list">
                @foreach(['visa' => 'e-passport', 'reservations' => 'plane', 'transport' => 'bus', 'hr' => 'clock'] as $module => $icon)
                    <li><a class="module-link" href="{{ $workspaceUrls[$module] }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i><span><strong>{{ __('owner_preview.'.$module) }}</strong><small>{{ $module === 'hr' ? __('ui_reference.pending') : __('executive_dashboard.open') }}</small></span><i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i></a></li>
                @endforeach
            </ul>
        </section>
        <section aria-labelledby="owner-home-administration"><h2 id="owner-home-administration" class="h6">{{ __('ui_reference.administration') }}</h2>
            <ul class="list-unstyled owner-home-shortcut-list">
                @foreach([[$departmentsUrl, 'sitemap', __('owner_departments.title')], [$workspaceUrls['employees'], 'users', __('owner_accounts.title')], [$sessionsUrl, 'devices', __('owner.sessions')], [$workspaceUrls['notifications'], 'bell', __('owner_preview.notifications')]] as [$url, $icon, $label])
                    <li><a class="module-link" href="{{ $url }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i><span>{{ $label }}</span><i class="ti tabler-chevron-left direction-arrow" aria-hidden="true"></i></a></li>
                @endforeach
            </ul>
        </section>
    </div>
</details>
@endsection
