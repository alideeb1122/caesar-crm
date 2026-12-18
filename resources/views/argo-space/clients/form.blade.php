@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original client form: the 22 fields in their order, then the agency code and manual activity status. Place,
     assignee and account owner are editable only with permission to assign customers; the server decides again. --}}
@php
    $new = $client === null;
    $me = \App\Identity\AccountName::display($workspaceUser->display_name_ar, $workspaceUser->display_name_en, $locale);
    $value = fn (string $column, mixed $default = null): string => (string) old($column, $new ? $default : ($client->{$column} ?? ''));
    $defaults = ['type' => \App\ArgoWorkspace\ClientFields::OPTIONS['type'][0], 'stage' => \App\ArgoWorkspace\ClientFields::OPTIONS['stage'][0],
        'priority' => \App\ArgoWorkspace\ClientFields::OPTIONS['priority'][0], 'registered_on' => \App\ArgoWorkspace\ClientRules::today()];
    $action = $new ? $space('clients.store') : $space('clients.update', ['client' => $client->id]);
    $fields = array_keys(\App\ArgoWorkspace\ClientFields::FIELDS);
    array_splice($fields, array_search('branch_id', $fields, true) + 1, 0, ['team_id']);
@endphp
@section('content')
    <h1 class="h4 mb-3"><bdi>{{ $pageTitle }}</bdi></h1>
    <form class="card card-body" method="post" action="{{ $action }}" data-busy-form>
        @csrf
        @unless($new)<input type="hidden" name="version" value="{{ $client->version }}">@endunless
        <p class="alert alert-info">{{ __('argo_clients.form_notice') }}@unless($assigns) {{ __('argo_clients.assign_notice') }}@endunless</p>
        <div class="argo-form-grid">
            @foreach([...$fields, 'agency_code', 'activity_status'] as $column)
                @php
                    [, $kind, $max] = \App\ArgoWorkspace\ClientFields::FIELDS[$column] ?? [null, $column === 'activity_status' ? 'activity' : ($column === 'team_id' ? 'team' : 'text'), 100];
                    $id = 'argo-'.$column;
                    $current = $value($column, $defaults[$column] ?? null);
                    $locked = !$assigns && in_array($kind, ['branch', 'team', 'staff'], true) || (!$assigns && $column === 'owner_name');
                @endphp
                <div @class(['argo-field', 'argo-field-wide' => $kind === 'textarea']) >
                    <label class="form-label" for="{{ $id }}">{{ __('argo_clients.fields.'.$column) }}@if($column === 'name') *@endif</label>
                    @if($locked && !($new && in_array($kind, ['branch', 'team'], true)))
                        <p class="form-control-plaintext mb-0" id="{{ $id }}"><bdi>{{ match ($kind) {
                            'branch' => $new ? '' : ($client->branch ?? __('argo_clients.unplaced')),
                            'team' => $new ? '' : ($client->team ?? __('argo_clients.whole_branch')),
                            'staff' => $new ? $me : ($client->assignee ?: __('argo_clients.unassigned')),
                            default => $new ? $me : ($client->owner_name ?: $me),
                        } }}</bdi></p>
                    @elseif($kind === 'select')
                        <select class="form-select" id="{{ $id }}" name="{{ $column }}">
                            @unless(in_array($column, ['type', 'stage'], true))<option value="">{{ __('argo_clients.choose') }}</option>@endunless
                            @foreach(array_unique([...\App\ArgoWorkspace\ClientFields::OPTIONS[$column], ...($current !== '' ? [$current] : [])]) as $option)
                                <option value="{{ $option }}" @selected($current === $option)>{{ \App\ArgoWorkspace\ClientFields::label($column, $option) }}</option>
                            @endforeach
                        </select>
                    @elseif($kind === 'branch')
                        <select class="form-select" id="{{ $id }}" name="branch_id" @if(!$reach->owner) required @endif>
                            @if($reach->owner)<option value="">{{ __('argo_clients.unplaced') }}</option>@endif
                            @foreach($places as $place)<option value="{{ $place['id'] }}" @selected($current === (string) $place['id'])>{{ $place['name'] }}</option>@endforeach
                        </select>
                    @elseif($kind === 'team')
                        <select class="form-select" id="{{ $id }}" name="team_id">
                            <option value="">{{ __('argo_clients.whole_branch') }}</option>
                            @foreach($places as $place)
                                @if($place['teams'] !== [])
                                    <optgroup label="{{ $place['name'] }}">@foreach($place['teams'] as $team)<option value="{{ $team['id'] }}" @selected($current === (string) $team['id'])>{{ $team['name'] }}</option>@endforeach</optgroup>
                                @endif
                            @endforeach
                        </select>
                    @elseif($kind === 'staff')
                        <select class="form-select" id="{{ $id }}" name="assigned_user_id">
                            <option value="">{{ __('argo_clients.unassigned') }}</option>
                            @foreach($assignees as $userId => $name)<option value="{{ $userId }}" @selected($current === (string) $userId)>{{ $name }}</option>@endforeach
                            @if(!$new && $client->assigned_user_id !== null && !isset($assignees[$client->assigned_user_id]))<option value="{{ $client->assigned_user_id }}" selected>{{ $client->assignee }}</option>@endif
                        </select>
                    @elseif($kind === 'parent')
                        <select class="form-select" id="{{ $id }}" name="parent_id">
                            <option value="">{{ __('argo_clients.no_parent') }}</option>
                            @foreach($parents as $choice)<option value="{{ $choice['id'] }}" @selected($current === (string) $choice['id'])>{{ $choice['name'] }}</option>@endforeach
                        </select>
                    @elseif($kind === 'activity')
                        <select class="form-select" id="{{ $id }}" name="activity_status">
                            <option value="">{{ __('argo_clients.activity_unset') }}</option>
                            @foreach(\App\ArgoWorkspace\ClientFields::ACTIVITY as $status)<option value="{{ $status }}" @selected($current === $status)>{{ __('argo_clients.activity.'.$status) }}</option>@endforeach
                        </select>
                    @elseif($kind === 'textarea')
                        <textarea class="form-control" id="{{ $id }}" name="{{ $column }}" rows="3" maxlength="{{ $max }}" dir="auto">{{ $current }}</textarea>
                    @else
                        <input class="form-control" id="{{ $id }}" name="{{ $column }}" value="{{ $current }}"
                            type="{{ match ($kind) { 'date' => 'date', 'email' => 'email', 'tel' => 'tel', default => 'text' } }}"
                            @if($max) maxlength="{{ $max }}" @endif @if($column === 'name') required @endif
                            @if(in_array($kind, ['date', 'email', 'tel'], true) || in_array($column, ['external_id', 'agency_code'], true)) dir="ltr" @else dir="auto" @endif>
                    @endif
                    @error($column)<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
            @endforeach
        </div>
        <div class="mt-3 d-flex gap-2">
            <button class="btn btn-primary" type="submit">{{ __('argo_clients.save') }}</button>
            <a class="btn btn-label-secondary" href="{{ $new ? $space('clients') : $space('clients.show', ['client' => $client->id]) }}">{{ __('argo_clients.cancel') }}</a>
        </div>
    </form>
@endsection
