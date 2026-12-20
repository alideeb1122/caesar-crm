{{-- ARGO-SPACE-2: the original client table (clientTable): name and code, type and market, stage, activity, owner, next follow-up.
     ARGO-CLOSE-20: activity and next follow-up come from the shared partials, as on the cards and the profile. --}}
@php
    $editable = $reach->clients('edit');
@endphp
<div class="table-responsive argo-table">
    <table class="table">
        <thead><tr>@foreach(['client', 'type_market', 'stage', 'activity', 'owner', 'followup', 'actions'] as $head)<th scope="col">{{ __('argo_clients.table_head.'.$head) }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse($list as $client)
                <tr @class(['argo-overdue-row' => ($client->next_due ?? null) !== null && $client->next_due < $today])>
                    <td><a class="fw-bold" href="{{ $space('clients.show', ['client' => $client->id]) }}"><bdi>{{ $client->name }}</bdi></a>
                        <div class="argo-micro"><bdi>{{ $client->agency_code ?: ($client->contact ?: $client->external_id) }}</bdi></div></td>
                    <td><bdi>{{ \App\ArgoWorkspace\ClientFields::label('type', $client->type) }}</bdi>
                        <div class="argo-micro">{{ $client->country ? \App\ArgoWorkspace\ClientFields::label('country', $client->country) : __('argo_clients.no_market') }}</div></td>
                    <td><span class="badge bg-label-secondary"><bdi>{{ \App\ArgoWorkspace\ClientFields::label('stage', $client->stage) }}</bdi></span></td>
                    <td>@include('argo-space.clients._activity')</td>
                    <td><bdi>{{ $client->owner_name ?: __('argo_clients.unassigned') }}</bdi></td>
                    <td>@include('argo-space.clients._next')</td>
                    <td>@if(\App\ArgoWorkspace\Reach::matches($editable, ...\App\ArgoWorkspace\ClientCommands::place($client)))<a href="{{ $space('clients.edit', ['client' => $client->id]) }}">{{ __('argo_clients.edit_short') }}</a>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-body-secondary">{{ __('argo_clients.empty_rows') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
