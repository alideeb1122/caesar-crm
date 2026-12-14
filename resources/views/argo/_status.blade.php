{{-- One ticket status; colours stay within the theme (no orange: that is the overdue mark only). --}}
<span class="badge bg-label-{{ match ($status) { 'closed' => 'secondary', 'under_review' => 'info', default => 'primary' } }}" data-argo-status="{{ $status }}">{{ __('argo.statuses.'.$status) }}</span>
