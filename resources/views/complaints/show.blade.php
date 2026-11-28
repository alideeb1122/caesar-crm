@extends('staff.layout')
{{-- The submitter's own complaint and HR's reply; read only, with no edit, identity change or forwarding. --}}
@php
    $catalogTitle = $complaint->reference;
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
@endphp
@section('content')
@include('finance.delivery._assets')
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('staff.complaints.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('complaints.back') }}</a>
<article class="card mb-6" aria-labelledby="complaint-title">
    <div class="card-header">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="badge bg-label-{{ $complaint->status === 'closed' ? 'secondary' : ($complaint->status === 'responded' ? 'success' : 'info') }}" data-complaint-status="{{ $complaint->status }}">{{ __('complaints.states.'.$complaint->status) }}</span>
            <span class="small text-body-secondary">{{ __('complaints.reference') }}: <span dir="ltr" data-complaint-reference>{{ $complaint->reference }}</span></span>
            <span class="small text-body-secondary">{{ __('complaints.identities.'.$complaint->identity_mode) }}</span>
            <span class="small text-body-secondary">{{ __('complaints.submitted_at') }}: <span dir="ltr">{{ $damascus($complaint->submitted_at) }}</span></span>
        </div>
        <h1 id="complaint-title" class="h4 mb-0" dir="auto">{{ $complaint->subject }}</h1>
    </div>
    <div class="card-body"><div class="announcement-body" dir="auto">{!! nl2br(e($complaint->body), false) !!}</div></div>
</article>
<section class="card mb-6" aria-labelledby="complaint-reply-title">
    <div class="card-header"><h2 id="complaint-reply-title" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('complaints.hr_reply') }}</h2></div>
    <div class="card-body">
        @if($complaint->hr_reply === null)
            <p class="mb-0 text-body-secondary" data-complaint-no-reply>{{ __('complaints.no_reply') }}</p>
        @else
            <div class="announcement-body" dir="auto" data-complaint-reply>{!! nl2br(e($complaint->hr_reply), false) !!}</div>
            <p class="small text-body-secondary mb-0 mt-3">{{ __('complaints.responded_at') }}: <span dir="ltr">{{ $damascus($complaint->responded_at) }}</span></p>
        @endif
        @if($complaint->closed_at !== null)
            <p class="small text-body-secondary mb-0 mt-2">{{ __('complaints.closed_at') }}: <span dir="ltr">{{ $damascus($complaint->closed_at) }}</span></p>
        @endif
    </div>
</section>
@endsection
