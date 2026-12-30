@extends($shellLayout ?? 'staff.layout')
@php
    // Read-only for every role: reminders are scheduled independently; no correction or arrival action exists here.
    $groundRoutes ??= 'staff.reservation-ground.';
    $catalogTitle = __('reservation_ground_ui.detail_title', ['id' => $order->public_id]);
    $loss = str_starts_with((string) $order->result_amount, '-');
    $money = fn (string $amount): string => $amount.' '.$order->currency;
    $damascus = fn (string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(\App\Reservations\TicketInput::TIMEZONE))->format('Y-m-d H:i');
    $creator = \App\Identity\AccountName::display($order->creator_name_ar, $order->creator_name_en, $locale) ?: __('reservation_ground_ui.none');
    // Delivery state of the frozen finance notice only; addresses and the notice itself are never shown here.
    $finance = $order->finance ?? null;
    $financeState = match (true) {
        $finance === null => 'missing',
        $finance->status === 'queued' && $finance->next_attempt_at === null => 'waiting_files',
        array_key_exists($finance->status, __('reservation_ground_ui.finance')) => $finance->status,
        default => 'unknown',
    };
    // S-07-R1: state of the current version's reminder from GroundReminders::state(); absent in synthetic renders.
    $reminder ??= null;
    $reminderKey = match ($reminder['status'] ?? null) {
        null => null,
        'cancelled' => $reminder['cancel_reason'] === 'trip_passed' ? 'trip_passed' : 'superseded',
        'pending', 'notified', 'unplanned' => $reminder['status'],
        default => 'unavailable',
    };
    $reminderTime = match ($reminderKey) {
        'pending' => $damascus($reminder['due_at_utc']),
        'notified' => $damascus($reminder['notified_at']),
        default => '',
    };
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/reservation-ticket-form.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ticket-form.css')), 0, 12) }}">
<link rel="stylesheet" href="{{ asset('css/reservation-ground.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ground.css')), 0, 12) }}">
<div class="page-heading ticket-heading">
    <div><h1>{{ __('reservation_ground_ui.detail_title', ['id' => '']) }}<span dir="ltr" class="ticket-reference">{{ $order->public_id }}</span></h1><p>{{ __('reservation_ground_ui.detail_help') }}</p></div>
    <div class="d-flex gap-2 flex-wrap">
        @if(in_array($role, ['department_head', 'owner'], true) && isset($finance->id))
            <a class="btn btn-outline-primary" href="{{ route(($role === 'owner' ? 'owner.' : 'staff.').'finance-delivery.show', ['id' => $finance->id, 'lang' => $locale]) }}"><i class="ti tabler-mail" aria-hidden="true"></i>{{ __('reservation_ground_ui.finance_tracking') }}</a>
        @endif
        <a class="btn btn-outline-secondary" href="{{ route($groundRoutes.'index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('reservation_ground_ui.back_to_list') }}</a>
    </div>
</div>
@if(session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif

<div class="alert {{ in_array($financeState, ['missing', 'failed_attention', 'unknown'], true) ? 'alert-warning' : 'alert-info' }} mb-6" role="status" data-ground-finance-status="{{ $financeState }}">
    <strong>{{ __('reservation_ground_ui.finance_title') }}:</strong> {{ __('reservation_ground_ui.finance.'.$financeState) }}
</div>
@if($loss)
    <div class="alert alert-danger text-danger-emphasis mb-6" role="note" data-ground-loss><i class="ti tabler-alert-circle me-1" aria-hidden="true"></i>{{ __('reservation_ground_ui.loss_saved', ['amount' => ltrim($order->result_amount, '-').' '.$order->currency]) }}</div>
@endif

<section class="card mb-6" aria-labelledby="ground-detail-trip">
    <div class="card-body">
        <h2 class="h5 ticket-section-title" id="ground-detail-trip"><i class="ti tabler-bus" aria-hidden="true"></i>{{ __('reservation_ground_ui.sections.trip') }}</h2>
        <dl class="ticket-facts">
            <div><dt>{{ __('reservation_ground_ui.supplier_snapshot') }}</dt><dd><bdi dir="auto">{{ $order->supplier_name_snapshot }}</bdi></dd></div>
            <div><dt>{{ __('reservation_ground_ui.fields.trip_datetime') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $damascus($order->trip_at_utc) }}</span> <span class="text-body-secondary small">{{ __('reservation_ground_ui.timezone') }}</span></dd></div>
            <div class="ground-fact-wide"><dt>{{ __('reservation_ground_ui.fields.origin_location') }}</dt><dd class="ticket-notes"><bdi dir="auto">{{ $order->origin_location }}</bdi></dd></div>
            <div class="ground-fact-wide"><dt>{{ __('reservation_ground_ui.fields.destination_location') }}</dt><dd class="ticket-notes"><bdi dir="auto">{{ $order->destination_location }}</bdi></dd></div>
            <div><dt>{{ __('reservation_ground_ui.fields.reminder_offset_hours') }}</dt><dd>{{ __('reservation_ground_ui.reminders.'.$order->reminder_offset_hours) }}</dd></div>
            @if($reminderKey !== null)
                {{-- The internal reminder state only; nothing here claims a browser push or any delivery beyond the center. --}}
                <div><dt>{{ __('notifications.reminder_state') }}</dt><dd data-ground-reminder-state="{{ $reminderKey }}">{{ __('notifications.reminder.'.$reminderKey, ['time' => $reminderTime]) }}
                    @if($role !== 'owner' && $reminderKey === 'notified')<a class="d-inline-block" href="{{ route('staff.notifications.index', ['lang' => $locale, 'type' => 'ground_trip']) }}">{{ __('notifications.reminder_link') }}</a>@endif</dd></div>
            @endif
            <div><dt>{{ __('reservation_ground_ui.created_at') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $damascus($order->created_at) }}</span></dd></div>
            <div><dt>{{ __('reservation_ground_ui.columns.created_by') }}</dt><dd><bdi dir="auto">{{ $creator }}</bdi></dd></div>
        </dl>
    </div>
</section>

<section class="card mb-6" aria-labelledby="ground-detail-parties">
    <div class="card-body">
        <h2 class="h5 ticket-section-title" id="ground-detail-parties"><i class="ti tabler-users" aria-hidden="true"></i>{{ __('reservation_ground_ui.sections.parties') }}</h2>
        <dl class="ticket-facts">
            <div><dt>{{ __('reservation_ground_ui.fields.passenger_name') }}</dt><dd><bdi dir="auto">{{ $order->passenger_name }}</bdi></dd></div>
            <div><dt>{{ __('reservation_ground_ui.fields.customer_type') }}</dt><dd>{{ __('reservation_ground_ui.customer_types.'.$order->customer_type) }}</dd></div>
            <div><dt>{{ __('reservation_ground_ui.fields.customer_name') }}</dt><dd><bdi dir="auto">{{ $order->customer_name ?? __('reservation_ground_ui.none') }}</bdi></dd></div>
            @if($order->customer_type === 'agent_representative')<div><dt>{{ __('reservation_ground_ui.fields.agent_rep_name') }}</dt><dd><bdi dir="auto">{{ $order->agent_rep_name }}</bdi></dd></div>@endif
            <div><dt>{{ __('reservation_ground_ui.fields.payment_status') }}</dt><dd>{{ __('reservation_ground_ui.payment_statuses.'.$order->payment_status) }}</dd></div>
            @if($order->cash_location !== null)<div><dt>{{ __('reservation_ground_ui.fields.cash_location') }}</dt><dd>{{ __('reservation_ground_ui.cash_locations.'.$order->cash_location) }}</dd></div>@endif
            @if($order->payment_status === 'cash_payment')
                <div><dt>{{ __('visa_request_ui.fields.cash_method') }}</dt><dd>{{ isset($order->cash_method) ? __('visa_request_ui.cash_methods.'.$order->cash_location.'.'.$order->cash_method) : __('visa_request_ui.cash_detail_unknown') }}</dd></div>
                @if(isset($order->cash_channel))
                    <div><dt>{{ __('visa_request_ui.fields.cash_channel') }}</dt><dd>{{ __('visa_request_ui.cash_channels.'.$order->cash_channel) }}</dd></div>
                @endif
            @endif
        </dl>
    </div>
</section>

<section class="card mb-6" aria-labelledby="ground-detail-finance">
    <div class="card-body">
        <h2 class="h5 ticket-section-title" id="ground-detail-finance"><i class="ti tabler-chart-bar" aria-hidden="true"></i>{{ __('reservation_ground_ui.sections.finance') }}</h2>
        <dl class="ticket-facts">
            <div><dt>{{ __('reservation_ground_ui.fields.currency') }}</dt><dd><span dir="ltr">{{ $order->currency }}</span></dd></div>
            <div><dt>{{ __('reservation_ground_ui.fields.total_sale_amount') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $money($order->total_sale_amount) }}</span></dd></div>
            <div><dt>{{ __('reservation_ground_ui.fields.total_cost_amount') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $money($order->total_cost_amount) }}</span></dd></div>
            <div><dt>{{ __('reservation_ground_ui.profit') }}</dt>
                <dd class="{{ $loss ? 'text-danger-emphasis' : '' }}">@if($loss)<span class="badge bg-label-danger">{{ __('reservation_ground_ui.loss') }}</span> @endif<span dir="ltr" class="ticket-ltr">{{ $money($order->result_amount) }}</span></dd></div>
        </dl>
    </div>
</section>

<section class="card mb-6" aria-labelledby="ground-detail-files">
    <div class="card-body">
        <h2 class="h5 ticket-section-title" id="ground-detail-files"><i class="ti tabler-folder" aria-hidden="true"></i>{{ __('reservation_ground_ui.files_title') }}</h2>
        @if($order->attachments === [])
            <p class="mb-0 text-body-secondary">{{ __('reservation_ground_ui.files_none') }}</p>
        @else
            <p class="form-text mt-0">{{ __('reservation_ground_ui.files_note') }}</p>
            <ul class="list-unstyled ticket-files mb-0">
                @foreach($order->attachments as $file)
                    {{-- RES-B2-30: bytes removed by the monthly cleanup show the existing unavailable wording; the row stays listed. --}}
                    @php([$scanTone, $scanLabel] = match (true) {
                        ($file->purged_at ?? null) !== null =>['secondary', 'reservation_ticket_ui.file_purged'],
                        $file->scan_status === 'available' => ['success', 'reservation_ground_ui.file_available'],
                        $file->scan_status === 'quarantined' => ['danger', 'reservation_ground_ui.file_quarantined'],
                        default => ['warning', 'reservation_ground_ui.file_pending'],
                    })
                    <li><span dir="auto" class="ticket-file-name">{{ $file->original_name }}</span>
                        <span class="text-body-secondary small" dir="ltr">{{ __('reservation_ground_ui.size_kib', ['size' => number_format(max(1, (int) ceil($file->size_bytes / 1024)))]) }}</span>
                        <span class="badge bg-label-{{ $scanTone }}">{{ __($scanLabel) }}</span></li>
                @endforeach
            </ul>
        @endif
        @if($order->notes !== null)
            <h3 class="h6 mt-4">{{ __('reservation_ground_ui.fields.notes') }}</h3>
            <p class="mb-0 ticket-notes" dir="auto">{{ $order->notes }}</p>
        @endif
    </div>
</section>
@endsection
