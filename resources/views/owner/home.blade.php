@extends('owner.layout')
@section('content')
{{-- A ready summary reads in the approved overview composition; invalid, unavailable and summary-less homes keep their own heading. --}}
@php
    $ownerName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar);
    $greeting = __(now('Asia/Damascus')->hour < 12 ? 'ui_reference.morning' : 'ui_reference.evening', ['name' => $ownerName]);
    $overview = isset($dashboard) && $dashboard['state'] === 'ready';
@endphp
@if (isset($recoveryCodesRemaining) && $recoveryCodesRemaining === 0)
    <p class="alert alert-warning mb-6" data-recovery-codes-setup><i class="ti tabler-list-check me-2" aria-hidden="true"></i>{{ __('password_recovery.codes_setup_notice') }} <a href="{{ route('owner.recovery-codes', ['lang' => $locale]) }}">{{ __('password_recovery.codes_setup_action') }}</a></p>
@endif
@unless($overview)
<div class="page-heading owner-home-heading"><div><p class="text-primary fw-medium mb-1">{{ __('owner_preview.executive') }}</p><h1>{{ $greeting }}</h1><p class="text-body-secondary mb-0 owner-home-subtitle">{{ __('ui_reference.subtitle') }}</p></div></div>
@endunless
@unless(isset($dashboard))
    {{-- Only a home without a summary: the summary words its own ready, invalid and unavailable states. --}}
    <p class="alert alert-primary small d-flex align-items-start gap-2 py-2 mb-6"><i class="ti tabler-alert-circle" aria-hidden="true"></i><span>{{ __('ui_reference.source_note') }}</span></p>
@endunless
@isset($dashboard)
    @php
        $dashboardLinks = [
            'visa' => route('owner.page', ['page' => 'visa', 'lang' => $locale]), 'tickets' => route('owner.reservation-tickets.index', ['lang' => $locale]),
            'ground' => route('owner.reservation-ground.index', ['lang' => $locale]), 'finance' => $financeDeliveryUrl,
            'attendance' => route('owner.attendance.index', ['lang' => $locale])];
    @endphp
    @if($overview)
        @include('owner.partials.interactive-overview', ['action' => route('owner.home'), 'links' => $dashboardLinks])
        {{-- The original exact module figures, amounts and counting notes, folded once below the composition. --}}
        <details class="card owner-overview-details" id="owner-overview-details" data-owner-details>
            <summary class="card-header"><i class="ti tabler-table" aria-hidden="true"></i><span>{{ __('owner_overview.details_title') }}</span></summary>
            <div class="card-body">
                @include('dashboards._executive', ['reader' => 'owner', 'action' => route('owner.home'), 'links' => $dashboardLinks, 'detailsOnly' => true])
            </div>
        </details>
    @else
        @include('dashboards._executive', ['reader' => 'owner', 'action' => route('owner.home'), 'links' => $dashboardLinks])
    @endif
@endisset
@if(isset($panels) && ! $overview)
    {{-- The panels read their own sources, so an invalid or unavailable summary never hides them; a ready summary places them itself. --}}
    <link rel="stylesheet" href="{{ asset('css/owner-overview.css').'?v='.substr(hash_file('sha256', public_path('css/owner-overview.css')), 0, 12) }}">
    <div class="owner-overview">@include('owner.partials.overview-panels')</div>
@endif
@endsection
