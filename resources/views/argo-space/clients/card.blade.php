{{-- ARGO-SPACE-2: the original client card (clientCard): identity, agency code, stage and activity, owner, follow-up. --}}
@php
    $active = \App\ArgoWorkspace\ClientRules::active($client, $today);
    $words = preg_split('/\s+/u', trim($client->name)) ?: [];
    $monogram = implode('', array_map(fn (string $word): string => mb_substr($word, 0, 1), array_slice($words, 0, 2)));
@endphp
<article class="card argo-client-card">
    <a class="argo-client-identity" href="{{ $space('clients.show', ['client' => $client->id]) }}" aria-label="{{ __('argo_clients.open_named', ['name' => $client->name]) }}">
        <span class="argo-monogram" aria-hidden="true">{{ $monogram }}</span>
        <span><strong><bdi>{{ $client->name }}</bdi></strong><small><bdi>{{ \App\ArgoWorkspace\ClientFields::label('type', $client->type) }}</bdi> · {{ $client->country ? \App\ArgoWorkspace\ClientFields::label('country', $client->country) : __('argo_clients.unspecified') }}</small></span>
    </a>
    <div class="argo-micro" dir="ltr">Agency Code: {{ $client->agency_code ?: '—' }}</div>
    <div class="argo-client-status">
        <span class="badge bg-label-secondary"><bdi>{{ \App\ArgoWorkspace\ClientFields::label('stage', $client->stage) }}</bdi></span>
        <span @class(['badge', 'bg-label-success' => $active, 'bg-label-secondary' => !$active])>{{ __('argo_clients.activity.'.\App\ArgoWorkspace\ClientRules::activityLabel($client, $today)) }}</span>
    </div>
    <div class="argo-client-meta">
        <span><i class="ti tabler-user" aria-hidden="true"></i><bdi>{{ $client->owner_name ?: __('argo_clients.unassigned') }}</bdi></span>
        <span><i class="ti tabler-calendar" aria-hidden="true"></i><span dir="ltr">{{ $client->followup_on ?: __('argo_clients.no_date') }}</span></span>
    </div>
    <div class="argo-client-bottom">
        <a href="{{ $space('clients.show', ['client' => $client->id]) }}">{{ __('argo_clients.profile') }}</a>
        @if($canEdit)<a href="{{ $space('clients.edit', ['client' => $client->id]) }}">{{ __('argo_clients.edit_short') }}</a>@endif
    </div>
</article>
