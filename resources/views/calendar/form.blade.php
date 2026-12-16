@extends($shellLayout)
@php
    // One native CSRF form for create and full update; CalendarEvents/CalendarChanges recheck the session, scope and version.
    $editing = $event !== null;
    $catalogTitle = __($editing ? 'calendar_ui.edit_title' : 'calendar_ui.create_title');
    $hasLinkedErrorSummary = true;
    $role = $viewer->role;
    $reasonRequired = $role === 'owner';
    $audiences = $role === 'department_head' ? ['departments', 'users'] : \App\Calendar\CalendarInput::AUDIENCES;
    $anchors = ['idempotency_key' => 'calendar-form-actions', 'expected_version' => 'calendar-form-actions', 'event' => 'calendar-form-actions', 'command' => 'calendar-form-actions'];
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $describe = fn (string $field, ?string $help = null): string => trim(($help ?? '').($errors->has($field) ? ' calendar-'.$field.'-error' : ''));
    $error = fn (string $field): string => $errors->has($field) ? '<div class="invalid-feedback" id="calendar-'.$field.'-error">'.e($errors->first($field)).'</div>' : '';
    $action = $editing ? route($routes.'update', ['id' => $event->id, 'lang' => $locale]) : route($routes.'store', ['lang' => $locale]);
    $back = $editing ? route($routes.'show', ['id' => $event->id, 'lang' => $locale]) : route($routes.'index', ['lang' => $locale]);
@endphp
@section('content')
@include('calendar.partials.assets')
<div class="page-heading">
    <div><h1>{{ $catalogTitle }}</h1>@if($editing)<p dir="auto">{{ $event->title }}</p>@endif</div>
</div>
@if($errors->any())
    <div class="alert alert-danger" role="alert" tabindex="-1" data-error-summary>
        <strong>{{ __('calendar_ui.check_fields') }}</strong>
        <ul class="mb-0">
            @foreach($errors->getMessages() as $field => $messages)
                @foreach($messages as $message)<li><a href="#{{ $anchors[$field] ?? 'calendar-'.$field }}">{{ __('calendar_ui.fields.'.$field) === 'calendar_ui.fields.'.$field ? '' : __('calendar_ui.fields.'.$field).': ' }}{{ $message }}</a></li>@endforeach
            @endforeach
        </ul>
    </div>
@endif
@if($errors->has('expected_version'))
    <div class="alert alert-warning" role="alert">{{ __('calendar_ui.conflict') }} <a href="{{ route($routes.'edit', ['id' => $event->id, 'lang' => $locale]) }}">{{ __('calendar_ui.reload') }}</a></div>
@endif
<section class="card mb-6">
    <div class="card-body">
        <form class="calendar-form" method="post" action="{{ $action }}" data-busy-form data-calendar-form novalidate>
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            @if($editing)<input type="hidden" name="expected_version" value="{{ $expectedVersion }}">@endif
            <div class="mb-4">
                <label class="form-label" for="calendar-title">{{ __('calendar_ui.fields.title') }}</label>
                <input class="form-control{{ $invalid('title') }}" id="calendar-title" name="title" value="{{ $values['title'] }}" maxlength="190" required dir="auto" @if($errors->has('title')) aria-invalid="true" aria-describedby="calendar-title-error" @endif>
                {!! $error('title') !!}
            </div>
            <div class="mb-4">
                <label class="form-label" for="calendar-label">{{ __('calendar_ui.fields.label') }}</label>
                <select class="form-select{{ $invalid('label') }}" id="calendar-label" name="label" required @if($errors->has('label')) aria-invalid="true" aria-describedby="calendar-label-error" @endif>
                    @foreach(\App\Calendar\CalendarInput::LABELS as $option)<option value="{{ $option }}" @selected($values['label'] === $option)>{{ __('calendar_ui.labels.'.$option) }}</option>@endforeach
                </select>
                {!! $error('label') !!}
            </div>
            <fieldset class="mb-4" id="calendar-all_day" aria-describedby="{{ $describe('all_day', 'calendar-period-help') }}">
                <legend class="form-label">{{ __('calendar_ui.fields.all_day') }}</legend>
                @foreach(['0' => 'timed', '1' => 'all_day_option'] as $value => $text)
                    <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="all_day" id="calendar-all-day-{{ $value }}" value="{{ $value }}" @checked($values['all_day'] === (string) $value) data-period-choice><label class="form-check-label" for="calendar-all-day-{{ $value }}">{{ __('calendar_ui.'.$text) }}</label></div>
                @endforeach
                <div class="form-text" id="calendar-period-help">{{ __('calendar_ui.timezone_hint') }} <span data-period-nojs>{{ __('calendar_ui.period_hint') }}</span></div>
                {!! str_replace('invalid-feedback', 'invalid-feedback d-block', $error('all_day')) !!}
            </fieldset>
            <div class="calendar-period row g-4 mb-4" data-period="1">
                @foreach(['start_date', 'end_date'] as $field)
                    <div class="col-sm-6"><label class="form-label" for="calendar-{{ $field }}">{{ __('calendar_ui.fields.'.$field) }}</label>
                        <input class="form-control{{ $invalid($field) }}" id="calendar-{{ $field }}" type="date" name="{{ $field }}" value="{{ $values[$field] }}" dir="ltr" @if($errors->has($field)) aria-invalid="true" aria-describedby="calendar-{{ $field }}-error" @endif>{!! $error($field) !!}</div>
                @endforeach
            </div>
            <div class="calendar-period row g-4 mb-4" data-period="0">
                @foreach(['starts_at', 'ends_at'] as $field)
                    <div class="col-sm-6"><label class="form-label" for="calendar-{{ $field }}">{{ __('calendar_ui.fields.'.$field) }}</label>
                        <input class="form-control{{ $invalid($field) }}" id="calendar-{{ $field }}" type="datetime-local" name="{{ $field }}" value="{{ $values[$field] }}" dir="ltr" @if($errors->has($field)) aria-invalid="true" aria-describedby="calendar-{{ $field }}-error" @endif>{!! $error($field) !!}</div>
                @endforeach
                @unless($editing)
                    <div class="col-12"><div class="form-check">
                        <input class="form-check-input" type="checkbox" name="start_now" id="calendar-start-now" value="1" @checked(($values['start_now'] ?? '0') === '1') aria-describedby="calendar-start-now-help">
                        <label class="form-check-label" for="calendar-start-now">{{ __('google_meet.start_now') }}</label>
                        <div class="form-text" id="calendar-start-now-help">{{ __('google_meet.start_now_hint') }}</div>
                    </div></div>
                @endunless
            </div>
            <div class="mb-4">
                <label class="form-label" for="calendar-location">{{ __('calendar_ui.fields.location') }}</label>
                <input class="form-control{{ $invalid('location') }}" id="calendar-location" name="location" value="{{ $values['location'] }}" maxlength="190" dir="auto" @if($errors->has('location')) aria-invalid="true" aria-describedby="calendar-location-error" @endif>
                {!! $error('location') !!}
            </div>
            <div class="mb-4">
                <label class="form-label" for="calendar-url">{{ __('calendar_ui.fields.url') }}</label>
                <input class="form-control{{ $invalid('url') }}" id="calendar-url" type="url" name="url" value="{{ $values['url'] }}" maxlength="2048" dir="ltr" inputmode="url" aria-describedby="{{ $describe('url', 'calendar-url-help') }}" @if($errors->has('url')) aria-invalid="true" @endif>
                <div class="form-text" id="calendar-url-help">{{ __('calendar_ui.url_hint') }}</div>
                {!! $error('url') !!}
            </div>
            <div class="mb-4">
                <label class="form-label" for="calendar-description">{{ __('calendar_ui.fields.description') }}</label>
                <textarea class="form-control{{ $invalid('description') }}" id="calendar-description" name="description" rows="4" dir="auto" @if($errors->has('description')) aria-invalid="true" aria-describedby="calendar-description-error" @endif>{{ $values['description'] }}</textarea>
                {!! $error('description') !!}
            </div>
            <fieldset class="mb-4 border rounded p-3" data-external-guests>
                <legend class="form-label">{{ __('google_meet.external') }}</legend>
                <input type="hidden" name="invite_external" value="0">
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="calendar-external" name="invite_external" value="1" @checked(($values['invite_external'] ?? '0') === '1')>
                    <label class="form-check-label" for="calendar-external">{{ __('google_meet.invite') }}</label>
                </div>
                <div data-guest-input class="mt-2">
                    <label class="form-label" for="calendar-external_emails">{{ __('google_meet.emails') }}</label>
                    <textarea dir="ltr" rows="3" maxlength="6000" class="form-control{{ $invalid('external_emails') }}" name="external_emails" id="calendar-external_emails" placeholder="guest@example.com" aria-describedby="{{ $describe('external_emails','guest-help') }}" @if($errors->has('external_emails')) aria-invalid="true" @endif>{{ $values['external_emails'] ?? '' }}</textarea>
                    {!! $error('external_emails') !!}
                    <div class="form-text" id="guest-help">{{ __('google_meet.guest_hint') }}</div>
                </div>
            </fieldset>
            <fieldset class="mb-4" id="calendar-audience" aria-describedby="{{ $describe('audience', 'calendar-audience-help') }}">
                <legend class="form-label">{{ __('calendar_ui.fields.audience') }}</legend>
                @foreach($audiences as $option)
                    <div class="form-check"><input class="form-check-input" type="radio" name="audience" id="calendar-audience-{{ $option }}" value="{{ $option }}" @checked($values['audience'] === $option) data-audience-choice><label class="form-check-label" for="calendar-audience-{{ $option }}">{{ __('calendar_ui.audiences.'.$option) }}</label></div>
                @endforeach
                <div class="form-text" id="calendar-audience-help">{{ __('calendar_ui.audience_hint') }}</div>
                {!! str_replace('invalid-feedback', 'invalid-feedback d-block', $error('audience')) !!}
            </fieldset>
            @include('calendar.partials.picker', ['kind' => 'departments'])
            @include('calendar.partials.picker', ['kind' => 'users'])
            @if($editing)
                <div class="mb-4">
                    <label class="form-label" for="calendar-reason">{{ __('calendar_ui.reason') }}</label>
                    <textarea class="form-control{{ $invalid('reason') }}" id="calendar-reason" name="reason" rows="2" maxlength="1000" dir="auto" aria-describedby="{{ $describe('reason', 'calendar-reason-help') }}" @if($reasonRequired) required @endif @if($errors->has('reason')) aria-invalid="true" @endif>{{ $reason }}</textarea>
                    <div class="form-text" id="calendar-reason-help">{{ __($reasonRequired ? 'calendar_ui.reason_owner' : 'calendar_ui.reason_optional') }}</div>
                    {!! $error('reason') !!}
                </div>
            @endif
            <div class="calendar-form-actions" id="calendar-form-actions" tabindex="-1">
                <x-vuexy-submit :label="__($editing ? 'calendar_ui.save' : 'calendar_ui.publish')" :busy-label="__($editing ? 'calendar_ui.saving' : 'calendar_ui.publishing')" icon="device-floppy" />
                <a class="btn btn-outline-secondary" href="{{ $back }}" data-calendar-discard>{{ __('calendar_ui.cancel_edit') }}</a>
            </div>
        </form>
        {{-- No-JS search of the choices: a separate GET form, since forms cannot nest; the script searches in place instead. --}}
        <form id="calendar-choice-search" method="get" action="{{ url()->current() }}" hidden>
            <input type="hidden" name="lang" value="{{ $locale }}">
        </form>
    </div>
</section>
@endsection
