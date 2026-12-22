@extends('argo-space.layout')
{{-- ARGO-SPACE-2: the original client profile: identity, actions, key fields, recorded performance, notes, status updates,
     sub-accounts, follow-ups and relationship history. Profit figures arrive only with permission; otherwise "Hidden". --}}
@php
    $label = fn (string $column, ?string $value): string => $value === null || $value === '' ? __('argo_clients.not_recorded') : \App\ArgoWorkspace\ClientFields::label($column, $value);
    $words = preg_split('/\s+/u', trim($client->name)) ?: [];
    $monogram = implode('', array_map(fn (string $word): string => mb_substr($word, 0, 1), array_slice($words, 0, 2)));
    $info = [
        'stage' => $label('stage', $client->stage), 'owner_name' => $label('owner_name', $client->owner_name), 'followup_on' => null,
        'contact' => $label('contact', $client->contact), 'phone' => $label('phone', $client->phone), 'email' => $label('email', $client->email),
        'branch_id' => $client->branch ?? __('argo_clients.not_recorded'), 'source' => $label('source', $client->source), 'parent_id' => $parent?->name ?? __('argo_clients.not_recorded'),
        'registered_on' => $label('registered_on', $client->registered_on), 'first_issue_on' => $label('first_issue_on', $client->first_issue_on), 'last_issue_on' => $label('last_issue_on', $client->last_issue_on),
    ];
    $more = [
        'external_id' => $label('external_id', $client->external_id), 'agency_code' => $label('agency_code', $client->agency_code), 'team_id' => $client->team ?? __('argo_clients.whole_branch'),
        'assigned_user_id' => $client->assignee ?: __('argo_clients.unassigned'), 'city' => $label('city', $client->city), 'priority' => $label('priority', $client->priority),
        'contracted_on' => $label('contracted_on', $client->contracted_on),
    ];
    $open = array_values(array_filter($followups, fn (object $row): bool => $row->done_at === null));
    $closed = array_values(array_filter($followups, fn (object $row): bool => $row->done_at !== null));
    $utc = fn (string $at): string => substr($at, 0, 16).' UTC';
@endphp
@section('content')
    <section class="card card-body mb-4">
        <div class="argo-profile-head">
            <span class="argo-monogram argo-monogram-lg" aria-hidden="true">{{ $monogram }}</span>
            <div><h1 class="h4 mb-1"><bdi>{{ $client->name }}</bdi></h1>
                <p class="argo-micro mb-0"><bdi>{{ \App\ArgoWorkspace\ClientFields::label('type', $client->type) }}</bdi> · {{ $client->country ? \App\ArgoWorkspace\ClientFields::label('country', $client->country) : __('argo_clients.no_market') }}
                    · @include('argo-space.clients._activity')</p></div>
        </div>
        <div class="argo-profile-actions">
            @if($can['edit'])<a class="btn btn-primary" href="{{ $space('clients.edit', ['client' => $client->id]) }}">{{ __('argo_clients.edit_profile') }}</a>@endif
            @if($can['task'])<a class="btn btn-label-primary" href="{{ $space('followups.create', ['client' => $client->id]) }}">{{ __('argo_clients.add_followup') }}</a>@endif
            @if($can['metrics'])<a class="btn btn-label-primary" href="#performance">{{ __('argo_clients.record_performance') }}</a>@endif
            @if($can['edit'])
                <form data-busy-form class="argo-inline" method="post" action="{{ $space('clients.change', ['client' => $client->id]) }}">
                    @csrf<input type="hidden" name="field" value="activity_status"><input type="hidden" name="version" value="{{ $client->version }}">
                    <label for="argo-activity">{{ __('argo_clients.activity_status') }}</label>
                    <select class="form-select form-select-sm" id="argo-activity" name="value" aria-describedby="argo-activity-hint">
                        <option value="">{{ __('argo_clients.activity_unset') }}</option>
                        @foreach(\App\ArgoWorkspace\ClientFields::ACTIVITY as $status)<option value="{{ $status }}" @selected($client->activity_status === $status)>{{ __('argo_clients.activity.'.$status) }}</option>@endforeach
                    </select>
                    <button class="btn btn-sm btn-label-secondary" type="submit">{{ __('argo_clients.apply') }}</button>
                    <small class="argo-micro w-100" id="argo-activity-hint">{{ __('argo_clients.hints.activity_status') }}</small>
                </form>
            @endif
        </div>
        <dl class="argo-info">
            @foreach($info + $more as $column => $value)
                <div><dt>{{ __('argo_clients.fields.'.$column) }}</dt>
                    @if($column === 'followup_on')
                        <dd>@include('argo-space.clients._next')
                            @if(($client->next_due ?? null) === null && $client->followup_on && $can['task'])<a class="d-block" href="{{ $space('followups.create', ['client' => $client->id, 'legacy' => 1]) }}">{{ __('argo_clients.legacy_convert') }}</a>@endif</dd>
                    @else
                        <dd><bdi>{{ $value }}</bdi></dd>
                    @endif
                </div>
            @endforeach
        </dl>
        <div class="argo-summary" id="performance">
            <div class="card card-body"><span class="argo-micro">{{ __('argo_clients.tickets') }}</span><strong>{{ $metrics['known'] ? $number($metrics['tickets']) : '—' }}</strong></div>
            @foreach(['gmv', 'revenue'] as $money)
                <div class="card card-body"><span class="argo-micro">{{ __('argo_clients.'.$money) }}</span><strong>{{ $metrics[$money] === null ? __('argo_clients.hidden') : ($metrics['known'] ? $number($metrics[$money]) : '—') }}</strong></div>
            @endforeach
        </div>
        @if($client->reason)<p class="alert alert-warning mt-3 mb-0"><strong>{{ __('argo_clients.reason') }}</strong> <bdi class="argo-pre">{{ $client->reason }}</bdi></p>@endif
    </section>
    @if($can['metrics'])
        <details class="card card-body mb-4" @if($errors->hasAny(['month', 'tickets', 'gmv', 'revenue', 'cost', 'active_days'])) open @endif>
            <summary class="h6 mb-0">{{ __('argo_clients.metric_title') }}</summary>
            <p class="alert alert-info mt-3">{{ __('argo_clients.metric_notice') }}</p>
            <form data-busy-form class="argo-form-grid" method="post" action="{{ $space('clients.metric', ['client' => $client->id]) }}">
                @csrf
                @foreach(['month' => 'month', 'tickets' => 'number', 'gmv' => 'text', 'revenue' => 'text', 'cost' => 'text', 'active_days' => 'number'] as $field => $type)
                    <label>{{ __('argo_clients.metric_fields.'.$field) }}<input class="form-control" type="{{ $type }}" name="{{ $field }}" dir="ltr" @if($type === 'text') inputmode="decimal" @endif
                        @if($field === 'month') required value="{{ old('month', substr($today, 0, 7)) }}" @else value="{{ old($field, '0') }}" @endif @if($type === 'number') min="0" @endif></label>
                @endforeach
                <div><button class="btn btn-primary" type="submit">{{ __('argo_clients.metric_save') }}</button></div>
            </form>
        </details>
    @endif
    <div class="argo-grid">
        <section class="card card-body" id="notes">
            <h2 class="h5">{{ __('argo_clients.notes_title') }}</h2>
            <p class="argo-pre">{{ $client->notes ?: __('argo_clients.no_notes') }}</p>
            <h2 class="h5">{{ __('argo_clients.updates') }}</h2>
            <div class="argo-timeline">
                @foreach($notes as $note)<p><bdi class="argo-pre">{{ $note->body }}</bdi><small><bdi>{{ $note->author }}</bdi> · <span dir="ltr">{{ $utc($note->created_at) }}</span></small></p>@endforeach
            </div>
            @if($can['edit'])
                <form data-busy-form method="post" action="{{ $space('clients.note', ['client' => $client->id]) }}">
                    @csrf
                    <label class="form-label" for="argo-note">{{ __('argo_clients.add_note') }}</label>
                    <textarea class="form-control" id="argo-note" name="note" rows="3" maxlength="4000" required dir="auto">{{ old('note') }}</textarea>
                    <button class="btn btn-primary mt-2" type="submit">{{ __('argo_clients.save_note') }}</button>
                </form>
            @endif
        </section>
        <section class="card card-body" id="followups">
            @if($children !== [])
                <h2 class="h5">{{ __('argo_clients.children') }}</h2>
                <p>@foreach($children as $child)<a href="{{ $space('clients.show', ['client' => $child->id]) }}"><bdi>{{ $child->name }}</bdi></a>@if(!$loop->last) · @endif @endforeach</p>
            @endif
            <h2 class="h5">{{ __('argo_clients.open_followups') }}</h2>
            @forelse($open as $row)
                <div class="argo-followup"><p class="mb-1"><bdi>{{ $row->title }}</bdi> — <bdi>{{ $row->owner_name ?: __('argo_clients.unassigned') }}</bdi> — <span dir="ltr">{{ $row->due_on }}</span>
                    @if($row->due_on < $today)<span class="badge argo-overdue">{{ __('argo_clients.late') }}</span>@endif</p>
                    @if($can['task'])@include('argo-space.followups._controls', ['row' => $row])@endif</div>
            @empty
                <p class="text-body-secondary">{{ __('argo_clients.no_open') }}</p>
            @endforelse
            @if($closed !== [])
                <h2 class="h5">{{ __('argo_clients.followup_history') }}</h2>
                @foreach($closed as $row)
                    <div class="argo-followup"><p class="mb-1"><span aria-hidden="true">✓</span> <bdi>{{ $row->title }}</bdi> — <span dir="ltr">{{ $row->due_on }}</span>@if($row->results)<br><bdi class="argo-pre">{{ $row->results }}</bdi>@endif</p>
                        @if($can['task'])@include('argo-space.followups._controls', ['row' => $row])@endif</div>
                @endforeach
            @endif
            <h2 class="h5">{{ __('argo_clients.history') }}</h2>
            <div class="argo-timeline">
                @forelse($events as $event)
                    @php
                        $detail = match ($event->action) {
                            'stage' => \App\ArgoWorkspace\ClientFields::label('stage', $event->detail),
                            'activity' => $event->detail === null ? __('argo_clients.activity_unset') : __('argo_clients.activity.'.$event->detail),
                            default => (string) $event->detail,
                        };
                    @endphp
                    <p>{{ __('argo_clients.events.'.$event->action, ['detail' => $detail]) }}
                        <small><span dir="ltr">{{ $utc($event->created_at) }}</span> · <bdi>{{ $event->actor }}</bdi></small></p>
                @empty
                    <p class="text-body-secondary">{{ __('argo_clients.no_history') }}</p>
                @endforelse
            </div>
        </section>
    </div>
@endsection
