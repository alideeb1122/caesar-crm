{{--
    One complaint as HR and the Owner read it (EmployeeComplaints::handle / ownerOne): a sender name only for an identified
    complaint, the submission date and an employee reply's date without time, the responsible reviewer, the whole thread
    with internal notes, the outcome and the attachment. $attachmentUrl is the reader's own scoped download route.
--}}
@php
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: ($ar ?: $en));
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
    $badge = match ($complaint->status) { 'closed' => 'secondary', 'submitted' => 'warning', 'clarification' => 'warning', default => 'info' };
    $reviewer = \App\Identity\AccountName::display($complaint->reviewer_ar, $complaint->reviewer_en, $locale);
@endphp
<article class="card mb-6" aria-labelledby="complaint-title">
    <div class="card-header">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="badge bg-label-{{ $badge }}" data-complaint-status="{{ $complaint->status }}">{{ __('complaints.states.'.$complaint->status) }}</span>
            <span class="small text-body-secondary">{{ __('complaints.reference') }}: <span dir="ltr">{{ $complaint->reference }}</span></span>
            <span class="small text-body-secondary">{{ $complaint->category === null ? __('complaints.category_legacy') : __('complaints.categories.'.$complaint->category) }}</span>
            <span class="small text-body-secondary">{{ __('complaints.submitted_at') }}: <span dir="ltr">{{ $complaint->submitted_on }}</span></span>
        </div>
        <h1 id="complaint-title" class="h4 mb-2" dir="auto">{{ $complaint->subject }}</h1>
        <p class="small mb-1" data-complaint-sender="{{ $complaint->identity_mode }}">{{ __('complaints.submitter') }}:
            @if($complaint->identity_mode === 'identified')<bdi>{{ $name($complaint->identified_name_ar, $complaint->identified_name_en) }}</bdi>@else{{ __('complaints.anonymous_submitter') }}@endif
        </p>
        <p class="small mb-0" data-complaint-reviewer>{{ __('complaints.reviewer') }}: @if($reviewer !== '')<bdi>{{ $reviewer }}</bdi>@else<span class="text-body-secondary">{{ __('complaints.unassigned') }}</span>@endif</p>
    </div>
    <div class="card-body">
        <div class="announcement-body" dir="auto">{!! nl2br(e($complaint->body), false) !!}</div>
        @include('complaints._attachment')
    </div>
</article>
<section class="card mb-6" aria-labelledby="complaint-thread-title" data-complaint-thread>
    <div class="card-header"><h2 id="complaint-thread-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('complaints.history') }}</h2></div>
    <div class="card-body">
        <dl class="mb-0">
            @if($complaint->acknowledged_at !== null)
                <dt>{{ __('complaints.history_acknowledged') }}</dt>
                <dd>{{ \App\Identity\AccountName::display($complaint->acknowledged_by_ar, $complaint->acknowledged_by_en, $locale) }} — <span dir="ltr">{{ $damascus($complaint->acknowledged_at) }}</span></dd>
            @endif
            @if($complaint->responded_at !== null)
                <dt>{{ __('complaints.history_responded') }}</dt>
                <dd>{{ \App\Identity\AccountName::display($complaint->responded_by_ar, $complaint->responded_by_en, $locale) }} — <span dir="ltr">{{ $damascus($complaint->responded_at) }}</span></dd>
                <dd class="announcement-body" dir="auto" data-complaint-reply>{!! nl2br(e($complaint->hr_reply), false) !!}</dd>
            @endif
        </dl>
        @foreach($complaint->messages as $message)
            <div class="complaint-message border-top pt-3 mt-3 {{ $message->kind === 'internal_note' ? 'is-internal' : '' }}" data-complaint-message="{{ $message->kind }}">
                <p class="small fw-medium mb-1">{{ __('complaints.messages.'.$message->kind) }}
                    @if($message->kind === 'internal_note')<span class="badge bg-label-secondary">{{ __('complaints.internal_note_hint') }}</span>@endif
                    · @if($message->kind === 'employee_reply')<span dir="ltr">{{ $message->created_on }}</span>@else<bdi>{{ \App\Identity\AccountName::display($message->author_ar, $message->author_en, $locale) }}</bdi> — <span dir="ltr">{{ $damascus($message->created_at) }}</span>@endif</p>
                <div class="announcement-body" dir="auto">{!! nl2br(e($message->body), false) !!}</div>
            </div>
        @endforeach
        @if($complaint->acknowledged_at === null && $complaint->responded_at === null && $complaint->messages === [] && $complaint->closed_at === null)
            <p class="mb-0 text-body-secondary">{{ __('complaints.no_reply') }}</p>
        @endif
    </div>
</section>
@if($complaint->closed_at !== null)
    <section class="card mb-6" aria-labelledby="complaint-outcome-title" data-complaint-outcome>
        <div class="card-header"><h2 id="complaint-outcome-title" class="h5 mb-0"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ __('complaints.outcome') }}</h2></div>
        <div class="card-body">
            @if($complaint->outcome !== null)<div class="announcement-body" dir="auto" data-complaint-outcome-text>{!! nl2br(e($complaint->outcome), false) !!}</div>@endif
            <p class="small text-body-secondary mb-0 mt-2">{{ __('complaints.history_closed') }}: {{ \App\Identity\AccountName::display($complaint->closed_by_ar, $complaint->closed_by_en, $locale) }} — <span dir="ltr">{{ $damascus($complaint->closed_at) }}</span></p>
        </div>
    </section>
@endif
