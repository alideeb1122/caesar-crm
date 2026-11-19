{{-- One file or version scan state as text + icon; usable only when 'available'. --}}
@php
    [$color, $icon] = ['available' => ['success', 'circle-check'], 'pending_scan' => ['secondary', 'clock'], 'rejected' => ['danger', 'ban'], 'none' => ['secondary', 'clock']][$state] ?? ['secondary', 'alert-circle'];
@endphp
<span class="badge bg-label-{{ $color }} finance-delivery-badge"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i>{{ __('department_files.states.'.$state) }}</span>
