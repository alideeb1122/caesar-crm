@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original follow-up form of one client; owner text and assignee only with permission to assign follow-ups.
     ARGO-CLOSE-20: opened from a legacy profile date, it carries "legacy" so saving moves that date into this task. --}}
@php
    $new = $followup === null;
    $value = fn (string $column, mixed $default = null): string => (string) old($column, $new ? $default : ($followup->{$column} ?? ''));
    $priority = $value('priority', \App\ArgoWorkspace\ClientFields::OPTIONS['priority'][0]);
@endphp
@section('content')
    <h1 class="h4 mb-1">{{ $pageTitle }}</h1>
    <p class="mb-3"><a href="{{ $space('clients.show', ['client' => $client->id]) }}"><bdi>{{ $client->name }}</bdi></a></p>
    <form class="card card-body" method="post" action="{{ $new ? $space('followups.store', ['client' => $client->id]) : $space('followups.update', ['followup' => $followup->id]) }}" data-busy-form>
        @csrf
        @unless($new)<input type="hidden" name="version" value="{{ $followup->version }}">@endunless
        @if($legacy ?? false)<input type="hidden" name="legacy" value="1"><p class="form-text mt-0">{{ __('argo_clients.legacy_convert_help') }}</p>@endif
        <div class="argo-form-grid">
            <div class="argo-field"><label class="form-label" for="argo-title">{{ __('argo_clients.followups.subject') }}</label>
                <input class="form-control" id="argo-title" name="title" value="{{ $value('title') }}" maxlength="250" required dir="auto">@error('title')<div class="text-danger small mt-1">{{ $message }}</div>@enderror</div>
            @if($assigns)
                <div class="argo-field"><label class="form-label" for="argo-owner">{{ __('argo_clients.followups.owner') }}</label>
                    <input class="form-control" id="argo-owner" name="owner_name" value="{{ $value('owner_name', $client->owner_name) }}" maxlength="150" dir="auto"></div>
                <div class="argo-field"><label class="form-label" for="argo-assignee">{{ __('argo_clients.followups.assign_to') }}</label>
                    <select class="form-select" id="argo-assignee" name="assigned_user_id"><option value="">{{ __('argo_clients.unassigned') }}</option>
                        @foreach($assignees as $userId => $name)<option value="{{ $userId }}" @selected($value('assigned_user_id') === (string) $userId)>{{ $name }}</option>@endforeach
                    </select>@error('assigned_user_id')<div class="text-danger small mt-1">{{ $message }}</div>@enderror</div>
            @endif
            <div class="argo-field"><label class="form-label" for="argo-due">{{ __('argo_clients.followups.due') }}</label>
                <input class="form-control" id="argo-due" type="date" name="due_on" value="{{ $value('due_on', $due ?? $today) }}" required dir="ltr">@error('due_on')<div class="text-danger small mt-1">{{ $message }}</div>@enderror</div>
            <div class="argo-field"><label class="form-label" for="argo-priority">{{ __('argo_clients.followups.priority') }}</label>
                <select class="form-select" id="argo-priority" name="priority">
                    @foreach(array_unique([...\App\ArgoWorkspace\ClientFields::OPTIONS['priority'], ...($priority !== '' ? [$priority] : [])]) as $option)<option value="{{ $option }}" @selected($priority === $option)>{{ \App\ArgoWorkspace\ClientFields::label('priority', $option) }}</option>@endforeach
                </select></div>
            <div class="argo-field argo-field-wide"><label class="form-label" for="argo-notes">{{ __('argo_clients.followups.details') }}</label>
                <textarea class="form-control" id="argo-notes" name="notes" rows="3" maxlength="4000" dir="auto">{{ $value('notes') }}</textarea></div>
            <div class="argo-field argo-field-wide"><label class="form-label" for="argo-results">{{ __('argo_clients.followups.results') }}</label>
                <textarea class="form-control" id="argo-results" name="results" rows="3" maxlength="4000" dir="auto">{{ $value('results') }}</textarea></div>
        </div>
        <div class="mt-3 d-flex gap-2 flex-wrap">
            <button class="btn btn-primary" type="submit">{{ __('argo_clients.followups.save') }}</button>
            <a class="btn btn-label-secondary" href="{{ $space('clients.show', ['client' => $client->id]) }}">{{ __('argo_clients.cancel') }}</a>
        </div>
    </form>
    @unless($new)
        <form data-busy-form class="mt-3" method="post" action="{{ $space('followups.done', ['followup' => $followup->id]) }}">
            @csrf<input type="hidden" name="version" value="{{ $followup->version }}"><input type="hidden" name="done" value="{{ $followup->done_at === null ? '1' : '0' }}">
            <button class="btn btn-label-success" type="submit">{{ $followup->done_at === null ? __('argo_clients.followups.open_done') : __('argo_clients.followups.reopen') }}</button>
        </form>
    @endunless
@endsection
