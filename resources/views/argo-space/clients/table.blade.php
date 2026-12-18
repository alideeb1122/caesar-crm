{{-- ARGO-SPACE-2: the original client table (clientTable): name and code, type and market, stage, activity, owner, next follow-up. --}}
@php
    $editable = $reach->clients('edit');
@endphp
<div class="table-responsive argo-table">
    <table class="table">
        <thead><tr>@foreach(['client', 'type_market', 'stage', 'activity', 'owner', 'followup', 'actions'] as $head)<th scope="col">{{ __('argo_clients.table_head.'.$head) }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse($list as $client)
                @php
                    $segment = \App\ArgoWorkspace\ClientRules::segment($client, $today);
                    $active = \App\ArgoWorkspace\ClientRules::active($client, $today);
                @endphp
                <tr>
                    <td><a class="fw-bold" href="{{ $space('clients.show', ['client' => $client->id]) }}"><bdi>{{ $client->name }}</bdi></a>
                        <div class="argo-micro"><bdi>{{ $client->agency_code ?: ($client->contact ?: $client->external_id) }}</bdi></div></td>
                    <td><bdi>{{ \App\ArgoWorkspace\ClientFields::label('type', $client->type) }}</bdi>
                        <div class="argo-micro">{{ $client->country ? \App\ArgoWorkspace\ClientFields::label('country', $client->country) : __('argo_clients.no_market') }}</div></td>
                    <td><span class="badge bg-label-secondary"><bdi>{{ \App\ArgoWorkspace\ClientFields::label('stage', $client->stage) }}</bdi></span></td>
                    <td><span @class(['badge', 'bg-label-success' => $active, 'bg-label-danger' => !$active && $segment === 'dormant', 'bg-label-secondary' => !$active && $segment !== 'dormant'])>{{ __('argo_clients.activity_filters.'.$segment) }}</span></td>
                    <td><bdi>{{ $client->owner_name ?: __('argo_clients.unassigned') }}</bdi></td>
                    <td><span dir="ltr">{{ $client->followup_on ?: __('argo_clients.no_followup') }}</span>
                        @if($client->followup_on && $client->followup_on < $today)<div class="argo-micro text-warning">{{ __('argo_clients.late') }}</div>@endif</td>
                    <td>@if(\App\ArgoWorkspace\Reach::matches($editable, ...\App\ArgoWorkspace\ClientCommands::place($client)))<a href="{{ $space('clients.edit', ['client' => $client->id]) }}">{{ __('argo_clients.edit_short') }}</a>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-body-secondary">{{ __('argo_clients.empty_rows') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
