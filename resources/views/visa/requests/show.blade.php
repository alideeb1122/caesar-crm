@extends('staff.layout')
@php
    $catalogTitle = __('visa_request_ui.detail_title', ['id' => $item->public_id]);
    $status = fn (?string $key): string => $key !== null && \Illuminate\Support\Facades\Lang::has('visa_request_ui.statuses.'.$key) ? __('visa_request_ui.statuses.'.$key) : (string) $key;
    // S14-C1: the review stage is shown only from a recorded open entry round; without one nothing is claimed (a pending change
    // request is not loaded on this page, so "nothing open" would be untrue).
    $openRound = null;
    foreach ($item->rounds ?? [] as $round) {
        if (in_array($round->state, ['awaiting_employee', 'awaiting_head'], true)) $openRound = $round;
    }
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_request_ui.detail_title', ['id' => $item->public_id])])
<div class="visa-request-detail">
    <section class="card visa-request-hero mb-6" aria-labelledby="request-summary-title">
        <div class="card-body">
            <div class="visa-request-hero-head">
                <span class="visa-request-hero-icon" aria-hidden="true"><i class="ti tabler-e-passport"></i></span>
                <div class="visa-request-hero-title">
                    <h2 id="request-summary-title" class="h4 mb-1"><span class="visually-hidden">{{ __('visa_request_ui.summary') }}: </span><bdi class="visa-request-pid" dir="ltr">{{ $item->public_id }}</bdi></h2>
                    <p class="mb-0 text-body-secondary">{{ __('visa_request_ui.modes.'.$item->request_mode) }} · <bdi dir="auto">{{ $item->customer_name }}</bdi></p>
                </div>
            </div>
            <dl class="visa-request-hero-facts">
                <div><dt>{{ __('visa_request_ui.columns.status') }}</dt><dd>@include('visa.requests._status', ['status' => $item->status])</dd></div>
                <div><dt>{{ __('visa_request_ui.preparation_label') }}</dt><dd><span class="badge visa-request-stage bg-label-{{ $item->preparation_status === 'ready' ? 'success' : 'info' }}">{{ __('visa_request_ui.preparation.'.$item->preparation_status) }}</span></dd></div>
                @if($openRound !== null)
                    <div><dt>{{ __('visa_workspace.filter.stage') }}</dt><dd><span class="badge visa-request-stage bg-label-{{ $openRound->state === 'awaiting_employee' ? 'warning' : 'info' }}">{{ __('visa_review_ui.stages.'.$openRound->state, ['round' => $openRound->round_number]) }}</span></dd></div>
                @endif
            </dl>
            @if(($item->correction_round ?? null) !== null)
                <div class="alert alert-warning visa-request-hero-callout mb-0" role="status">
                    <i class="ti tabler-alert-triangle" aria-hidden="true"></i>
                    <span>{{ __('visa_review_ui.correction_waiting', ['round' => $item->correction_round]) }}</span>
                    <a class="btn btn-primary" href="{{ route('staff.visa-requests.correction', ['publicId' => $item->public_id, 'lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('visa_review_ui.correction_link') }}</a>
                </div>
            @endif
            <div class="visa-request-actions visa-request-hero-actions">
                {{-- The change page itself shows whether a change can be proposed now; VisaChangeRequests decides. --}}
                <a class="btn btn-outline-primary" href="{{ route('staff.visa-requests.change', ['publicId' => $item->public_id, 'lang' => $locale]) }}"><i class="ti tabler-history" aria-hidden="true"></i>{{ __('visa_change_ui.change_link') }}</a>
                <a class="btn btn-text-secondary" href="{{ route('staff.visa-requests.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_request_ui.back_list') }}</a>
            </div>
        </div>
    </section>
    <div class="visa-request-grid">
        @include('visa.requests._record')
        <div class="visa-request-stack">
            <section class="card" aria-labelledby="request-travelers-title">
                <div class="card-header"><h2 id="request-travelers-title" class="h5 mb-0"><i class="ti tabler-e-passport" aria-hidden="true"></i> {{ __('visa_request_ui.travelers') }} <span class="badge bg-label-secondary">{{ count($item->travelers) }}</span></h2></div>
                <div class="card-body">
                    <ol class="mb-0 visa-request-travelers">@foreach($item->travelers as $passport)<li dir="ltr">{{ $passport }}</li>@endforeach</ol>
                </div>
            </section>
            <section class="card" aria-labelledby="request-attachments-title">
                <div class="card-header"><h2 id="request-attachments-title" class="h5 mb-1"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.attachments') }}</h2>
                    <details class="visa-request-help"><summary>{{ __('visa_request_ui.file_rules') }}</summary><p class="mb-0 mt-1 small text-body-secondary">{{ __('visa_request_ui.pending_help') }}</p></details></div>
                <div class="card-body">
                    @if($item->attachments === [])
                        <p class="mb-0" role="status">{{ __('visa_request_ui.attachments_empty') }}</p>
                    @else
                        {{-- Scan state and, only when usable, the scoped download come from the shared file rows; nothing is added here. --}}
                        @include('visa.requests._file_items', ['files' => $item->attachments, 'publicId' => $item->public_id])
                    @endif
                </div>
            </section>
        </div>
        <section class="card visa-request-wide" aria-labelledby="request-timeline-title">
            <div class="card-header"><h2 id="request-timeline-title" class="h5 mb-1"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('visa_request_ui.timeline') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_request_ui.timeline_help') }}</p></div>
            <div class="card-body">
                @if($item->transitions === [])
                    <p class="mb-0" role="status">{{ __('visa_request_ui.timeline_empty') }}</p>
                @else
                    {{-- Original Vuexy basic timeline markup (extended-ui-timeline-basic.html); one item per recorded transition. --}}
                    <ul class="timeline mb-0 visa-request-timeline">
                        @foreach($item->transitions as $event)
                            @php
                                $actor = ($locale === 'ar' ? $event->actor_name_ar : $event->actor_name_en) ?: ($event->actor_name_ar ?: $event->actor_name_en);
                                $time = substr((string) $event->occurred_at, 0, 19);
                                $created = $event->from_status === null;
                            @endphp
                            <li class="timeline-item timeline-item-transparent">
                                <span class="timeline-point timeline-point-{{ $created ? 'success' : 'primary' }}"></span>
                                <div class="timeline-event">
                                    <div class="timeline-header mb-2">
                                        <h3 class="h6 mb-0">{{ $created ? __('visa_request_ui.events.created') : __('visa_request_ui.events.changed', ['from' => $status($event->from_status), 'to' => $status($event->to_status)]) }}</h3>
                                        <small class="text-body-secondary"><time datetime="{{ str_replace(' ', 'T', $time) }}Z" dir="ltr">{{ $time }}</time> {{ __('visa_request_ui.utc') }}</small>
                                    </div>
                                    <p class="mb-0">{{ __('visa_request_ui.by', ['name' => $actor ?: __('visa_request_ui.unknown_actor'), 'role' => __('visa_request_ui.roles.'.$event->actor_role_snapshot)]) }}</p>
                                    @if($event->reason !== null)<p class="mt-2 mb-0"><span class="fw-medium">{{ __('visa_request_ui.reason') }}:</span> <span class="visa-request-notes" dir="auto">{{ $event->reason }}</span></p>@endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
        @isset($item->rounds)@include('visa.reviews._rounds', ['rounds' => $item->rounds])@endisset
    </div>
</div>
@endsection
