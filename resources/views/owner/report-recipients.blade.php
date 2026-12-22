@extends('owner.layout')
@section('content')
{{-- CRM-V5-22: the additional recipients of report mails, from ReportRecipients::page. Changes apply from the next report; nothing is sent here. --}}
@include('finance.delivery._assets')
@php
    $colors = ['delivered' => 'success', 'failed' => 'danger'];
    $actions = ['active' => ['disable' => 'ban', 'remove' => 'trash'], 'disabled' => ['enable' => 'circle-check', 'remove' => 'trash']];
@endphp
<div class="page-heading"><div><h1>{{ __('report_recipients.title') }}</h1><p>{{ __('report_recipients.help') }}</p></div></div>
@if(session('status'))<div class="alert alert-success" role="status" data-report-recipients-status>{{ session('status') }}</div>@endif
<section class="card mb-6" aria-labelledby="report-owner-title" data-report-owner>
    <div class="card-body">
        <h2 id="report-owner-title" class="h5"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('report_recipients.owner_title') }}</h2>
        @if($page['verified'])
            <p class="mb-1"><bdi dir="ltr" class="fw-medium">{{ $page['owner'] }}</bdi> <span class="badge bg-label-success">{{ __('report_recipients.always') }}</span></p>
        @else
            <p class="mb-1 text-warning-emphasis" role="status" data-report-owner-unverified>{{ __('report_recipients.owner_unverified') }}</p>
        @endif
        <p class="mb-0 small text-body-secondary">{{ __('report_recipients.owner_help') }}</p>
    </div>
</section>
<section class="card mb-6" aria-labelledby="report-recipient-add-title">
    <div class="card-body">
        <h2 id="report-recipient-add-title" class="h5">{{ __('report_recipients.add_title') }}</h2>
        <form method="post" action="{{ route('owner.report-recipients.store') }}" class="d-flex flex-wrap align-items-end gap-3" data-busy-form data-report-recipient-form>
            @csrf
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="flex-grow-1">
                <label class="form-label" for="report-recipient-email">{{ __('report_recipients.email') }}</label>
                <input class="form-control{{ $errors->has('email') ? ' is-invalid' : '' }}" id="report-recipient-email" name="email" type="email" maxlength="254" required dir="ltr" autocomplete="off"
                    value="{{ old('email') }}" aria-describedby="report-recipient-help{{ $errors->has('email') ? ' report-recipient-error' : '' }}" @if($errors->has('email')) aria-invalid="true" @endif>
                @if($errors->has('email'))<div class="invalid-feedback" id="report-recipient-error" role="alert">{{ $errors->first('email') }}</div>@endif
            </div>
            <x-vuexy-submit :label="__('report_recipients.add')" :busy-label="__('report_recipients.adding')" icon="plus" />
        </form>
        <p class="form-text mb-0" id="report-recipient-help">{{ __('report_recipients.add_help', ['max' => \App\ReportRecipients\ReportRecipients::MAX]) }}</p>
    </div>
</section>
<section class="card mb-6" aria-labelledby="report-recipients-title" data-report-recipients>
    <div class="card-header"><h2 id="report-recipients-title" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('report_recipients.list_title') }}</h2></div>
    <div class="card-body">
        @if($page['recipients'] === [])
            <x-motion-scene />
            <p class="mb-0 text-body-secondary" role="status" data-report-recipients-empty>{{ __('report_recipients.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr>
                        <th scope="col">{{ __('report_recipients.email') }}</th><th scope="col">{{ __('report_recipients.status') }}</th>
                        <th scope="col">{{ __('report_recipients.last') }}</th><th scope="col">{{ __('report_recipients.actions_title') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach($page['recipients'] as $recipient)
                        <tr data-report-recipient="{{ $recipient->id }}" data-report-recipient-status="{{ $recipient->status }}">
                            <td><bdi dir="ltr" class="text-break">{{ $recipient->email_address }}</bdi></td>
                            <td><span class="badge bg-label-{{ $recipient->status === 'active' ? 'success' : 'secondary' }}">{{ __('report_recipients.statuses.'.$recipient->status) }}</span></td>
                            <td>
                                @if($recipient->last_state === null)
                                    <span class="text-body-secondary">{{ __('report_recipients.never') }}</span>
                                @else
                                    <span class="badge bg-label-{{ $colors[$recipient->last_state] ?? 'warning' }}" data-report-recipient-last="{{ $recipient->last_state }}">{{ __('department_reports.delivery.'.$recipient->last_state) }}</span>
                                    @if($recipient->attempted_at !== null)<span class="small text-body-secondary" dir="ltr">{{ \App\Attendance\AttendanceToday::local($recipient->attempted_at) }}</span>@endif
                                    @if($recipient->delivery_error !== null)<div class="small text-body-secondary">{{ __('department_reports.errors.'.$recipient->delivery_error) }}</div>@endif
                                @endif
                            </td>
                            <td><div class="d-flex flex-wrap gap-2">
                                @foreach($actions[$recipient->status] as $action => $icon)
                                    <form method="post" action="{{ route('owner.report-recipients.change', ['id' => $recipient->id, 'command' => $action]) }}" data-busy-form>
                                        @csrf
                                        <input type="hidden" name="lang" value="{{ $locale }}">
                                        <button class="btn btn-sm btn-label-{{ $action === 'remove' ? 'danger' : 'secondary' }}" type="submit"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i>{{ __('report_recipients.actions.'.$action) }}<span class="visually-hidden">: {{ $recipient->email_address }}</span></button>
                                    </form>
                                @endforeach
                            </div></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
@endsection
