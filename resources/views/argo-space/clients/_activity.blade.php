{{-- ARGO-CLOSE-20: the shown activity and its source (issue history or manual status), and a future issue date needing review. --}}
@php
    $segment = \App\ArgoWorkspace\ClientRules::segment($client, $today);
    $active = \App\ArgoWorkspace\ClientRules::active($client, $today);
@endphp
<span @class(['badge', 'bg-label-success' => $active, 'bg-label-danger' => !$active && $segment === 'dormant', 'bg-label-secondary' => !$active && $segment !== 'dormant'])>{{ __('argo_clients.activity_labels.'.\App\ArgoWorkspace\ClientRules::activityLabel($client, $today)) }}</span>
@if($segment === 'invalid')<span class="badge bg-label-warning">{{ __('argo_clients.activity_filters.invalid') }}</span>@endif
