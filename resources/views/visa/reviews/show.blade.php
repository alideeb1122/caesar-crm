@extends('staff.layout')
@php
    $catalogTitle = __('visa_review_ui.detail_title', ['id' => $item->public_id]);
    $status = fn (?string $key): string => $key !== null && \Illuminate\Support\Facades\Lang::has('visa_request_ui.statuses.'.$key) ? __('visa_request_ui.statuses.'.$key) : (string) $key;
    $round = $item->active_round;
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $person = fn (object $row, string $who): string => (($locale === 'ar' ? $row->{$who.'_name_ar'} : $row->{$who.'_name_en'}) ?: ($row->{$who.'_name_ar'} ?: $row->{$who.'_name_en'})) ?: __('visa_request_ui.unknown_actor');
    // What the page offers follows the service's own guards; the command re-checks every one of them under lock.
    $blocked = match (true) {
        $item->change_request_open => 'change_request_open',
        $item->status !== 'submitted' => 'not_submitted',
        $item->locked => 'locked',
        default => null,
    };
    $stage = $round === null ? 'return' : ($round->state === 'awaiting_employee' ? 'waiting' : ($round->claimed_at === null ? 'claim' : ($round->claimed_by_me ? 'decide' : 'other')));
    // A failed post keeps the expected round/version it was rendered with; a fresh page uses the current ones.
    $expected = fn (string $command, string $name, mixed $current): string => ($old['command'] ?? null) === $command ? (string) ($old[$name] ?? '') : (string) $current;
    $stale = $errors->has('expected_round') || $errors->has('expected_version');
    $label = fn (string $field): string => \Illuminate\Support\Facades\Lang::has('visa_request_ui.fields.'.$field) ? __('visa_request_ui.fields.'.$field) : '';
    $hidden = fn (string $command): string => '<input type="hidden" name="idempotency_key" value="'.e($keys[$command]).'">';
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_review_ui.detail_title', ['id' => $item->public_id])])
<div class="visa-request-toolbar mb-6">
    <div class="visa-request-actions">
        <span class="badge bg-label-primary">{{ $status($item->status) }}</span>
        <span class="badge bg-label-secondary">{{ __('visa_request_ui.preparation.'.$item->preparation_status) }}</span>
        <span class="badge bg-label-secondary">{{ __('visa_review_ui.version', ['version' => $item->current_version]) }}</span>
    </div>
    <a class="btn btn-text-secondary" href="{{ route('staff.visa-reviews.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_review_ui.back_queue') }}</a>
</div>
@if($outcome === 'uncertain')
    <div class="alert alert-warning" role="alert" id="review-outcome" tabindex="-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_review_ui.uncertain') }}</div>
@endif
@if($errors->isNotEmpty())
    <div class="alert alert-danger visa-request-summary" role="alert" tabindex="-1" id="review-error-summary">
        <h2 class="h6 mb-2">{{ __('visa_review_ui.errors_title') }}</h2>
        <p class="mb-2">{{ __('visa_review_ui.fix_errors') }}</p>
        <ul class="mb-0">
            @foreach($errors->getMessages() as $field => $list)
                @php($fieldLabel = $label(str_starts_with($field, 'fields.') ? substr($field, 7) : $field))
                @foreach($list as $message)<li>@if($fieldLabel !== ''){{ $fieldLabel }}: @endif{{ $message }}</li>@endforeach
            @endforeach
        </ul>
        @if($stale)<p class="mt-2 mb-0">{{ __('visa_review_ui.stale_help') }} <a href="{{ route('staff.visa-reviews.show', ['publicId' => $item->public_id, 'lang' => $locale]) }}">{{ __('visa_review_ui.reload') }}</a></p>@endif
    </div>
@endif

<section class="card mb-6" aria-labelledby="review-actions-title">
    <div class="card-header"><h2 id="review-actions-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_review_ui.menu') }}</h2></div>
    <div class="card-body">
        @if($blocked !== null)
            <div class="alert alert-info mb-0" role="status">{{ __('visa_review_ui.'.$blocked) }}</div>
            @if($blocked === 'locked' && $item->request_notice !== null)
                {{-- Server state only: queued is not sent, and accepted by the mail server is not read by finance. --}}
                <div class="mt-4" id="review-approved">
                    <h3 class="h6 mb-1"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('visa_initial_approval.approved') }}</h3>
                    <p class="mb-1">{{ __('visa_initial_approval.approved_at', ['version' => $item->request_notice->record_version, 'time' => $time($item->request_notice->created_at)]) }}</p>
                    <p class="mb-0">{{ __('visa_initial_approval.notice', ['status' => __('visa_initial_approval.notice_statuses.'.$item->request_notice->status)]) }}</p>
                </div>
            @endif
            @if($blocked === 'change_request_open')<a class="btn btn-outline-primary mt-4" href="{{ route('staff.visa-changes.show', ['publicId' => $item->public_id, 'lang' => $locale]) }}"><i class="ti tabler-history" aria-hidden="true"></i>{{ __('visa_change_ui.change_link') }}</a>@endif
        @elseif($stage === 'waiting')
            <div class="alert alert-info mb-0" role="status">{{ __('visa_review_ui.awaiting_employee', ['round' => $round->round_number, 'time' => $time($round->returned_at)]) }}</div>
        @elseif($stage === 'other')
            <div class="alert alert-info mb-0" role="status">{{ __('visa_review_ui.claimed_by_other', ['name' => $person($round, 'claimed'), 'time' => $time($round->claimed_at)]) }}</div>
        @elseif(! $item->ready)
            {{-- D-163: no return, claim or decision before every file has really passed scanning; nothing here pretends otherwise. --}}
            <div class="alert alert-warning mb-0" role="status" id="review-not-ready">
                <h3 class="h6 mb-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_review_ui.readiness_title') }}</h3>
                <p class="mb-0">{{ __('visa_review_ui.not_ready') }}</p>
            </div>
        @elseif($stage === 'return')
            {{-- D-255: an explicit approval that locks the version; the same key and expected version are kept after a failed post. --}}
            <h3 class="h6 mb-1">{{ __('visa_initial_approval.title') }}</h3>
            <p class="text-body-secondary small" id="review-approve-help">{{ __('visa_initial_approval.help') }}</p>
            <form method="post" data-busy-form class="mb-6" action="{{ route('staff.visa-reviews.command', ['publicId' => $item->public_id, 'command' => 'approve', 'lang' => $locale]) }}">
                @csrf
                {!! $hidden('approve') !!}
                <input type="hidden" name="expected_version" value="{{ $expected('approve', 'expected_version', $item->current_version) }}">
                <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_initial_approval.action')" :busy-label="__('visa_review_ui.working')" icon="circle-check" aria-describedby="review-approve-help" /></div>
            </form>
            <h3 class="h6 mb-1">{{ __('visa_review_ui.return_title') }}</h3>
            <p class="text-body-secondary small">{{ __('visa_review_ui.return_help') }}</p>
            <form method="post" data-busy-form action="{{ route('staff.visa-reviews.command', ['publicId' => $item->public_id, 'command' => 'return', 'lang' => $locale]) }}">
                @csrf
                {!! $hidden('return') !!}
                <input type="hidden" name="expected_version" value="{{ $expected('return', 'expected_version', $item->current_version) }}">
                @include('visa.reviews._select', ['command' => 'return', 'prefix' => 'return'])
                <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_review_ui.return')" :busy-label="__('visa_review_ui.working')" icon="messages" /></div>
            </form>
        @elseif($stage === 'claim')
            <p>{{ __('visa_review_ui.awaiting_head', ['round' => $round->round_number]) }}</p>
            <p class="text-body-secondary small">{{ __('visa_review_ui.claim_help') }}</p>
            <form method="post" data-busy-form action="{{ route('staff.visa-reviews.command', ['publicId' => $item->public_id, 'command' => 'claim', 'lang' => $locale]) }}">
                @csrf
                {!! $hidden('claim') !!}
                <input type="hidden" name="expected_round" value="{{ $expected('claim', 'expected_round', $round->round_number) }}">
                <input type="hidden" name="expected_version" value="{{ $expected('claim', 'expected_version', $round->base_version) }}">
                <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_review_ui.claim')" :busy-label="__('visa_review_ui.working')" icon="user" /></div>
            </form>
        @else
            <p>{{ __('visa_review_ui.claimed_by_me') }}</p>
            <form method="post" data-busy-form class="mb-6" action="{{ route('staff.visa-reviews.command', ['publicId' => $item->public_id, 'command' => 'accept', 'lang' => $locale]) }}">
                @csrf
                {!! $hidden('accept') !!}
                <input type="hidden" name="expected_round" value="{{ $expected('accept', 'expected_round', $round->round_number) }}">
                <input type="hidden" name="expected_version" value="{{ $expected('accept', 'expected_version', $round->base_version) }}">
                <p class="text-body-secondary small" id="review-accept-help">{{ __('visa_review_ui.accept_help') }}</p>
                <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_review_ui.accept')" :busy-label="__('visa_review_ui.working')" icon="circle-check" aria-describedby="review-accept-help" /></div>
            </form>
            <h3 class="h6 mb-1">{{ __('visa_review_ui.reject_title') }}</h3>
            <p class="text-body-secondary small">{{ __('visa_review_ui.reject_help') }}</p>
            <form method="post" data-busy-form action="{{ route('staff.visa-reviews.command', ['publicId' => $item->public_id, 'command' => 'reject', 'lang' => $locale]) }}">
                @csrf
                {!! $hidden('reject') !!}
                <input type="hidden" name="expected_round" value="{{ $expected('reject', 'expected_round', $round->round_number) }}">
                <input type="hidden" name="expected_version" value="{{ $expected('reject', 'expected_version', $round->base_version) }}">
                @include('visa.reviews._select', ['command' => 'reject', 'prefix' => 'reject'])
                <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_review_ui.reject')" :busy-label="__('visa_review_ui.working')" icon="x" /></div>
            </form>
        @endif
    </div>
</section>

<div class="visa-request-grid">
    @include('visa.reviews._details')
    <div class="visa-request-stack">
        <section class="card" aria-labelledby="request-travelers-title">
            <div class="card-header"><h2 id="request-travelers-title" class="h5 mb-0"><i class="ti tabler-e-passport" aria-hidden="true"></i> {{ __('visa_request_ui.travelers') }}</h2></div>
            <div class="card-body">
                <ol class="mb-0 visa-request-travelers">@foreach($item->travelers as $passport)<li dir="ltr">{{ $passport }}</li>@endforeach</ol>
            </div>
        </section>
        <section class="card" aria-labelledby="request-attachments-title">
            <div class="card-header"><h2 id="request-attachments-title" class="h5 mb-1"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.attachments') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_review_ui.attachments_not_correctable') }}</p></div>
            <div class="card-body">
                @if($item->attachments === [])
                    <p class="mb-0" role="status">{{ __('visa_request_ui.attachments_empty') }}</p>
                @else
                    {{-- Metadata only: no link, preview or download in this slice. --}}
                    <ul class="list-unstyled mb-0 visa-request-files">
                        @foreach($item->attachments as $file)
                            <li class="visa-request-file">
                                <i class="ti tabler-folder" aria-hidden="true"></i>
                                <div>
                                    <span class="d-block fw-medium visa-request-break" dir="auto">{{ $file->original_name }}</span>
                                    <span class="small text-body-secondary" dir="ltr">{{ $file->mime_type }} · {{ __('visa_request_ui.size_kb', ['size' => number_format(max(1, (int) ceil($file->size_bytes / 1024)))]) }}</span>
                                </div>
                                <span class="badge bg-label-{{ $file->scan_status === 'available' ? 'success' : 'warning' }}">{{ $file->scan_status === 'pending_scan' ? __('visa_request_ui.scan_statuses.pending_scan') : ($file->scan_status === 'available' ? __('visa_review_ui.scan_available') : __('visa_request_ui.scan_statuses.other')) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    </div>
    @include('visa.reviews._rounds', ['rounds' => $item->rounds])
</div>
@endsection
