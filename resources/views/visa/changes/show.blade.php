@extends('staff.layout')
@php
    $catalogTitle = __('visa_change_ui.detail_title', ['id' => $item->public_id]);
    $change = $item->active;
    $latest = $change === null ? null : end($change->proposals);
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $person = fn (object $row, string $who): string => (($locale === 'ar' ? $row->{$who.'_name_ar'} : $row->{$who.'_name_en'}) ?: ($row->{$who.'_name_ar'} ?: $row->{$who.'_name_en'})) ?: __('visa_request_ui.unknown_actor');
    // What the page offers follows the service's own guards; the command re-checks every one of them under lock.
    $stage = match (true) {
        $change === null => 'none',
        $change->state === 'rejected' => 'waiting',
        $change->state !== 'awaiting_head' => 'none',
        $change->claimed_at === null => 'claim',
        $change->claimed_by_me => 'decide',
        default => 'other',
    };
    // A failed post keeps the expected proposal/version it was rendered with; a fresh page uses the current ones.
    $expected = fn (string $command, string $name, mixed $current): string => ($old['command'] ?? null) === $command ? (string) ($old[$name] ?? '') : (string) $current;
    $stale = $errors->has('expected_proposal') || $errors->has('expected_version');
    $label = fn (string $field): string => $field === 'status' ? __('visa_change_ui.status_field')
        : (\Illuminate\Support\Facades\Lang::has('visa_request_ui.fields.'.($field === 'passports' ? 'passport_lines' : $field)) ? __('visa_request_ui.fields.'.($field === 'passports' ? 'passport_lines' : $field)) : '');
    $hidden = fn (string $command): string => '<input type="hidden" name="idempotency_key" value="'.e($keys[$command]).'">'
        .'<input type="hidden" name="expected_proposal" value="'.e($expected($command, 'expected_proposal', $latest?->proposal_number)).'">'
        .'<input type="hidden" name="expected_version" value="'.e($expected($command, 'expected_version', $change?->base_version)).'">';
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_change_ui.detail_title', ['id' => $item->public_id])])
<div class="visa-request-toolbar mb-6">
    <div class="visa-request-actions">
        <span class="badge bg-label-primary">@include('visa.changes._value', ['field' => 'status', 'value' => $item->status])</span>
        <span class="badge bg-label-secondary">{{ __('visa_request_ui.preparation.'.$item->preparation_status) }}</span>
        <span class="badge bg-label-secondary">{{ __('visa_change_ui.version', ['version' => $item->current_version]) }}</span>
    </div>
    <div class="visa-request-actions">
        {{-- S-11-V: the correction page states honestly whether a correction is possible now; its command re-checks everything. --}}
        <a class="btn btn-outline-primary" href="{{ route('staff.visa-admin-corrections.edit', ['publicId' => $item->public_id, 'lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i>{{ __('visa_admin.open_link') }}</a>
        <a class="btn btn-text-secondary" href="{{ route('staff.visa-changes.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i>{{ __('visa_change_ui.back_queue') }}</a>
    </div>
</div>
@if($outcome === 'uncertain')
    <div class="alert alert-warning" role="alert" id="change-outcome" tabindex="-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_change_ui.uncertain') }}</div>
@endif
@if($errors->isNotEmpty())
    <div class="alert alert-danger visa-request-summary" role="alert" tabindex="-1" id="change-error-summary">
        <h2 class="h6 mb-2">{{ __('visa_change_ui.errors_title') }}</h2>
        <p class="mb-2">{{ __('visa_change_ui.fix_errors') }}</p>
        <ul class="mb-0">
            @foreach($errors->getMessages() as $field => $list)
                @php($fieldLabel = $label(str_starts_with($field, 'fields.') ? substr($field, 7) : $field))
                @foreach($list as $message)<li>@if($fieldLabel !== ''){{ $fieldLabel }}: @endif{{ $message }}</li>@endforeach
            @endforeach
        </ul>
        @if($stale)<p class="mt-2 mb-0">{{ __('visa_change_ui.stale_help') }} <a href="{{ route('staff.visa-changes.show', ['publicId' => $item->public_id, 'lang' => $locale]) }}">{{ __('visa_change_ui.reload') }}</a></p>@endif
    </div>
@endif

@if($latest !== null && $change->state === 'awaiting_head')
    <section class="card mb-6" aria-labelledby="change-compare-title">
        <div class="card-header"><h2 id="change-compare-title" class="h5 mb-1">{{ __('visa_change_ui.compare_title') }} — {{ __('visa_change_ui.proposal', ['proposal' => $latest->proposal_number]) }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_change_ui.compare_help') }}</p></div>
        <div class="card-body">
            <p class="mb-2 small">{{ __('visa_change_ui.sent_by', ['name' => $person($latest, 'created'), 'time' => $time($latest->submitted_at)]) }}</p>
            @if($latest->employee_note !== null)<p class="mb-3"><span class="fw-medium">{{ __('visa_change_ui.note_from_employee') }}:</span> <span class="visa-request-notes" dir="auto">{{ $latest->employee_note }}</span></p>@endif
            @include('visa.changes._comparison', ['proposal' => $latest, 'caption' => __('visa_change_ui.compare_title')])
        </div>
    </section>
@endif

<section class="card mb-6" aria-labelledby="change-actions-title">
    <div class="card-header"><h2 id="change-actions-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('visa_change_ui.menu') }}</h2></div>
    <div class="card-body">
        @if(($item->release_ids ?? []) !== [])@include('visa.reviews._release', ['releaseIds' => $item->release_ids, 'back' => 'change'])@endif
        @if($stage === 'none')
            <div class="alert alert-info mb-0" role="status">{{ __('visa_change_ui.no_change') }}</div>
        @elseif($stage === 'waiting')
            <div class="alert alert-info mb-0" role="status">{{ __('visa_change_ui.awaiting_employee', ['proposal' => $latest->proposal_number]) }}</div>
        @elseif($stage === 'other')
            <div class="alert alert-info mb-0" role="status">{{ __('visa_change_ui.claimed_by_other', ['name' => $person($change, 'claimed'), 'time' => $time($change->claimed_at)]) }}</div>
        @elseif(! $item->ready)
            {{-- D-163: no claim or decision before every file of the version has really passed scanning; nothing here pretends otherwise. --}}
            <div class="alert alert-warning mb-0" role="status" id="change-not-ready">
                <h3 class="h6 mb-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_change_ui.not_ready_title') }}</h3>
                <p class="mb-0">{{ __('visa_change_ui.not_ready') }}</p>
            </div>
        @elseif($stage === 'claim')
            <p>{{ __('visa_change_ui.awaiting_head', ['proposal' => $latest->proposal_number]) }}</p>
            <p class="text-body-secondary small">{{ __('visa_change_ui.claim_help') }}</p>
            <form method="post" data-busy-form action="{{ route('staff.visa-changes.command', ['publicId' => $item->public_id, 'command' => 'claim', 'lang' => $locale]) }}">
                @csrf
                {!! $hidden('claim') !!}
                <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_change_ui.claim')" :busy-label="__('visa_change_ui.working')" icon="user" /></div>
            </form>
        @else
            <p>{{ __('visa_change_ui.claimed_by_me') }}</p>
            <form method="post" data-busy-form class="mb-6" action="{{ route('staff.visa-changes.command', ['publicId' => $item->public_id, 'command' => 'accept', 'lang' => $locale]) }}">
                @csrf
                {!! $hidden('accept') !!}
                <p class="text-body-secondary small" id="change-accept-help">{{ __('visa_change_ui.accept_help') }}</p>
                <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_change_ui.accept')" :busy-label="__('visa_change_ui.working')" icon="circle-check" aria-describedby="change-accept-help" /></div>
            </form>
            {{-- Collapsed by default so the comparison and the accept action stay in view; opened again after a failed reject. --}}
            <details class="visa-change-reject" @if(($old['command'] ?? null) === 'reject') open @endif>
                <summary class="h6 mb-1">{{ __('visa_change_ui.reject_title') }}</summary>
                <p class="text-body-secondary small">{{ __('visa_change_ui.reject_help') }}</p>
                <form method="post" data-busy-form action="{{ route('staff.visa-changes.command', ['publicId' => $item->public_id, 'command' => 'reject', 'lang' => $locale]) }}">
                    @csrf
                    {!! $hidden('reject') !!}
                    @include('visa.reviews._select', ['command' => 'reject', 'prefix' => 'reject', 'selectFields' => \App\Visa\VisaChangeRequests::FIELDS, 'selectLabel' => $label])
                    <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_change_ui.reject')" :busy-label="__('visa_change_ui.working')" icon="x" /></div>
                </form>
            </details>
        @endif
    </div>
</section>

<div class="visa-request-grid">
    @include('visa.changes._files', ['files' => $item->files])
    @include('visa.changes._history', ['changes' => $item->changes])
</div>
@endsection
