@extends('owner.layout')
@php
    // CAL-GOOGLE-MEET Owner page: connection state from GoogleMeetConnections::status(); never a token or Google response.
    $catalogTitle = __('google_meet.title');
    $languageUrl = route('owner.calendar.google-meet.show', ['lang' => $locale === 'ar' ? 'en' : 'ar']);
    $outcomeKey = is_string($outcome) && is_array(__('google_meet.outcomes')) && array_key_exists($outcome, __('google_meet.outcomes')) ? $outcome : null;
@endphp
@section('content')
<div class="page-heading">
    <div>
        <h1>{{ __('google_meet.title') }}</h1>
        <p><a href="{{ route('owner.calendar.index', ['lang' => $locale]) }}">{{ __('calendar_ui.back') }}</a></p>
    </div>
</div>
@if($outcomeKey !== null)
    <div class="alert {{ in_array($outcomeKey, ['connected', 'disconnected'], true) ? 'alert-success' : 'alert-warning' }}" role="status">{{ __('google_meet.outcomes.'.$outcomeKey) }}</div>
@endif
<section class="card mb-6" aria-labelledby="google-meet-state">
    <div class="card-body">
        <h2 class="h5" id="google-meet-state">{{ __('google_meet.state_title') }}</h2>
        @if(! $configured)
            <p class="mb-0">{{ __('google_meet.not_configured') }}</p>
        @else
            <dl class="calendar-details mb-4">
                <dt>{{ __('google_meet.expected') }}</dt><dd dir="ltr">{{ $expected }}</dd>
                <dt>{{ __('google_meet.state') }}</dt>
                <dd>
                    @if($connection === null){{ __('google_meet.states.none') }}
                    @elseif($usable){{ __('google_meet.states.connected', ['email' => $connection->organizer_email]) }}
                    @elseif($connection->reauth_required_at !== null){{ __('google_meet.states.reauth') }}
                    @else{{ __('google_meet.states.mismatch') }}@endif
                </dd>
                @if($connection !== null)<dt>{{ __('google_meet.connected_at') }}</dt><dd dir="ltr">{{ (new DateTimeImmutable($connection->connected_at, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(\App\Calendar\CalendarInput::TIMEZONE))->format('Y-m-d H:i') }}</dd>@endif
                <dt>{{ __('google_meet.waiting') }}</dt><dd>{{ __('google_meet.waiting_counts', ['pending' => $pending, 'failed' => $failed]) }}</dd>
            </dl>
            <div class="d-flex flex-wrap gap-2">
                <form data-busy-form method="post" action="{{ route('owner.calendar.google-meet.connect', ['lang' => $locale]) }}">
                    @csrf
                    <button type="submit" class="btn btn-primary">{{ __($connection === null ? 'google_meet.connect' : 'google_meet.reconnect') }}</button>
                </form>
                @if($connection !== null)
                    <form data-busy-form method="post" action="{{ route('owner.calendar.google-meet.disconnect', ['lang' => $locale]) }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger">{{ __('google_meet.disconnect') }}</button>
                    </form>
                @endif
            </div>
        @endif
    </div>
</section>
<section class="card mb-6" aria-labelledby="google-meet-notes">
    <div class="card-body">
        <h2 class="h5" id="google-meet-notes">{{ __('google_meet.notes_title') }}</h2>
        <ul class="mb-0">
            @foreach(__('google_meet.notes') as $note)<li>{{ $note }}</li>@endforeach
        </ul>
    </div>
</section>
@endsection
