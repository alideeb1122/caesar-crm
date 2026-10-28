@extends($shellLayout ?? 'staff.layout')
@php
    $ticketRoutes ??= 'staff.reservation-tickets.';
    $catalogTitle = __('reservation_ticket_ui.detail_title', ['id' => $ticket->public_id]);
    $refund = in_array($ticket->operation_type, \App\Reservations\TicketInput::REFUND_OPERATIONS, true);
    $result = $ticket->result_amount;
    $loss = $ticket->is_loss;
    $money = fn (string $amount): string => $amount.' '.$ticket->currency;
    $damascus = fn (string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(\App\Reservations\TicketInput::TIMEZONE))->format('Y-m-d H:i');
    $creator = (($locale === 'ar' ? $ticket->creator_name_ar : $ticket->creator_name_en) ?: ($ticket->creator_name_ar ?: $ticket->creator_name_en)) ?: __('reservation_ticket_ui.none');
@endphp
@section('content')
<link rel="stylesheet" href="{{ asset('css/reservation-ticket-form.css').'?v='.substr(hash_file('sha256', public_path('css/reservation-ticket-form.css')), 0, 12) }}">
<div class="page-heading ticket-heading">
    <div><h1>{{ __('reservation_ticket_ui.detail_title', ['id' => '']) }}<span dir="ltr" class="ticket-reference">{{ $ticket->public_id }}</span></h1><p>{{ __('reservation_ticket.operations.'.$ticket->operation_type) }}</p></div>
    <div class="d-flex gap-2 flex-wrap">
        @if(($history ?? null) !== null)<a class="btn btn-primary" href="{{ route($ticketRoutes.'edit', ['publicId' => $ticket->public_id, 'lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __($role === 'owner' ? 'reservation_ticket_ui.owner_correct_link' : 'reservation_ticket_ui.correct_link') }}</a>@endif
        <a class="btn btn-outline-secondary" href="{{ route($ticketRoutes.'index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i>{{ __('reservation_ticket_ui.back_to_list') }}</a>
    </div>
</div>
@if(session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif

{{-- Delivery state of the frozen finance notice; addresses are never shown here. The head follows details on the shared tracking page. --}}
@php($finance = $ticket->finance ?? null)
<div class="alert {{ $finance === null || in_array($finance->status, ['failed_attention', 'unknown'], true) ? 'alert-warning' : 'alert-info' }} mb-6" role="status" data-ticket-finance-status="{{ $finance === null ? 'missing' : ($finance->status === 'queued' && $finance->next_attempt_at === null ? 'waiting_files' : $finance->status) }}">
    <strong>{{ __('finance_recipients.ticket_finance.title') }}:</strong>
    {{ __('finance_recipients.ticket_finance.'.($finance === null ? 'missing' : ($finance->status === 'queued' && $finance->next_attempt_at === null ? 'waiting_files' : $finance->status))) }}
    @if($finance !== null && in_array($role, ['department_head', 'owner'], true))
        <a class="alert-link ms-2" href="{{ route($role === 'owner' ? 'owner.finance-delivery.show' : 'staff.finance-delivery.show', ['id' => $finance->id, 'lang' => $locale]) }}">{{ __('finance_recipients.ticket_finance.details') }}</a>
    @endif
</div>

<section class="card mb-6" aria-labelledby="ticket-detail-trip">
    <div class="card-body">
        <h2 class="h5 ticket-section-title" id="ticket-detail-trip"><i class="ti tabler-plane" aria-hidden="true"></i>{{ __('reservation_ticket_ui.sections.trip') }}</h2>
        <dl class="ticket-facts">
            <div><dt>{{ __('reservation_ticket_ui.supplier_snapshot') }}</dt><dd dir="auto">{{ $ticket->supplier_name_snapshot }}</dd></div>
            <div><dt>{{ __('reservation_ticket_ui.fields.pnr') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $ticket->pnr }}</span></dd></div>
            <div><dt>{{ __('reservation_ticket_ui.columns.flight') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $ticket->flight_local }}</span></dd></div>
            <div><dt>{{ __('reservation_ticket_ui.created_at') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $damascus($ticket->created_at) }}</span></dd></div>
            @if(in_array($role, ['department_head', 'owner'], true))<div><dt>{{ __('reservation_ticket_ui.columns.created_by') }}</dt><dd dir="auto">{{ $creator }}</dd></div>@endif
        </dl>
    </div>
</section>

<section class="card mb-6" aria-labelledby="ticket-detail-parties">
    <div class="card-body">
        <h2 class="h5 ticket-section-title" id="ticket-detail-parties"><i class="ti tabler-users" aria-hidden="true"></i>{{ __('reservation_ticket_ui.sections.parties') }}</h2>
        <dl class="ticket-facts">
            <div><dt>{{ __('reservation_ticket_ui.fields.passenger_name') }}</dt><dd dir="auto">{{ $ticket->passenger_name }}</dd></div>
            <div><dt>{{ __('reservation_ticket_ui.fields.customer_type') }}</dt><dd>{{ __('reservation_ticket_ui.customer_types.'.$ticket->customer_type) }}</dd></div>
            <div><dt>{{ __('reservation_ticket_ui.fields.customer_name') }}</dt><dd dir="auto">{{ $ticket->customer_name ?? __('reservation_ticket_ui.none') }}</dd></div>
            @if($ticket->customer_type === 'agent_representative')<div><dt>{{ __('reservation_ticket_ui.fields.agent_rep_name') }}</dt><dd dir="auto">{{ $ticket->agent_rep_name }}</dd></div>@endif
            <div><dt>{{ __('reservation_ticket_ui.fields.payment_status') }}</dt><dd>{{ __('reservation_ticket_ui.payment_statuses.'.$ticket->payment_status) }}</dd></div>
            @if($ticket->cash_location !== null)<div><dt>{{ __('reservation_ticket_ui.fields.cash_location') }}</dt><dd>{{ __('reservation_ticket_ui.cash_locations.'.$ticket->cash_location) }}</dd></div>@endif
        </dl>
    </div>
</section>

<section class="card mb-6" aria-labelledby="ticket-detail-finance">
    <div class="card-body">
        <h2 class="h5 ticket-section-title" id="ticket-detail-finance"><i class="ti tabler-chart-bar" aria-hidden="true"></i>{{ __('reservation_ticket_ui.sections.finance') }}</h2>
        <dl class="ticket-facts">
            <div><dt>{{ __('reservation_ticket.fields.currency') }}</dt><dd><span dir="ltr">{{ $ticket->currency }}</span></dd></div>
            <div><dt>{{ __('reservation_ticket_ui.counts') }}</dt><dd>{{ __('reservation_ticket_ui.count_line', ['adult' => $ticket->adult_count, 'child' => $ticket->child_count, 'infant' => $ticket->infant_count]) }}</dd></div>
            @if($refund)
                <div><dt>{{ __('reservation_ticket.fields.refund_to_customer') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $money($ticket->refund_to_customer) }}</span></dd></div>
                <div><dt>{{ __('reservation_ticket.fields.refund_from_supplier') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $money($ticket->refund_from_supplier) }}</span></dd></div>
            @else
                <div><dt>{{ __('reservation_ticket_ui.total_sale') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $money($ticket->total_sale_amount) }}</span></dd></div>
                <div><dt>{{ __('reservation_ticket_ui.total_cost') }}</dt><dd><span dir="ltr" class="ticket-ltr">{{ $money($ticket->total_cost_amount) }}</span></dd></div>
            @endif
            <div><dt>{{ __($refund ? 'reservation_ticket_ui.refund_result' : 'reservation_ticket_ui.profit') }}</dt>
                <dd class="{{ $loss ? 'text-danger-emphasis' : '' }}">@if($loss)<span class="badge bg-label-danger">{{ __('reservation_ticket_ui.loss') }}</span> @endif<span dir="ltr" class="ticket-ltr">{{ $money($result) }}</span></dd></div>
        </dl>
        @if(! $refund)
            <h3 class="h6 mt-4">{{ __('reservation_ticket_ui.fare_breakdown') }}</h3>
            @if($ticket->fare_mode === 'per_category' && $ticket->lines !== [])
                <div class="table-responsive">
                    <table class="table ticket-table">
                        <thead><tr>
                            @foreach(['category', 'count', 'unit_sale', 'unit_cost', 'line_sale', 'line_cost'] as $column)<th scope="col">{{ __('reservation_ticket_ui.'.$column) }}</th>@endforeach
                        </tr></thead>
                        <tbody>
                            @foreach($ticket->lines as $line)
                                <tr>
                                    <th scope="row">{{ __('reservation_ticket.categories.'.$line->passenger_category) }}</th>
                                    <td><span dir="ltr">{{ $line->passenger_count_snapshot }}</span></td>
                                    @foreach(['unit_sale_amount', 'unit_cost_amount', 'line_sale_amount', 'line_cost_amount'] as $amount)<td><span dir="ltr" class="ticket-ltr">{{ $money($line->{$amount}) }}</span></td>@endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="mb-0 text-body-secondary">{{ __('reservation_ticket_ui.totals_only_note') }}</p>
            @endif
        @endif
    </div>
</section>

<section class="card mb-6" aria-labelledby="ticket-detail-files">
    <div class="card-body">
        <h2 class="h5 ticket-section-title" id="ticket-detail-files"><i class="ti tabler-folder" aria-hidden="true"></i>{{ __('reservation_ticket_ui.files_title') }}</h2>
        <p class="form-text mt-0">{{ __('reservation_ticket_ui.files_note') }}</p>
        <ul class="list-unstyled ticket-files mb-0">
            @foreach($ticket->attachments as $file)
                <li><span dir="auto" class="ticket-file-name">{{ $file->original_name }}</span>
                    <span class="text-body-secondary small" dir="ltr">{{ __('reservation_ticket_ui.size_kib', ['size' => number_format(max(1, (int) ceil($file->size_bytes / 1024)))]) }}</span>
                    @php([$scanTone, $scanLabel] = match (true) {
                        $file->scan_status === 'available' => ['success', 'file_available'],
                        $file->scan_status === 'quarantined' => ['danger', 'file_quarantined'],
                        $file->released && $file->downloadable => ['danger', 'file_unscanned'],
                        default => ['warning', 'file_pending'],
                    })
                    <span class="badge bg-label-{{ $scanTone }}">{{ __('reservation_ticket_ui.'.$scanLabel) }}</span>
                    {{-- S-07-S1-T: a link only for a file this reader may download now: scanned, or released on Staging (still unscanned). --}}
                    @if($file->downloadable)<a class="ms-2" href="{{ route($ticketRoutes.'file', ['publicId' => $ticket->public_id, 'id' => $file->id, 'lang' => $locale]) }}" rel="noopener"><i class="ti tabler-folder" aria-hidden="true"></i>{{ __('reservation_ticket_ui.download') }}</a>@endif</li>
            @endforeach
        </ul>
        @php($releasable = ($releaseEnabled ?? false) ? array_values(array_filter($ticket->attachments, fn (object $file): bool => $file->scan_status === 'pending_scan' && ! $file->released)) : [])
        @if($releasable !== [] || ($role === 'department_head' && ! ($asOwner ?? false) && $errors->has('release')))
            {{--
                Staging-only head release of ticked unscanned test files. The server re-checks role, department, environment, flag
                and bytes, and records who released what and when. Nothing is marked scanned; releasing again is harmless.
            --}}
            <div class="alert alert-warning mt-4 mb-0" role="status" id="ticket-files-release">
                <h3 class="h6 mb-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('reservation_ticket_ui.release_title') }}</h3>
                <p class="mb-3" id="ticket-files-release-help">{{ __('reservation_ticket_ui.release_help') }}</p>
                @error('release')<p class="text-danger mb-3" role="alert">{{ $message }}</p>@enderror
                @if($releasable !== [])
                    <form method="post" action="{{ route('staff.reservation-tickets.files-release', ['publicId' => $ticket->public_id, 'lang' => $locale]) }}">
                        @csrf
                        @foreach($releasable as $file)
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="attachment_ids[]" value="{{ $file->id }}" id="ticket-release-{{ $file->id }}">
                                <label class="form-check-label" for="ticket-release-{{ $file->id }}" dir="auto">{{ $file->original_name }}</label>
                            </div>
                        @endforeach
                        <x-vuexy-submit :label="__('reservation_ticket_ui.release_action')" :busy-label="__('reservation_ticket_ui.saving')" icon="circle-check" aria-describedby="ticket-files-release-help" />
                    </form>
                @endif
            </div>
        @endif
        @if($ticket->notes !== null)
            <h3 class="h6 mt-4">{{ __('reservation_ticket_ui.fields.notes') }}</h3>
            <p class="mb-0 ticket-notes" dir="auto">{{ $ticket->notes }}</p>
        @endif
    </div>
</section>
@if(($history ?? null) !== null)
    {{-- Head/Owner history: actor, UTC time, reason, versions and readable before/after values for each correction. --}}
    <section class="card mb-6" aria-labelledby="ticket-history-title">
        <div class="card-body">
            <h2 class="h5 ticket-section-title" id="ticket-history-title"><i class="ti tabler-history" aria-hidden="true"></i>{{ __('reservation_ticket_ui.history_title') }}</h2>
            @forelse($history as $revision)
                <article class="ticket-revision mb-4">
                    <h3 class="h6">{{ __('reservation_ticket_ui.history_versions', ['before' => $revision->from_version, 'after' => $revision->to_version]) }}</h3>
                    <p class="mb-1">{{ __('reservation_ticket_ui.history_by', ['name' => ($locale === 'ar' ? $revision->actor_name_ar : ($revision->actor_name_en ?: $revision->actor_name_ar)) ?? '—']) }} · <span dir="ltr">{{ $revision->created_at }} UTC</span></p>
                    <p class="mb-2">{{ __('reservation_ticket_ui.history_reason') }}: <span dir="auto" class="ticket-pre">{{ $revision->reason }}</span></p>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead><tr><th scope="col">{{ __('reservation_ticket_ui.history_field') }}</th><th scope="col">{{ __('reservation_ticket_ui.history_before') }}</th><th scope="col">{{ __('reservation_ticket_ui.history_after') }}</th></tr></thead>
                            <tbody>
                                @foreach($revision->rows as [$label, $before, $after])
                                    <tr><th scope="row">{{ $label }}</th><td dir="auto" class="ticket-pre ticket-history-value">{{ $before }}</td><td dir="auto" class="ticket-pre ticket-history-value">{{ $after }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </article>
            @empty
                <p class="mb-0">{{ __('reservation_ticket_ui.history_empty') }}</p>
            @endforelse
            @if($history->hasPages()){{ $history->links() }}@endif
        </div>
    </section>
@endif
@endsection
