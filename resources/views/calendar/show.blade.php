@extends($shellLayout)
@php
    // $event comes from CalendarFeed::detail*, already scoped; recipient lists exist only when the viewer may manage it.
    $catalogTitle = $event->title;
    $cancelled = $event->status === 'cancelled';
    $cancelledAt = $cancelled && $event->cancelled_at !== null
        ? (new DateTimeImmutable($event->cancelled_at, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(\App\Calendar\CalendarInput::TIMEZONE))->format('Y-m-d H:i') : null;
    $reasonRequired = $viewer->role === 'owner';
    $conflict = $errors->has('expected_version');
@endphp
@section('content')
@include('calendar.partials.assets')
<div class="page-heading">
    <div>
        <h1 dir="auto">{{ $event->title }}@if($cancelled) <span class="badge bg-label-secondary align-middle">{{ __('calendar_ui.status_cancelled') }}</span>@endif</h1>
        <p><a href="{{ route($routes.'index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('calendar_ui.back') }}</a></p>
    </div>
    @if($manageable)<a class="btn btn-primary" href="{{ route($routes.'edit', ['id' => $event->id, 'lang' => $locale]) }}">{{ __('calendar_ui.edit') }}</a>@endif
</div>
@if($cancelled)
    <section class="alert alert-secondary calendar-cancelled" aria-labelledby="calendar-cancelled-title">
        <h2 class="h6 mb-1" id="calendar-cancelled-title">{{ __('calendar_ui.status_cancelled') }}</h2>
        @if($cancelledAt)<p class="mb-1">{{ __('calendar_ui.cancelled_at', ['date' => $cancelledAt]) }}</p>@endif
        <p class="mb-0"><strong>{{ __('calendar_ui.cancel_reason') }}:</strong>
            @if(array_key_exists($event->cancel_reason, __('calendar_ui.system_reasons'))){{ __('calendar_ui.system_reasons.'.$event->cancel_reason) }}@else<span dir="auto">{{ $event->cancel_reason }}</span>@endif
        </p>
    </section>
@endif
<section class="card mb-6" aria-labelledby="calendar-details-title">
    <div class="card-body">
        <h2 class="h5" id="calendar-details-title">{{ __('calendar_ui.details') }}</h2>
        <dl class="calendar-details mb-0">
            <dt>{{ __('calendar_ui.when') }}</dt><dd>@include('calendar.partials.when', ['item' => $event])</dd>
            <dt>{{ __('calendar_ui.label') }}</dt><dd><span class="badge bg-label-{{ \App\Http\Controllers\CalendarController::COLORS[$event->label] ?? 'secondary' }}">{{ __('calendar_ui.labels.'.$event->label) }}</span></dd>
            @if($event->location !== null)<dt>{{ __('calendar_ui.location') }}</dt><dd dir="auto">{{ $event->location }}</dd>@endif
            @if($event->description !== null)<dt>{{ __('calendar_ui.description') }}</dt><dd class="calendar-description" dir="auto">{{ $event->description }}</dd>@endif
            @if($event->url !== null)<dt>{{ __('calendar_ui.link') }}</dt><dd><a href="{{ $event->url }}" target="_blank" rel="noopener noreferrer" dir="ltr" class="calendar-url">{{ $event->url }}</a> <span class="text-body-secondary small">({{ __('calendar_ui.link_note') }})</span></dd>@endif
            @if($meet !== null)
                {{-- CAL-GOOGLE-MEET: only this authorized view offers the verified link, and never once the meeting is cancelled. --}}
                <dt>{{ __('google_meet.link_title') }}</dt>
                <dd data-google-meet>
                    @if(!$cancelled && $manageable && ($hasExternalGuests ?? false))
                        <p role="status">{{ __('google_meet.guests_'.$meet->state) }}</p>
                    @endif
                    @if($cancelled){{ __('google_meet.link_cancelled') }}
                    @elseif($meet->meet_url !== null)<a class="btn btn-sm btn-success" href="{{ $meet->meet_url }}" target="_blank" rel="noopener noreferrer"><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('google_meet.join') }}</a> <span class="text-body-secondary small">({{ __('google_meet.join_note') }})</span>
                    @elseif($meet->state === 'failed'){{ __('google_meet.link_stopped') }}
                    @elseif($meet->last_error !== null){{ __('google_meet.link_failed') }}
                    @else{{ __('google_meet.link_pending') }}@endif
                </dd>
            @endif
            <dt>{{ __('calendar_ui.audience') }}</dt><dd>{{ __('calendar_ui.audiences.'.$event->audience) }}</dd>
            @if($chosen !== null && $event->audience !== 'company')
                <dt>{{ __('calendar_ui.recipients') }}</dt>
                <dd><ul class="list-unstyled mb-0">
                    @foreach($event->audience === 'users' ? $event->user_ids : $event->department_ids as $id)
                        @php $row = $chosen[$event->audience === 'users' ? 'users' : 'departments'][$id] ?? null; @endphp
                        <li dir="auto">{{ $row === null ? __('calendar_ui.unavailable_recipient', ['id' => $id]) : \App\Http\Controllers\CalendarController::choiceLabel($row, $locale) }}</li>
                    @endforeach
                </ul></dd>
            @endif
            <dt>{{ __('calendar_ui.publisher') }}</dt><dd>{{ __('calendar_ui.publishers.'.$event->creator_role) }}</dd>
            <dt>{{ __('calendar_ui.version') }}</dt><dd dir="ltr">{{ $event->version }}</dd>
        </dl>
    </div>
</section>
@if($manageable)
    <section class="card mb-6" id="calendar-cancel" aria-labelledby="calendar-cancel-title" tabindex="-1">
        <div class="card-body">
            <h2 class="h5" id="calendar-cancel-title">{{ __('calendar_ui.cancel_title') }}</h2>
            <p class="text-body-secondary">{{ __('calendar_ui.cancel_help') }}</p>
            @if($conflict)
                <div class="alert alert-warning" role="alert">{{ __('calendar_ui.conflict') }} <a href="{{ route($routes.'show', ['id' => $event->id, 'lang' => $locale]) }}">{{ __('calendar_ui.reload') }}</a></div>
            @endif
            <form method="post" action="{{ route($routes.'cancel', ['id' => $event->id, 'lang' => $locale]) }}" data-busy-form>
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $cancelKey }}">
                <input type="hidden" name="expected_version" value="{{ $cancelVersion }}">
                <div class="mb-4">
                    <label class="form-label" for="calendar-reason">{{ __('calendar_ui.reason') }}</label>
                    <textarea class="form-control{{ $errors->has('reason') ? ' is-invalid' : '' }}" id="calendar-reason" name="reason" rows="2" maxlength="1000" dir="auto" aria-describedby="calendar-reason-help{{ $errors->has('reason') ? ' calendar-reason-error' : '' }}" @if($reasonRequired) required @endif @if($errors->has('reason')) aria-invalid="true" @endif>{{ $cancelReason }}</textarea>
                    <div class="form-text" id="calendar-reason-help">{{ __($reasonRequired ? 'calendar_ui.reason_owner' : 'calendar_ui.reason_optional') }}</div>
                    @if($errors->has('reason'))<div class="invalid-feedback" id="calendar-reason-error">{{ $errors->first('reason') }}</div>@endif
                </div>
                <x-vuexy-submit class="btn-danger" :label="__('calendar_ui.cancel_submit')" :busy-label="__('calendar_ui.cancelling')" icon="x" />
            </form>
        </div>
    </section>
@endif
@endsection
