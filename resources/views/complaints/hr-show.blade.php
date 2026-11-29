@extends('staff.layout')
{{-- HR's view of one complaint from EmployeeComplaints::handle; a sender name exists only when the employee chose to show it. --}}
@php
    $catalogTitle = $complaint->reference;
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: $ar);
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
    $can = fn (string $command): bool => in_array($complaint->status, \App\Complaints\EmployeeComplaints::COMMANDS[$command], true);
    $hasLinkedErrorSummary = true;
@endphp
@section('content')
@include('finance.delivery._assets')
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('staff.complaints.hr.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('complaints.hr_back') }}</a>
@if($errors->any())
    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
<article class="card mb-6" aria-labelledby="complaint-title">
    <div class="card-header">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="badge bg-label-{{ $complaint->status === 'closed' ? 'secondary' : ($complaint->status === 'submitted' ? 'warning' : 'info') }}" data-complaint-status="{{ $complaint->status }}">{{ __('complaints.states.'.$complaint->status) }}</span>
            <span class="small text-body-secondary">{{ __('complaints.reference') }}: <span dir="ltr">{{ $complaint->reference }}</span></span>
            <span class="small text-body-secondary">{{ __('complaints.submitted_at') }}: <span dir="ltr">{{ $complaint->submitted_on }}</span></span>
        </div>
        <h1 id="complaint-title" class="h4 mb-2" dir="auto">{{ $complaint->subject }}</h1>
        <p class="small mb-0" data-complaint-sender="{{ $complaint->identity_mode }}">{{ __('complaints.submitter') }}:
            @if($complaint->identity_mode === 'identified')<bdi>{{ $name($complaint->identified_name_ar, $complaint->identified_name_en) }}</bdi>@else{{ __('complaints.anonymous_submitter') }}@endif
        </p>
    </div>
    <div class="card-body"><div class="announcement-body" dir="auto">{!! nl2br(e($complaint->body), false) !!}</div></div>
</article>
<section class="card mb-6" aria-labelledby="complaint-history-title">
    <div class="card-header"><h2 id="complaint-history-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('complaints.history') }}</h2></div>
    <div class="card-body">
        <dl class="mb-0">
            @if($complaint->acknowledged_at !== null)
                <dt>{{ __('complaints.history_acknowledged') }}</dt>
                <dd>{{ $name($complaint->acknowledged_by_ar, $complaint->acknowledged_by_en) }} — <span dir="ltr">{{ $damascus($complaint->acknowledged_at) }}</span></dd>
            @endif
            @if($complaint->responded_at !== null)
                <dt>{{ __('complaints.history_responded') }}</dt>
                <dd>{{ $name($complaint->responded_by_ar, $complaint->responded_by_en) }} — <span dir="ltr">{{ $damascus($complaint->responded_at) }}</span></dd>
                <dd class="announcement-body" dir="auto" data-complaint-reply>{!! nl2br(e($complaint->hr_reply), false) !!}</dd>
            @endif
            @if($complaint->closed_at !== null)
                <dt>{{ __('complaints.history_closed') }}</dt>
                <dd>{{ $name($complaint->closed_by_ar, $complaint->closed_by_en) }} — <span dir="ltr">{{ $damascus($complaint->closed_at) }}</span></dd>
            @endif
        </dl>
        @if($complaint->acknowledged_at === null && $complaint->responded_at === null && $complaint->closed_at === null)
            <p class="mb-0 text-body-secondary">{{ __('complaints.no_reply') }}</p>
        @endif
    </div>
</section>
@if($can('acknowledge') || $can('respond') || $can('close'))
    <section class="card mb-6" aria-labelledby="complaint-actions-title">
        <div class="card-header"><h2 id="complaint-actions-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('complaints.actions_title') }}</h2></div>
        <div class="card-body d-grid gap-4">
            @if($can('acknowledge'))
                <form method="post" action="{{ route('staff.complaints.hr.step', ['reference' => $complaint->reference, 'command' => 'acknowledge']) }}" data-busy-form>
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <x-vuexy-submit class="btn-label-primary" :label="__('complaints.actions.acknowledge')" :busy-label="__('complaints.actions.acknowledge')" />
                </form>
            @endif
            @if($can('respond'))
                <form method="post" action="{{ route('staff.complaints.hr.step', ['reference' => $complaint->reference, 'command' => 'respond']) }}" class="d-grid gap-3" data-busy-form>
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <div>
                        <label class="form-label" for="complaint-reply">{{ __('complaints.field_reply') }}</label>
                        <textarea class="form-control{{ $errors->has('reply') ? ' is-invalid' : '' }}" id="complaint-reply" name="reply" rows="4" maxlength="5000" required dir="auto" aria-describedby="complaint-reply-help{{ $errors->has('reply') ? ' complaint-reply-error' : '' }}" @if($errors->has('reply')) aria-invalid="true" @endif>{{ old('reply') }}</textarea>
                        <div class="form-text" id="complaint-reply-help">{{ __('complaints.reply_help') }}</div>
                        @if($errors->has('reply'))<div class="invalid-feedback" id="complaint-reply-error">{{ $errors->first('reply') }}</div>@endif
                    </div>
                    <div><x-vuexy-submit :label="__('complaints.actions.respond')" :busy-label="__('complaints.actions.respond')" icon="mail" /></div>
                </form>
            @endif
            @if($can('close'))
                <form method="post" action="{{ route('staff.complaints.hr.step', ['reference' => $complaint->reference, 'command' => 'close']) }}" data-busy-form>
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <p class="small text-body-secondary">{{ __('complaints.close_help') }}</p>
                    <x-vuexy-submit class="btn-label-secondary" :label="__('complaints.actions.close')" :busy-label="__('complaints.actions.close')" icon="ban" />
                </form>
            @endif
        </div>
    </section>
@endif
@endsection
