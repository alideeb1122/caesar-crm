@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original stage board (pipeline): one column per stage, custom stages included; moving a card changes only the stage. --}}
@section('content')
    <div class="page-heading d-flex justify-content-between align-items-center gap-3 mb-3">
        <div><h1 class="h4 mb-1">{{ __('argo_clients.pipeline_title') }}</h1><p class="text-body-secondary mb-0">{{ __('argo_clients.pipeline_sub') }}</p></div>
        <span class="badge bg-label-primary">{{ __('argo_clients.accounts', ['count' => count($clients)]) }}</span>
    </div>
    <div class="argo-board">
        @foreach($stages as $index => $stage)
            @php
                $column = array_values(array_filter($clients, fn (object $client): bool => $client->stage === $stage));
            @endphp
            <section class="card argo-board-column" aria-labelledby="argo-stage-{{ $index }}">
                <h2 class="h6" id="argo-stage-{{ $index }}"><span dir="ltr">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</span> <bdi>{{ \App\ArgoWorkspace\ClientFields::label('stage', $stage) }}</bdi> <span class="badge bg-label-secondary">{{ count($column) }}</span></h2>
                @forelse($column as $client)
                    <article class="argo-lead">
                        <h3 class="h6 mb-1"><a href="{{ $space('clients.show', ['client' => $client->id]) }}"><bdi>{{ $client->name }}</bdi></a></h3>
                        <p class="mb-1"><bdi>{{ \App\ArgoWorkspace\ClientFields::label('type', $client->type) }}</bdi> · {{ $client->country ? \App\ArgoWorkspace\ClientFields::label('country', $client->country) : __('argo_clients.unspecified') }}</p>
                        <p class="mb-1"><bdi>{{ $client->owner_name ?: __('argo_clients.unassigned') }}</bdi></p>
                        <p class="mb-1">{{ __('argo_clients.fields.agency_code') }}: <bdi dir="ltr">{{ $client->agency_code ?: '—' }}</bdi></p>
                        <small>{{ __('argo_clients.fields.followup_on') }}: @include('argo-space.clients._next')</small>
                        @if($canEdit($client))
                            <form data-busy-form class="argo-move" method="post" action="{{ $space('clients.change', ['client' => $client->id]) }}">
                                @csrf<input type="hidden" name="field" value="stage"><input type="hidden" name="from" value="pipeline"><input type="hidden" name="version" value="{{ $client->version }}">
                                <label class="visually-hidden" for="argo-move-{{ $client->id }}">{{ __('argo_clients.stage_of', ['name' => $client->name]) }}</label>
                                <select class="form-select form-select-sm" id="argo-move-{{ $client->id }}" name="value">
                                    @foreach($stages as $option)<option value="{{ $option }}" @selected($option === $stage)>{{ \App\ArgoWorkspace\ClientFields::label('stage', $option) }}</option>@endforeach
                                </select>
                                <button class="btn btn-sm btn-label-primary" type="submit">{{ __('argo_clients.move') }}</button>
                            </form>
                        @endif
                    </article>
                @empty
                    <p class="argo-micro mb-0">{{ __('argo_clients.pipeline_empty') }}</p>
                @endforelse
            </section>
        @endforeach
    </div>
    <p class="alert alert-info mt-3 mb-0">{{ __('argo_clients.pipeline_note') }}</p>
@endsection
