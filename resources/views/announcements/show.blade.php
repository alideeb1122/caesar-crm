@extends('staff.layout')
{{-- A recipient's own active announcement; reading it is all there is: no reply, comment, acknowledgement or completion. --}}
@php
    $catalogTitle = $announcement->title;
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: $ar);
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
@endphp
@section('content')
@include('finance.delivery._assets')
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('staff.announcements.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('announcements.back') }}</a>
<article class="card mb-6" aria-labelledby="announcement-title">
    <div class="card-header">
        <h1 id="announcement-title" class="h4 mb-2" dir="auto">{{ $announcement->title }}</h1>
        <p class="small text-body-secondary mb-0">
            {{ __('announcements.from', ['name' => \App\Identity\AccountName::display($announcement->creator_name_ar, $announcement->creator_name_en, $locale)]) }} —
            {{ $announcement->audience === 'company' ? __('announcements.audience_company') : $name($announcement->department_name_ar, $announcement->department_name_en) }} —
            <span dir="ltr">{{ $damascus($announcement->published_at) }}</span>
        </p>
    </div>
    <div class="card-body">
        <div class="announcement-body" dir="auto">{!! nl2br(e($announcement->body), false) !!}</div>
    </div>
</article>
<p class="small text-body-secondary" data-announcement-opened>{{ __('announcements.opened_at', ['time' => '']) }}<span dir="ltr">{{ $damascus($announcement->opened_at) }}</span></p>
@endsection
