@extends($shellLayout)
@php
    // Rows come only from CalendarFeed, already scoped to this viewer; the purchased calendar reads the same feed as JSON.
    $catalogTitle = __('calendar_ui.title');
    $role = $viewer->role;
    $monthName = \Illuminate\Support\Carbon::instance($month)->locale($locale)->translatedFormat('F Y');
    $context = $label === null ? [] : ['label' => $label];
    $monthUrl = fn (DateTimeImmutable $date): string => route($routes.'index', ['lang' => $locale, 'date' => $date->format('Y-m-d')] + $context);
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $texts = ['views' => __('calendar_ui.views'), 'allDay' => __('calendar_ui.all_day'), 'more' => __('calendar_ui.more'), 'noEvents' => __('calendar_ui.no_events'),
        'loading' => __('calendar_ui.loading'), 'failed' => __('calendar_ui.feed_failed'), 'tooMany' => __('calendar_ui.too_many'), 'session' => __('calendar_ui.session_ended'),
        'previous' => __('calendar_ui.previous_period'), 'next' => __('calendar_ui.next_period')];
@endphp
@section('content')
@include('calendar.partials.assets', ['withCalendar' => true])
<div class="page-heading">
    <div><h1>{{ __('calendar_ui.title') }}</h1><p>{{ __('calendar_ui.help.'.$role) }}</p></div>
    @if($asOwner)<a class="btn btn-outline-secondary" href="{{ route('owner.calendar.google-meet.show', ['lang' => $locale]) }}"><i class="ti tabler-plug-connected" aria-hidden="true"></i> {{ __('google_meet.owner_link') }}</a>@endif
</div>
<div class="card app-calendar-wrapper">
    <div class="row g-0">
        <div class="col app-calendar-sidebar border-end" id="app-calendar-sidebar">
            @if($canPublish)
                <div class="border-bottom p-6">
                    <a class="btn btn-primary w-100" href="{{ route($routes.'create', ['lang' => $locale]) }}"><i class="icon-base ti tabler-plus icon-16px me-2" aria-hidden="true"></i><span class="align-middle">{{ __('calendar_ui.new_event') }}</span></a>
                </div>
            @endif
            <form class="calendar-filters px-6 pt-5 pb-4" method="get" action="{{ route($routes.'index') }}" role="search" aria-label="{{ __('calendar_ui.filters') }}" data-calendar-filters>
                <h2 class="h5">{{ __('calendar_ui.filters') }}</h2>
                <input type="hidden" name="lang" value="{{ $locale }}">
                <div class="mb-4">
                    <label class="form-label" for="calendar-date">{{ __('calendar_ui.month_field') }}</label>
                    <input class="form-control{{ $invalid('date') }}" id="calendar-date" type="date" name="date" value="{{ $month->format('Y-m-d') }}" dir="ltr" @if($errors->has('date')) aria-invalid="true" aria-describedby="calendar-date-error" @endif>
                    @if($errors->has('date'))<div class="invalid-feedback" id="calendar-date-error">{{ $errors->first('date') }}</div>@endif
                </div>
                <div class="mb-4">
                    <label class="form-label" for="calendar-label">{{ __('calendar_ui.label') }}</label>
                    <select class="form-select{{ $invalid('label') }}" id="calendar-label" name="label" @if($errors->has('label')) aria-invalid="true" aria-describedby="calendar-label-error" @endif>
                        <option value="">{{ __('calendar_ui.all_labels') }}</option>
                        @foreach(\App\Calendar\CalendarInput::LABELS as $option)<option value="{{ $option }}" @selected($label === $option)>{{ __('calendar_ui.labels.'.$option) }}</option>@endforeach
                    </select>
                    @if($errors->has('label'))<div class="invalid-feedback" id="calendar-label-error">{{ $errors->first('label') }}</div>@endif
                </div>
                <button type="submit" class="btn btn-outline-primary w-100"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('calendar_ui.apply') }}</button>
            </form>
            <ul class="calendar-legend list-unstyled px-6 pb-5 mb-0" aria-label="{{ __('calendar_ui.label') }}">
                @foreach(\App\Http\Controllers\CalendarController::COLORS as $option => $color)
                    <li><span class="badge badge-dot bg-{{ $color }}" aria-hidden="true"></span>{{ __('calendar_ui.labels.'.$option) }}</li>
                @endforeach
            </ul>
            <p class="calendar-note small text-body-secondary px-6 pb-5 mb-0">{{ __('calendar_ui.no_attendance') }}</p>
        </div>
        <div class="col app-calendar-content">
            <div class="card shadow-none border-0" data-calendar-shell hidden>
                <div class="card-body pb-0">
                    <div class="alert alert-danger calendar-feed-status" role="alert" data-calendar-error hidden>
                        <p class="mb-2" data-calendar-error-text></p>
                        <button type="button" class="btn btn-sm btn-outline-danger" data-calendar-retry>{{ __('calendar_ui.retry') }}</button>
                        <a class="btn btn-sm btn-outline-danger" href="{{ route('login', ['lang' => $locale]) }}" data-calendar-login hidden>{{ __('calendar_ui.sign_in') }}</a>
                    </div>
                    <p class="visually-hidden" role="status" aria-live="polite" data-calendar-status></p>
                    <div id="calendar" data-feed-url="{{ route($routes.'feed', ['lang' => $locale]) }}" data-locale="{{ $locale }}" data-direction="{{ $direction }}"
                        data-initial-date="{{ $month->format('Y-m-d') }}" data-label="{{ $label }}"
                        @if($canPublish) data-create-url="{{ route($routes.'create', ['lang' => $locale]) }}" @endif
                        data-colors='@json(\App\Http\Controllers\CalendarController::COLORS)'
                        data-texts='@json($texts)'></div>
                </div>
            </div>
            {{-- Native month list: the whole calendar without JavaScript, and the readable fallback when the feed fails. --}}
            <section class="calendar-month-list card-body" aria-labelledby="calendar-month-title" data-calendar-fallback>
                <div class="calendar-month-nav">
                    <a class="btn btn-icon btn-text-secondary" href="{{ $monthUrl($month->modify('-1 month')) }}" aria-label="{{ __('calendar_ui.previous_month') }}" title="{{ __('calendar_ui.previous_month') }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i></a>
                    <h2 class="h5 mb-0" id="calendar-month-title">{{ __('calendar_ui.month_list', ['month' => $monthName]) }}</h2>
                    <a class="btn btn-icon btn-text-secondary" href="{{ $monthUrl($month->modify('+1 month')) }}" aria-label="{{ __('calendar_ui.next_month') }}" title="{{ __('calendar_ui.next_month') }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'left' : 'right' }}" aria-hidden="true"></i></a>
                </div>
                @if($items === null)
                    <div class="alert alert-warning" role="alert">{{ __('calendar_ui.unavailable') }}</div>
                @elseif($items->isEmpty())
                    <p class="text-body-secondary mb-0">{{ __('calendar_ui.empty_month') }}</p>
                @else
                    <ul class="calendar-list list-unstyled mb-0">
                        @foreach($items as $item)
                            <li class="calendar-list-item">
                                <span class="badge bg-label-{{ \App\Http\Controllers\CalendarController::COLORS[$item->label] ?? 'secondary' }}">{{ __('calendar_ui.labels.'.$item->label) }}</span>
                                <a class="calendar-list-title" href="{{ route($routes.'show', ['id' => $item->id, 'lang' => $locale]) }}" dir="auto">{{ $item->title }}</a>
                                <span class="calendar-list-when text-body-secondary">@include('calendar.partials.when', ['item' => $item])</span>
                            </li>
                        @endforeach
                    </ul>
                    @if($items->hasPages())
                        <nav class="calendar-pages" aria-label="{{ __('calendar_ui.list_pages') }}">
                            @if($items->previousPageUrl())<a class="btn btn-sm btn-outline-secondary" href="{{ $items->previousPageUrl() }}" rel="prev">{{ __('calendar_ui.previous_page') }}</a>@endif
                            <span dir="ltr">{{ $items->currentPage() }} / {{ $items->lastPage() }}</span>
                            @if($items->nextPageUrl())<a class="btn btn-sm btn-outline-secondary" href="{{ $items->nextPageUrl() }}" rel="next">{{ __('calendar_ui.next_page') }}</a>@endif
                        </nav>
                    @endif
                @endif
            </section>
        </div>
    </div>
</div>
@endsection
