@extends('staff.layout')
@php
    $catalogTitle = __('finance_recipients.title');
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $name = fn (object $row): string => (($locale === 'ar' ? $row->created_name_ar : $row->created_name_en) ?: ($row->created_name_ar ?: $row->created_name_en)) ?: __('finance_recipients.unknown_user');
    $adding = ($old['command'] ?? null) === 'add';
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('finance_recipients.title'), 'help' => __('finance_recipients.help')])
<div class="alert alert-info" role="status"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_recipients.not_sending') }}</div>
@if($outcome === 'uncertain')
    <div class="alert alert-warning" role="alert" id="finance-outcome" tabindex="-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('finance_recipients.uncertain') }}</div>
@endif
@if($errors->isNotEmpty())
    <div class="alert alert-danger" role="alert" tabindex="-1" id="finance-error-summary">
        <h2 class="h6 mb-2">{{ __('finance_recipients.errors_title') }}</h2>
        <ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        @if($errors->has('idempotency_key') || $errors->has('route'))<p class="mt-2 mb-0">{{ __('finance_recipients.stale') }} <a href="{{ route('staff.finance-recipients.index', ['lang' => $locale]) }}">{{ __('finance_recipients.reload') }}</a></p>@endif
    </div>
@endif

<div class="visa-request-grid mb-6">
    <section class="card" aria-labelledby="finance-current-title">
        <div class="card-header"><h2 id="finance-current-title" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_recipients.current') }}</h2></div>
        <div class="card-body">
            @foreach(\App\Finance\FinanceRoutes::EVENTS as $event)
                <h3 class="h6 mb-1 @if(! $loop->first) mt-5 @endif">{{ __('finance_recipients.events.'.$event) }}</h3>
                <p class="small text-body-secondary mb-2">{{ __('finance_recipients.event_help.'.$event) }}</p>
                @if($open[$event] === [])
                    <div class="alert alert-warning mb-0" role="status"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('finance_recipients.empty_warning') }}</div>
                @else
                    <ul class="list-unstyled mb-0">
                        @foreach($open[$event] as $row)
                            <li class="visa-request-file">
                                <div>
                                    <span class="d-block fw-medium text-break" dir="ltr">{{ $row->email_address }}</span>
                                    <span class="small text-body-secondary">{{ __('finance_recipients.since', ['time' => $time($row->effective_from), 'name' => $name($row)]) }}</span>
                                </div>
                                <form method="post" data-busy-form action="{{ route('staff.finance-recipients.end', ['id' => $row->id, 'lang' => $locale]) }}">
                                    @csrf
                                    <input type="hidden" name="idempotency_key" value="{{ $keys['end'][(int) $row->id] }}">
                                    <x-vuexy-submit :label="__('finance_recipients.end')" :busy-label="__('finance_recipients.ending')" icon="x" class="btn-sm" aria-describedby="finance-end-help" />
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endforeach
            <p class="form-text mt-4 mb-0" id="finance-end-help">{{ __('finance_recipients.end_help') }}</p>
        </div>
    </section>

    <section class="card" aria-labelledby="finance-add-title">
        <div class="card-header"><h2 id="finance-add-title" class="h5 mb-0"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('finance_recipients.add_title') }}</h2></div>
        <div class="card-body">
            <form method="post" data-busy-form action="{{ route('staff.finance-recipients.store', ['lang' => $locale]) }}">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $keys['add'] }}">
                <div class="mb-5">
                    <label class="form-label" for="finance-event_type">{{ __('finance_recipients.event_type') }}</label>
                    <select class="form-select @if($adding && $errors->has('event_type')) is-invalid @endif" id="finance-event_type" name="event_type" required aria-describedby="finance-event_type-error">
                        <option value="">{{ __('visa_request_ui.choose_option') }}</option>
                        @foreach(\App\Finance\FinanceRoutes::EVENTS as $event)<option value="{{ $event }}" @selected($adding && ($old['event_type'] ?? '') === $event)>{{ __('finance_recipients.events.'.$event) }}</option>@endforeach
                    </select>
                    <p id="finance-event_type-error" class="invalid-feedback d-block" @if(! ($adding && $errors->has('event_type'))) hidden @endif>@if($adding){{ $errors->first('event_type') }}@endif</p>
                </div>
                <div class="mb-5">
                    <label class="form-label" for="finance-email">{{ __('finance_recipients.email') }}</label>
                    <input class="form-control @if($adding && $errors->has('email')) is-invalid @endif" id="finance-email" name="email" type="email" maxlength="254" required dir="ltr" autocomplete="off" value="{{ $adding ? ($old['email'] ?? '') : '' }}" aria-describedby="finance-email-help finance-email-error">
                    <p id="finance-email-help" class="form-text mb-0">{{ __('finance_recipients.email_help') }}</p>
                    <p id="finance-email-error" class="invalid-feedback d-block" @if(! ($adding && $errors->has('email'))) hidden @endif>@if($adding){{ $errors->first('email') }}@endif</p>
                </div>
                <div class="visa-request-actions"><x-vuexy-submit :label="__('finance_recipients.add')" :busy-label="__('finance_recipients.adding')" icon="plus" /></div>
            </form>
        </div>
    </section>
</div>

<section class="card" aria-labelledby="finance-history-title">
    <div class="card-header visa-request-toolbar">
        <h2 id="finance-history-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('finance_recipients.history') }}</h2>
    </div>
    <div class="card-body">
        <form method="get" action="{{ route('staff.finance-recipients.index') }}" class="visa-request-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="finance-per-page">{{ __('finance_recipients.per_page') }}</label>
                <select class="form-select" id="finance-per-page" name="per_page">@foreach(\App\Finance\FinanceRoutes::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $perPage)>{{ $size }}</option>@endforeach</select>
            </div>
            <button class="btn btn-outline-primary" type="submit">{{ __('finance_recipients.apply') }}</button>
        </form>
        @include('finance.recipients._history', ['paginator' => $history, 'withDepartment' => false])
        @include('visa.requests._pagination', ['paginator' => $history])
    </div>
</section>
@endsection
