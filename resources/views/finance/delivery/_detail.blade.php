{{--
    One finance notification, read only: the frozen event summary, each recipient snapshot with its honest state and the
    append-only attempts (Vuexy basic timeline). No payload, raw transport error or storage detail reaches this view.
--}}
@php
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $stamp = fn (?string $value): string => '<time dir="ltr" datetime="'.e(str_replace(' ', 'T', $time($value))).'Z">'.e($time($value)).'</time>';
    $n = $notification;
    $resultColors = ['delivered' => 'success', 'failed' => 'danger', 'unknown' => 'warning', 'open' => 'info'];
    $resultIcons = ['delivered' => 'circle-check', 'failed' => 'x', 'unknown' => 'alert-circle', 'open' => 'clock'];
    $actor = fn (object $row): string => (($locale === 'ar' ? $row->actor_name_ar : $row->actor_name_en) ?: ($row->actor_name_ar ?: $row->actor_name_en)) ?: __('finance_delivery.unknown_user');
    $reference = fn (?object $row): ?string => $row === null ? null : __('finance_delivery.event_ref', ['version' => $row->record_version, 'event' => __('finance_delivery.events.'.$row->event_type)]);
@endphp
<div class="finance-delivery-back mb-4"><a class="btn btn-label-secondary" href="{{ route($listRoute, ['lang' => $locale] + $context) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('finance_delivery.back') }}</a></div>
<div class="alert alert-info" role="note"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ __('finance_delivery.accepted_note') }} {{ __('finance_delivery.utc_note') }}</div>

<section class="card mb-6" aria-labelledby="finance-delivery-summary-title">
    <div class="card-header"><h2 id="finance-delivery-summary-title" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_delivery.summary') }}</h2></div>
    <div class="card-body">
        <div class="mb-4" @if(($attention['files'] ?? null) === 'usable') data-finance-attention="files_verifying" @endif>@include('finance.delivery._status', ['state' => match (true) {
            ($attention['files'] ?? null) === 'held' => 'files_held',
            ($attention['files'] ?? null) === 'usable' => 'verifying_files',
            (($n->air_ticket_id ?? null) !== null || ($n->ground_transport_order_id ?? null) !== null) && $n->status === 'queued' && $n->next_attempt_at === null => 'waiting_files',
            default => $n->status,
        }, 'help' => true])</div>
        {{-- D-263: derived hints only; the stored status above is unchanged and nothing here enables a resend or releases a file. --}}
        @php($unknown = (int) ($retry['counts']['unknown'] ?? 0))
        @if($unknown > 0)<div class="alert alert-warning mb-4" role="note" data-finance-attention="unknown"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ trans_choice('finance_delivery.attention.unknown', $unknown, ['count' => $unknown]) }}</div>@endif
        @if(($attention['alert'] ?? null) === 'open')<p class="small text-body-secondary mb-4" data-finance-attention="alert_open">{{ __('finance_delivery.attention.alert_open') }}</p>@endif
        <dl class="finance-delivery-summary mb-0">
            <div><dt>{{ __('finance_delivery.reference') }}</dt><dd><bdi dir="ltr" class="visa-request-pid">@if(($n->ground_transport_order_id ?? null) !== null)<a href="{{ route((str_starts_with($listRoute, 'owner.') ? 'owner.' : 'staff.').'reservation-ground.show', ['publicId' => $n->public_id, 'lang' => $locale]) }}">{{ $n->public_id }}</a>@else{{ $n->public_id }}@endif</bdi></dd></div>
            <div><dt>{{ __('finance_delivery.version') }}</dt><dd>{{ $n->record_version }}</dd></div>
            <div><dt>{{ __('finance_delivery.event') }}</dt><dd>{{ __('finance_delivery.events.'.$n->event_type) }}</dd></div>
            @if($withDepartment)<div><dt>{{ __('finance_delivery.department') }}</dt><dd>{{ ($locale === 'ar' ? $n->department_name_ar : $n->department_name_en) ?: $n->department_name_ar }}</dd></div>@endif
            <div><dt>{{ __('finance_delivery.created') }}</dt><dd>{!! $stamp($n->created_at) !!} UTC</dd></div>
            <div><dt>{{ __('finance_delivery.due') }}</dt><dd>@if($n->next_attempt_at !== null){!! $stamp($n->next_attempt_at) !!} UTC @else{{ __('finance_delivery.none') }}@endif</dd></div>
            <div><dt>{{ __('finance_delivery.delivered_at') }}</dt><dd>@if($n->delivered_at !== null){!! $stamp($n->delivered_at) !!} UTC @else{{ __('finance_delivery.none') }}@endif</dd></div>
            <div><dt>{{ __('finance_delivery.previous') }}</dt><dd>{{ $reference($previous) ?? __('finance_delivery.none') }}</dd></div>
            @if($supersededBy !== null)<div><dt>{{ __('finance_delivery.superseded_by') }}</dt><dd>{{ $reference($supersededBy) }}</dd></div>@endif
        </dl>
        {{-- S-11-V: a settled Visa notice leads its head (or the Owner, exceptionally) to the request's administrative correction.
             Navigation only: the correction page and command re-check scope, lock, review and the whole finance history. --}}
        @php($owner = str_starts_with($listRoute, 'owner.'))
        @if(($n->visa_request_id ?? null) !== null && ($owner || ($role ?? null) === 'department_head')
            && in_array($n->status, ['delivered', 'failed_attention'], true) && ($n->superseded_by_id ?? null) === null)
            <div class="mt-4" data-finance-correction-link><a class="btn btn-sm btn-outline-primary" href="{{ route(($owner ? 'owner.' : 'staff.').'visa-admin-corrections.edit', ['publicId' => $n->public_id, 'lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i> {{ __('visa_admin.open_link') }}</a></div>
        @endif
    </div>
</section>

@isset($retryRoute)@include('finance.delivery._retry')@endisset

<section class="card mb-6" aria-labelledby="finance-delivery-recipients-title">
    <div class="card-header"><h2 id="finance-delivery-recipients-title" class="h5 mb-1"><i class="ti tabler-users" aria-hidden="true"></i> {{ __('finance_delivery.recipients_title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('finance_delivery.recipients_help') }}</p></div>
    <div class="card-body">
        @if($recipients->isEmpty())
            <p class="mb-0" role="status">{{ __('finance_delivery.recipients_empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('finance_delivery.recipients_title') }}</caption>
                    <thead><tr>@foreach(['email', 'state', 'accepted', 'attempts'] as $column)<th scope="col">{{ __('finance_delivery.recipient_columns.'.$column) }}</th>@endforeach</tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($recipients as $recipient)
                        @php($state = \App\Finance\FinanceDeliveryReads::recipientState($n->status, $recipient->delivery_status))
                        <tr>
                            <td data-label="{{ __('finance_delivery.recipient_columns.email') }}"><span dir="ltr" class="finance-delivery-address">{{ $recipient->email_snapshot }}</span></td>
                            <td data-label="{{ __('finance_delivery.recipient_columns.state') }}">@include('finance.delivery._status', ['state' => $state])
                                {{-- The notification-level delivered help speaks for every recipient; one address gets its own wording. --}}
                                @if($state === 'delivered')<span class="d-block small text-body-secondary mt-1">{{ __('finance_delivery.recipient_help.delivered') }}</span>
                                @elseif(in_array($state, ['unknown', 'superseded', 'failed_attention'], true))<span class="d-block small text-body-secondary mt-1">{{ __('finance_delivery.status_help.'.$state) }}</span>@endif</td>
                            <td data-label="{{ __('finance_delivery.recipient_columns.accepted') }}">@if($recipient->delivered_at !== null){!! $stamp($recipient->delivered_at) !!}@else{{ __('finance_delivery.none') }}@endif</td>
                            <td data-label="{{ __('finance_delivery.recipient_columns.attempts') }}">{{ $recipient->attempts_total }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @include('visa.requests._pagination', ['paginator' => $recipients])
    </div>
</section>

<section class="card" aria-labelledby="finance-delivery-attempts-title">
    <div class="card-header"><h2 id="finance-delivery-attempts-title" class="h5 mb-1"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('finance_delivery.attempts_title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('finance_delivery.attempts_help') }}</p></div>
    <div class="card-body">
        @if($attempts->isEmpty())
            <p class="mb-0" role="status">{{ __('finance_delivery.attempts_empty') }}</p>
        @else
            <ul class="timeline mb-0 visa-request-timeline finance-delivery-timeline">
                @foreach($attempts as $attempt)
                    @php($result = $attempt->result ?? 'open')
                    <li class="timeline-item timeline-item-transparent">
                        <span class="timeline-point timeline-point-{{ $resultColors[$result] }}"></span>
                        <div class="timeline-event">
                            <div class="timeline-header mb-2">
                                <h3 class="h6 mb-0">{{ __('finance_delivery.attempt', ['number' => $attempt->attempt_number]) }}</h3>
                                <span dir="ltr" class="finance-delivery-address small">{{ $attempt->email_snapshot }}</span>
                            </div>
                            <p class="mb-2"><span class="badge bg-label-{{ $resultColors[$result] }} finance-delivery-badge"><i class="ti tabler-{{ $resultIcons[$result] }}" aria-hidden="true"></i>{{ __('finance_delivery.results.'.$result) }}</span></p>
                            <p class="mb-1 small">{{ $attempt->trigger_kind === 'manual' ? __('finance_delivery.triggers.manual', ['name' => $actor($attempt)]) : __('finance_delivery.triggers.automatic') }}</p>
                            <p class="mb-1 small">{!! __('finance_delivery.scheduled', ['time' => $stamp($attempt->scheduled_at)]) !!}</p>
                            <p class="mb-1 small">{!! __('finance_delivery.started', ['time' => $stamp($attempt->started_at)]) !!}</p>
                            @if($attempt->finished_at !== null)<p class="mb-1 small">{!! __('finance_delivery.finished', ['time' => $stamp($attempt->finished_at)]) !!}</p>@endif
                            @if($attempt->safe_error_code !== null)
                                <p class="mb-0"><span class="fw-medium">{{ __('finance_delivery.cause') }}:</span> {{ \Illuminate\Support\Facades\Lang::has('finance_delivery.causes.'.$attempt->safe_error_code) ? __('finance_delivery.causes.'.$attempt->safe_error_code) : __('finance_delivery.causes.other') }}</p>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        @include('visa.requests._pagination', ['paginator' => $attempts])
    </div>
</section>
