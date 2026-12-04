@extends('staff.layout')
{{--
    The submitter's own complaint from EmployeeComplaints::mineOne: what HR shared (questions, outcome, any older reply) and
    the employee's own replies. No internal note, HR name, edit or identity change; a reply form only while HR asks.
--}}
@php
    $catalogTitle = $complaint->reference;
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
    $badge = match ($complaint->status) { 'closed' => 'secondary', 'clarification' => 'warning', 'responded' => 'success', default => 'info' };
@endphp
@section('content')
@include('finance.delivery._assets')
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('staff.complaints.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('complaints.back') }}</a>
@if($errors->any())
    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
<article class="card mb-6" aria-labelledby="complaint-title">
    <div class="card-header">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="badge bg-label-{{ $badge }}" data-complaint-status="{{ $complaint->status }}">{{ __('complaints.states_mine.'.$complaint->status) }}</span>
            <span class="small text-body-secondary">{{ __('complaints.reference') }}: <span dir="ltr" data-complaint-reference>{{ $complaint->reference }}</span></span>
            <span class="small text-body-secondary">{{ $complaint->category === null ? __('complaints.category_legacy') : __('complaints.categories.'.$complaint->category) }}</span>
            <span class="small text-body-secondary">{{ __('complaints.identities.'.$complaint->identity_mode) }}</span>
            <span class="small text-body-secondary">{{ __('complaints.submitted_at') }}: <span dir="ltr">{{ $damascus($complaint->submitted_at) }}</span></span>
        </div>
        <h1 id="complaint-title" class="h4 mb-0" dir="auto">{{ $complaint->subject }}</h1>
    </div>
    <div class="card-body">
        <div class="announcement-body" dir="auto">{!! nl2br(e($complaint->body), false) !!}</div>
        @include('complaints._attachment', ['attachmentUrl' => route('staff.complaints.attachment', ['reference' => $complaint->reference, 'lang' => $locale])])
    </div>
</article>
@if($complaint->status === 'clarification')
    <section class="card mb-6 border-warning" aria-labelledby="complaint-reply-form-title" data-complaint-reply-form>
        <div class="card-header"><h2 id="complaint-reply-form-title" class="h5 mb-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('complaints.reply_title') }}</h2>
            <p class="small text-body-secondary mb-0">{{ __('complaints.reply_help') }}</p></div>
        <div class="card-body">
            <form method="post" action="{{ route('staff.complaints.reply', ['reference' => $complaint->reference]) }}" class="d-grid gap-3" data-busy-form>
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <div>
                    <label class="form-label" for="complaint-reply-message">{{ __('complaints.field_message') }}</label>
                    <textarea class="form-control{{ $errors->has('message') ? ' is-invalid' : '' }}" id="complaint-reply-message" name="message" rows="4" maxlength="5000" required dir="auto" @if($errors->has('message')) aria-invalid="true" @endif>{{ old('message') }}</textarea>
                </div>
                <div><x-vuexy-submit :label="__('complaints.reply_submit')" :busy-label="__('complaints.submitting')" icon="mail" /></div>
            </form>
        </div>
    </section>
@endif
<section class="card mb-6" aria-labelledby="complaint-thread-title" data-complaint-thread>
    <div class="card-header"><h2 id="complaint-thread-title" class="h5 mb-0"><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('complaints.thread_title') }}</h2></div>
    <div class="card-body">
        @if($complaint->messages === [] && $complaint->hr_reply === null)
            <p class="mb-0 text-body-secondary" data-complaint-no-reply>{{ __('complaints.thread_empty') }}</p>
        @endif
        @if($complaint->hr_reply !== null)
            <div class="complaint-message mb-3" data-complaint-reply>
                <p class="small fw-medium mb-1">{{ __('complaints.hr_reply') }} · <span dir="ltr">{{ $damascus($complaint->responded_at) }}</span></p>
                <div class="announcement-body" dir="auto">{!! nl2br(e($complaint->hr_reply), false) !!}</div>
            </div>
        @endif
        @foreach($complaint->messages as $message)
            <div class="complaint-message mb-3 {{ $message->kind === 'employee_reply' ? 'is-own' : '' }}" data-complaint-message="{{ $message->kind }}">
                <p class="small fw-medium mb-1">{{ __($message->kind === 'employee_reply' ? 'complaints.messages.employee_reply_mine' : 'complaints.messages.'.$message->kind) }} · <span dir="ltr">{{ $damascus($message->created_at) }}</span></p>
                <div class="announcement-body" dir="auto">{!! nl2br(e($message->body), false) !!}</div>
            </div>
        @endforeach
    </div>
</section>
<section class="card mb-6" aria-labelledby="complaint-outcome-title" data-complaint-outcome>
    <div class="card-header"><h2 id="complaint-outcome-title" class="h5 mb-0"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ __('complaints.outcome') }}</h2></div>
    <div class="card-body">
        @if($complaint->outcome !== null)
            <div class="announcement-body" dir="auto" data-complaint-outcome-text>{!! nl2br(e($complaint->outcome), false) !!}</div>
        @elseif($complaint->closed_at === null)
            <p class="mb-0 text-body-secondary">{{ __('complaints.outcome_pending') }}</p>
        @endif
        @if($complaint->closed_at !== null)
            <p class="small text-body-secondary mb-0 mt-2">{{ __('complaints.closed_at') }}: <span dir="ltr">{{ $damascus($complaint->closed_at) }}</span></p>
        @endif
    </div>
</section>
@endsection
