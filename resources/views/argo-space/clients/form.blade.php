@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original client form: the 22 fields, the agency code and manual activity status. Place, assignee and
     account owner are editable only with permission to assign customers; the server decides again.
     ARGO-CLOSE-20: the fields are grouped (identity, responsibility, contact, dates, more) with a short hint beside a field.
     The team list follows the branch (argo-space.js), "whole branch" only where it is granted, a sole team preselected. A new
     client's follow-up date creates its first task, so it is offered only with task permission; an edit shows the next task. --}}
@php
    $new = $client === null;
    $me = \App\Identity\AccountName::display($workspaceUser->display_name_ar, $workspaceUser->display_name_en, $locale);
    $value = fn (string $column, mixed $default = null): string => (string) old($column, $new ? $default : ($client->{$column} ?? ''));
    $defaults = ['type' => \App\ArgoWorkspace\ClientFields::OPTIONS['type'][0], 'stage' => \App\ArgoWorkspace\ClientFields::OPTIONS['stage'][0],
        'priority' => \App\ArgoWorkspace\ClientFields::OPTIONS['priority'][0], 'registered_on' => $today];
    // Staff always place a client: the first (often the only) granted branch is the default; the Owner may leave it unplaced.
    $defaults['branch_id'] = !$reach->owner && $places !== [] ? (string) $places[0]['id'] : '';
    $branchNow = $value('branch_id', $defaults['branch_id']);
    $placeNow = collect($places)->firstWhere('id', (int) $branchNow);
    $wholeNow = $reach->owner || $placeNow === null || $placeNow['whole'];
    $defaults['team_id'] = $placeNow !== null && !$wholeNow && count($placeNow['teams']) === 1 ? (string) $placeNow['teams'][0]['id'] : '';
    $action = $new ? $space('clients.store') : $space('clients.update', ['client' => $client->id]);
    $sections = [
        'identity' => ['name', 'external_id', 'agency_code', 'type', 'stage', 'country', 'city'],
        'responsibility' => ['branch_id', 'team_id', 'owner_name', 'assigned_user_id', 'source', 'parent_id'],
        'contact' => ['contact', 'phone', 'email', 'priority'],
        'dates' => ['registered_on', 'contracted_on', 'first_issue_on', 'last_issue_on', 'followup_on'],
        'more' => ['activity_status', 'reason', 'notes'],
    ];
    $hints = __('argo_clients.hints');
@endphp
@section('content')
    <h1 class="h4 mb-3"><bdi>{{ $pageTitle }}</bdi></h1>
    <form class="card card-body argo-client-form" method="post" action="{{ $action }}" data-busy-form>
        @csrf
        @unless($new)<input type="hidden" name="version" value="{{ $client->version }}">@endunless
        @foreach($sections as $section => $columns)
            <fieldset class="argo-form-section">
                <legend class="h6">{{ __('argo_clients.sections.'.$section) }}</legend>
                @if($section === 'responsibility' && !$assigns)<p class="form-text mt-0">{{ __('argo_clients.assign_notice') }}</p>@endif
                <div class="argo-form-grid">
                    @foreach($columns as $column)
                        @php
                            [, $kind, $max] = \App\ArgoWorkspace\ClientFields::FIELDS[$column] ?? [null, $column === 'activity_status' ? 'activity' : ($column === 'team_id' ? 'team' : 'text'), 100];
                            $id = 'argo-'.$column;
                            $current = $value($column, $defaults[$column] ?? null);
                            $locked = !$assigns && (in_array($kind, ['branch', 'team', 'staff'], true) || $column === 'owner_name');
                            $plain = $locked && !($new && in_array($kind, ['branch', 'team'], true));
                            $hint = match (true) {
                                $column === 'followup_on' && !$new => __('argo_clients.next_followup'),
                                $plain && $column === 'team_id' => null,
                                default => $hints[$column] ?? null,
                            };
                            $described = trim(($hint ? $id.'-hint ' : '').($errors->has($column) ? $id.'-error' : ''));
                            $aria = $described === '' ? '' : 'aria-describedby="'.$described.'"'.($errors->has($column) ? ' aria-invalid="true"' : '');
                        @endphp
                        @continue($column === 'followup_on' && $new && !$tasks)
                        <div @class(['argo-field', 'argo-field-wide' => $kind === 'textarea'])>
                            <label class="form-label" for="{{ $id }}">{{ __('argo_clients.fields.'.$column) }}@if($column === 'name') *@endif</label>
                            @if($column === 'followup_on' && !$new)
                                <p class="form-control-plaintext mb-0" id="{{ $id }}" {!! $aria !!}>@include('argo-space.clients._next')</p>
                            @elseif($plain)
                                <p class="form-control-plaintext mb-0" id="{{ $id }}"><bdi>{{ match ($kind) {
                                    'branch' => $new ? '' : ($client->branch ?? __('argo_clients.unplaced')),
                                    'team' => $new ? '' : ($client->team ?? __('argo_clients.whole_branch')),
                                    'staff' => $new ? $me : ($client->assignee ?: __('argo_clients.unassigned')),
                                    default => $new ? $me : ($client->owner_name ?: $me),
                                } }}</bdi></p>
                            @elseif($kind === 'select')
                                <select class="form-select" id="{{ $id }}" name="{{ $column }}" {!! $aria !!}>
                                    @unless(in_array($column, ['type', 'stage'], true))<option value="">{{ __('argo_clients.choose') }}</option>@endunless
                                    @foreach(array_unique([...\App\ArgoWorkspace\ClientFields::OPTIONS[$column], ...($current !== '' ? [$current] : [])]) as $option)
                                        <option value="{{ $option }}" @selected($current === $option)>{{ \App\ArgoWorkspace\ClientFields::label($column, $option) }}</option>
                                    @endforeach
                                </select>
                            @elseif($kind === 'branch')
                                <select class="form-select" id="{{ $id }}" name="branch_id" data-argo-branch @if(!$reach->owner) required @endif {!! $aria !!}>
                                    @if($reach->owner)<option value="" data-whole="1">{{ __('argo_clients.unplaced') }}</option>@endif
                                    @foreach($places as $place)<option value="{{ $place['id'] }}" data-whole="{{ $reach->owner || $place['whole'] ? '1' : '0' }}" @selected($branchNow === (string) $place['id'])>{{ $place['name'] }}</option>@endforeach
                                </select>
                            @elseif($kind === 'team')
                                <select class="form-select" id="{{ $id }}" name="team_id" data-argo-team data-whole-label="{{ __('argo_clients.whole_branch') }}" data-choose-label="{{ __('argo_clients.choose_team') }}"
                                    @if(!$wholeNow) required @endif {!! $aria !!}>
                                    <option value="">{{ $wholeNow ? __('argo_clients.whole_branch') : __('argo_clients.choose_team') }}</option>
                                    @foreach($places as $place)
                                        @foreach($place['teams'] as $team)<option value="{{ $team['id'] }}" data-branch="{{ $place['id'] }}" @selected($current === (string) $team['id'])>{{ $team['name'] }}@if(count($places) > 1) · {{ $place['name'] }}@endif</option>@endforeach
                                    @endforeach
                                </select>
                            @elseif($kind === 'staff')
                                <select class="form-select" id="{{ $id }}" name="assigned_user_id" {!! $aria !!}>
                                    <option value="">{{ __('argo_clients.unassigned') }}</option>
                                    @foreach($assignees as $userId => $name)<option value="{{ $userId }}" @selected($current === (string) $userId)>{{ $name }}</option>@endforeach
                                    @if(!$new && $client->assigned_user_id !== null && !isset($assignees[$client->assigned_user_id]))<option value="{{ $client->assigned_user_id }}" selected>{{ $client->assignee }}</option>@endif
                                </select>
                            @elseif($kind === 'parent')
                                <select class="form-select" id="{{ $id }}" name="parent_id" {!! $aria !!}>
                                    <option value="">{{ __('argo_clients.no_parent') }}</option>
                                    @foreach($parents as $choice)<option value="{{ $choice['id'] }}" @selected($current === (string) $choice['id'])>{{ $choice['name'] }}</option>@endforeach
                                </select>
                            @elseif($kind === 'activity')
                                <select class="form-select" id="{{ $id }}" name="activity_status" {!! $aria !!}>
                                    <option value="">{{ __('argo_clients.activity_unset') }}</option>
                                    @foreach(\App\ArgoWorkspace\ClientFields::ACTIVITY as $status)<option value="{{ $status }}" @selected($current === $status)>{{ __('argo_clients.activity.'.$status) }}</option>@endforeach
                                </select>
                            @elseif($kind === 'textarea')
                                <textarea class="form-control" id="{{ $id }}" name="{{ $column }}" rows="3" maxlength="{{ $max }}" dir="auto" {!! $aria !!}>{{ $current }}</textarea>
                            @else
                                <input class="form-control" id="{{ $id }}" name="{{ $column }}" value="{{ $current }}"
                                    type="{{ match ($kind) { 'date' => 'date', 'email' => 'email', 'tel' => 'tel', default => 'text' } }}"
                                    @if($max) maxlength="{{ $max }}" @endif @if($column === 'name') required @endif
                                    @if(in_array($column, ['first_issue_on', 'last_issue_on'], true) && $current <= $today) max="{{ $today }}" @endif {!! $aria !!}
                                    @if(in_array($kind, ['date', 'email', 'tel'], true) || in_array($column, ['external_id', 'agency_code'], true)) dir="ltr" @else dir="auto" @endif>
                            @endif
                            @if($hint)<small class="form-text d-block" id="{{ $id }}-hint">{{ $hint }}</small>@endif
                            @error($column)<div class="text-danger small mt-1" id="{{ $id }}-error">{{ $message }}</div>@enderror
                        </div>
                    @endforeach
                </div>
            </fieldset>
        @endforeach
        <div class="mt-3 d-flex gap-2">
            <button class="btn btn-primary" type="submit">{{ __('argo_clients.save') }}</button>
            <a class="btn btn-label-secondary" href="{{ $new ? $space('clients') : $space('clients.show', ['client' => $client->id]) }}">{{ __('argo_clients.cancel') }}</a>
        </div>
    </form>
@endsection
@push('workspace_scripts')
    <script src="{{ asset('js/argo-space.js').'?v='.substr(hash_file('sha256', public_path('js/argo-space.js')), 0, 12) }}" defer></script>
@endpush
