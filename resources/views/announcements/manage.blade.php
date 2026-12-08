@extends($shellLayout)
{{-- The administrative record of one managed announcement; a withdrawn one stays here with who withdrew it, when and why. --}}
@php
    $catalogTitle = $announcement->title;
    $routes = $area.'.announcements.';
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: $ar);
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
    $hasLinkedErrorSummary = true;
@endphp
@section('content')
@include('finance.delivery._assets')
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route($routes.'index', ['lang' => $locale] + ($area === 'staff' ? ['view' => 'published'] : [])) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('announcements.back') }}</a>
@if($errors->any())
    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
<article class="card mb-6" aria-labelledby="announcement-title">
    <div class="card-header">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span class="badge bg-label-{{ $announcement->status === 'active' ? 'success' : 'secondary' }}" data-announcement-status="{{ $announcement->status }}">{{ __('announcements.states.'.$announcement->status) }}</span>
            <span class="small text-body-secondary">{{ $announcement->audience === 'company' ? __('announcements.audience_company') : $name($announcement->department_name_ar, $announcement->department_name_en) }}</span>
        </div>
        <h1 id="announcement-title" class="h4 mb-0" dir="auto">{{ $announcement->title }}</h1>
    </div>
    <div class="card-body"><div class="announcement-body" dir="auto">{!! nl2br(e($announcement->body), false) !!}</div></div>
</article>
<section class="card mb-6" aria-labelledby="announcement-history-title">
    <div class="card-header"><h2 id="announcement-history-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('announcements.history') }}</h2></div>
    <div class="card-body">
        <dl class="mb-0">
            <dt>{{ __('announcements.history_published') }}</dt>
            <dd>{{ \App\Identity\AccountName::display($announcement->creator_name_ar, $announcement->creator_name_en, $locale) }} ({{ __('announcements.roles.'.$announcement->creator_role) }}) — <span dir="ltr">{{ $damascus($announcement->published_at) }}</span></dd>
            @if($announcement->status === 'withdrawn')
                <dt>{{ __('announcements.history_withdrawn') }}</dt>
                <dd data-announcement-withdrawal>{{ \App\Identity\AccountName::display($announcement->withdrawn_by_name_ar, $announcement->withdrawn_by_name_en, $locale) }} ({{ __('announcements.roles.'.$announcement->withdrawn_by_role) }}) — <span dir="ltr">{{ $damascus($announcement->withdrawn_at) }}</span></dd>
                <dt>{{ __('announcements.field_reason') }}</dt>
                <dd dir="auto">{!! nl2br(e($announcement->withdrawal_reason), false) !!}</dd>
            @endif
        </dl>
        @if($announcement->status === 'withdrawn')
            <p class="small text-body-secondary mb-0 mt-3">{{ __('announcements.withdrawn_note') }}</p>
        @endif
    </div>
</section>
@if($canWithdraw)
    <section class="card mb-6" aria-labelledby="announcement-withdraw-title">
        <div class="card-header"><h2 id="announcement-withdraw-title" class="h5 mb-0"><i class="ti tabler-ban" aria-hidden="true"></i> {{ __('announcements.withdraw') }}</h2></div>
        <div class="card-body">
            <p>{{ __('announcements.withdraw_help') }}</p>
            <form method="post" action="{{ route($routes.'withdraw', ['id' => $announcement->id]) }}" class="d-grid gap-3" data-busy-form>
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <div>
                    <label class="form-label" for="withdraw-reason">{{ __('announcements.field_reason') }}</label>
                    <textarea class="form-control{{ $errors->has('reason') ? ' is-invalid' : '' }}" id="withdraw-reason" name="reason" rows="3" maxlength="1000" required dir="auto" @if($errors->has('reason')) aria-invalid="true" aria-describedby="withdraw-reason-error" @endif>{{ old('reason') }}</textarea>
                    @if($errors->has('reason'))<div class="invalid-feedback" id="withdraw-reason-error">{{ $errors->first('reason') }}</div>@endif
                </div>
                <div><x-vuexy-submit class="btn-danger" :label="__('announcements.withdraw')" :busy-label="__('announcements.withdrawing')" icon="ban" /></div>
            </form>
        </div>
    </section>
@endif
<section class="card mb-6" aria-labelledby="announcement-recipients-title">
    <div class="card-header"><h2 id="announcement-recipients-title" class="h5 mb-0"><i class="ti tabler-users" aria-hidden="true"></i> {{ __('announcements.recipients') }}
        <span class="small text-body-secondary" dir="ltr" data-announcement-counts>{{ $announcement->opened_count }} / {{ $announcement->recipient_count }}</span></h2></div>
    <div class="card-body">
        <p class="small text-body-secondary">{{ __('announcements.opened_help') }}</p>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th scope="col">{{ __('announcements.recipient') }}</th><th scope="col">{{ __('announcements.department') }}</th><th scope="col">{{ __('announcements.opened') }}</th></tr></thead>
                <tbody>
                @foreach($recipients as $recipient)
                    <tr data-recipient="{{ $recipient->recipient_user_id }}">
                        <td>{{ \App\Identity\AccountName::display($recipient->display_name_ar, $recipient->display_name_en, $locale) }} <span class="small text-body-secondary" dir="ltr">{{ $recipient->account_code }}</span></td>
                        <td>{{ $name($recipient->department_name_ar, $recipient->department_name_en) }}</td>
                        <td>@if($recipient->opened_at === null)<span class="badge bg-label-secondary">{{ __('announcements.not_opened') }}</span>@else<span dir="ltr">{{ $damascus($recipient->opened_at) }}</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>
@include('visa.requests._pagination', ['paginator' => $recipients])
@endsection
