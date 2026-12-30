@extends($shellLayout ?? 'staff.layout')
@php
    // Rows come only from NotificationCenter, already authorized for this viewer; nothing here queries or trusts a stored path.
    $catalogTitle = __('notifications.title');
    $filters ??= [];
    $damascus = fn (string $utc): string => \App\Reservations\GroundReminders::local($utc);
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $choices = ['type' => __('notifications.types'), 'status' => __('notifications.statuses')];
    $returnPage = $items?->currentPage() ?? 1;
    $notificationScope ??= 'staff';
    $notificationRoutes = $notificationScope.'.notifications.';
    if ($notificationScope === 'owner') $choices['type'] = ['calendar' => __('calendar_inbox.type')];
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/notifications.css').'?v='.substr(hash_file('sha256', public_path('css/notifications.css')), 0, 12) }}">
<div class="page-heading">
    <div><h1>{{ __('notifications.title') }}</h1><p>{{ __('notifications.help') }}</p></div>
</div>
@if(session('notification_error'))<div class="alert alert-warning" role="alert">{{ session('notification_error') }}</div>@endif
<section class="card mb-6">
    <div class="card-body">
        <details class="notification-filter-panel" @if($filters !== [] || $errors->any()) open @endif>
        <summary class="notification-filter-toggle">{{ __('notifications.filters') }}</summary>
        <form class="notification-filters" method="get" action="{{ route($notificationRoutes.'index') }}" aria-label="{{ __('notifications.filters') }}">
            <input type="hidden" name="lang" value="{{ $locale }}">
            @foreach($choices as $field => $options)
                <div>
                    <label class="form-label" for="notification-{{ $field }}">{{ __('notifications.filter_labels.'.$field) }}</label>
                    <select class="form-select{{ $invalid($field) }}" id="notification-{{ $field }}" name="{{ $field }}" @if($errors->has($field)) aria-invalid="true" aria-describedby="notification-{{ $field }}-error" @endif>
                        <option value="">{{ __('notifications.all') }}</option>
                        @foreach($options as $value => $label)<option value="{{ $value }}" @selected(($filters[$field] ?? null) === $value)>{{ $label }}</option>@endforeach
                    </select>
                    @if($errors->has($field))<div class="invalid-feedback" id="notification-{{ $field }}-error">{{ $errors->first($field) }}</div>@endif
                </div>
            @endforeach
            <div class="notification-filter-actions">
                <button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i>{{ __('notifications.apply') }}</button>
                @if($filters !== [])<a class="btn btn-outline-secondary" href="{{ route($notificationRoutes.'index', ['lang' => $locale]) }}">{{ __('notifications.clear') }}</a>@endif
            </div>
        </form>
        </details>
    </div>
</section>
<section class="card mb-6" aria-labelledby="notification-list-title">
    <div class="card-body">
        <h2 class="visually-hidden" id="notification-list-title">{{ __('notifications.title') }}</h2>
        @if($items === null)
            <div class="alert alert-warning mb-0" role="alert" data-notification-unavailable>{{ __('notifications.unavailable') }}</div>
        @elseif($items->isEmpty())
            <x-motion-scene :name="$filters !== [] ? 'search' : 'empty'" />
            <p class="mb-0 text-body-secondary" role="status" data-notification-empty>{{ __($filters !== [] ? 'notifications.empty_filtered' : 'notifications.empty') }}</p>
        @else
            <ul class="notification-list list-unstyled mb-0">
                @foreach($items as $item)
                    <li class="notification-item" id="notification-{{ $item->id }}" data-notification-type="{{ $item->type }}">
                        <div class="notification-meta">
                            @if($item->type !== 'ground_trip')<span class="badge bg-label-{{ in_array($item->type, ['calendar', 'attendance', 'announcement', 'argo_report'], true) ? 'primary' : 'warning' }}"><i class="ti tabler-{{ match ($item->type) { 'calendar', 'attendance' => 'clock', 'announcement' => 'speakerphone', 'argo_report', 'storage' => 'alert-triangle', default => 'mail' } }}" aria-hidden="true"></i> {{ $item->type === 'storage' ? __('reservation_storage.type') : __('notifications.types.'.$item->type) }}</span>@endif
                            @if($item->type === 'ground_trip')
                                @if($item->followed_at !== null)<span class="badge bg-label-success" data-notification-followed><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ __('notifications.followed_badge') }}</span>@endif
                                <span class="badge bg-label-{{ $item->timing === 'upcoming' ? 'info' : 'secondary' }}" data-notification-timing="{{ $item->timing }}">{{ __('notifications.ground_trip.timing.'.$item->timing) }}</span>
                            @elseif(in_array($item->type, ['calendar', 'attendance', 'announcement', 'argo_report', 'storage'], true))
                                <span class="badge bg-label-{{ $item->read_at === null ? 'info' : 'secondary' }}">{{ __('calendar_inbox.states.'.$item->state) }}</span>
                            @else
                                <span class="badge bg-label-{{ match ($item->state) { 'open' => 'danger', 'superseded' => 'secondary', default => 'success' } }}" data-notification-state="{{ $item->state }}">{{ __('notifications.finance.states.'.$item->state) }}</span>
                            @endif
                            <span class="notification-received small text-body-secondary">{{ __('notifications.received_at', ['time' => '']) }}<span dir="ltr">{{ $damascus($item->created_at) }}</span></span>
                        </div>
                        <h3 class="h6 notification-title">@if($item->type === 'ground_trip')<i class="ti tabler-bus" aria-hidden="true"></i> @endif{{ __($item->title_key) }}</h3>
                        @if(in_array($item->type, ['calendar', 'attendance', 'announcement', 'argo_report', 'storage'], true))
                            <p class="notification-summary mb-1" dir="auto">{{ $item->summary }}</p>
                            @if($item->type === 'calendar' && $item->details !== null)<p class="mb-1" dir="auto">{{ __('calendar_inbox.current_event') }}: {{ $item->details['title'] }}</p>@endif
                            @if($item->type === 'announcement' && $item->details !== null)<p class="mb-1" dir="auto">{{ __('announcements.notice_title_label') }}: <bdi>{{ $item->details['title'] }}</bdi></p>@endif
                            @if($item->type === 'argo_report' && $item->details !== null)<p class="mb-1" dir="auto">{{ __('argo.fields.title') }}: <bdi>{{ $item->details['title'] }}</bdi></p>@endif
                            @if($item->read_at === null)
                                <form method="post" action="{{ route($notificationRoutes.'read', ['id' => $item->id, 'lang' => $locale]) }}" data-busy-form class="mt-3">
                                    @csrf
                                    @foreach($filters as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                                    @if($returnPage > 1)<input type="hidden" name="page" value="{{ $returnPage }}">@endif
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">{{ __('calendar_inbox.mark_read') }}</button>
                                </form>
                            @endif
                        @elseif($item->type === 'ground_trip')
                            @if($item->details !== null)
                                <dl class="notification-facts">
                                    <div class="notification-trip"><dt>{{ __('notifications.ground_trip.trip') }}</dt><dd><span dir="ltr">{{ $item->trip_local }}</span> <span class="small text-body-secondary">{{ __('notifications.timezone') }}</span></dd></div>
                                    <div><dt>{{ __('notifications.ground_trip.passenger') }}</dt><dd dir="auto">{{ $item->details['passenger'] }}</dd></div>
                                    <div><dt>{{ __('notifications.ground_trip.order') }}</dt><dd><span dir="ltr">{{ $item->details['public_id'] }}</span></dd></div>
                                    <div class="notification-route"><dt>{{ __('notifications.ground_trip.route') }}</dt>
                                        <dd><span class="d-block"><span class="text-body-secondary">{{ __('notifications.ground_trip.from') }}:</span> <span dir="auto">{{ $item->details['origin'] }}</span></span>
                                            <span class="d-block"><span class="text-body-secondary">{{ __('notifications.ground_trip.to') }}:</span> <span dir="auto">{{ $item->details['destination'] }}</span></span></dd></div>
                                </dl>
                            @else
                                <p class="notification-summary mb-1" dir="auto">{{ $item->summary }}</p>
                                <p class="small text-body-secondary mb-0" data-notification-hidden>{{ __('notifications.ground_trip.hidden') }}</p>
                            @endif
                            <p class="small text-body-secondary mb-0">{{ __('notifications.ground_trip.offset', ['hours' => $item->offset_hours]) }}</p>
                        @else
                            <p class="notification-summary mb-1" dir="auto">{{ $item->summary }}</p>
                            <p class="small text-body-secondary mb-0">{{ __('notifications.finance.note') }}</p>
                        @endif
                        @if($item->open !== null || $item->followable || $item->followed_at !== null)
                            <div class="notification-actions">
                                @if($item->open !== null)
                                    <a class="btn btn-sm btn-primary" href="{{ route($item->open[0], $item->open[1] + ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'left' : 'right' }}" aria-hidden="true"></i>{{ __($item->open_key ?? match ($item->type) { 'calendar' => 'calendar_inbox.open', 'attendance' => 'attendance_notices.open', 'ground_trip' => 'notifications.open_order', default => $item->open[0] === 'staff.finance-delivery.show' ? 'notifications.finance.open_head' : 'notifications.finance.open_record' }) }}</a>
                                @endif
                                @if($item->followable)
                                    {{-- A personal mark on this recipient's row only; the server ignores a repeated submission. --}}
                                    <form method="post" action="{{ route('staff.notifications.follow', ['id' => $item->id, 'lang' => $locale]) }}" data-busy-form>
                                        @csrf
                                        @foreach($filters as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                                        @if($returnPage > 1)<input type="hidden" name="page" value="{{ $returnPage }}">@endif
                                        <button type="submit" class="btn btn-sm btn-outline-secondary submit-button" data-submit-button data-busy-label="{{ __('notifications.following') }}" aria-describedby="notification-{{ $item->id }}-follow-help">
                                            <i class="ti tabler-circle-check" data-submit-icon aria-hidden="true"></i><span class="submit-spinner" data-submit-spinner aria-hidden="true" hidden></span><span data-submit-label>{{ __('notifications.follow') }}</span>
                                        </button>
                                        <span class="sr-only" data-submit-status role="status" aria-live="polite"></span>
                                    </form>
                                    <p class="small text-body-secondary mb-0 notification-follow-help" id="notification-{{ $item->id }}-follow-help">{{ __('notifications.follow_help') }}</p>
                                @elseif($item->followed_at !== null)
                                    <p class="small text-body-secondary mb-0">{{ __('notifications.followed_at', ['time' => '']) }}<span dir="ltr">{{ $damascus($item->followed_at) }}</span></p>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if($items->hasPages())<div class="mt-4">{{ $items->links() }}</div>@endif
        @endif
    </div>
</section>
<p class="small text-body-secondary">{{ __('notifications.push_note') }}</p>
@endsection
