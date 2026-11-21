{{-- One file or version state as text + icon; usable only when 'available', or 'unscanned' under the Staging exception (D-282). --}}
@php
    [$color, $icon] = ['available' => ['success', 'circle-check'], 'unscanned' => ['warning', 'alert-triangle'], 'pending_scan' => ['secondary', 'clock'], 'rejected' => ['danger', 'ban'], 'none' => ['secondary', 'clock']][$state] ?? ['secondary', 'alert-circle'];
@endphp
<span class="badge bg-label-{{ $color }} finance-delivery-badge"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i>{{ __('department_files.states.'.$state) }}</span>
