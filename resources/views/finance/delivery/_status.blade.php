{{-- One delivery state as text + icon + semantic colour; $help adds the plain explanation below the badge. --}}
@php
    $styles = [
        'waiting_files' => ['secondary', 'clock'], 'verifying_files' => ['secondary', 'clock'], 'files_held' => ['danger', 'alert-circle'], 'queued' => ['secondary', 'clock'], 'processing' => ['info', 'mail'], 'retry_wait' => ['warning', 'history'],
        'partial' => ['warning', 'list-check'], 'delivered' => ['success', 'circle-check'], 'failed_attention' => ['danger', 'alert-circle'],
        'unknown' => ['warning', 'alert-circle'], 'superseded_by_correction' => ['secondary', 'x'], 'superseded' => ['secondary', 'x'],
    ];
    [$color, $icon] = $styles[$state] ?? ['secondary', 'alert-circle'];
@endphp
<span class="badge bg-label-{{ $color }} finance-delivery-badge"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i>{{ __('finance_delivery.statuses.'.$state) }}</span>
@if($help ?? false)<span class="d-block small text-body-secondary mt-1">{{ __('finance_delivery.status_help.'.$state) }}</span>@endif
