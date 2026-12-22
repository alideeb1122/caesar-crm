@extends('staff.layout')
{{-- The reviewed escalation: only the English copy and the files chosen here leave the CRM, once, through the ticket flow. --}}
@php
    $catalogTitle = __('argo_reports.escalate_title');
    $english = fn (string $text): string => \App\Argo\ArgoEnglish::is($text) ? $text : '';
    $selected = array_map(strval(...), array_filter(is_array(old('attachments')) ? old('attachments') : [], is_scalar(...)));
    $closed = $report->ticket_reference !== null || $report->status === 'resolved';
    $described = fn (string $field): string => 'argo-escalate-'.$field.'-help'.($errors->has($field) ? ' argo-escalate-'.$field.'-error' : '');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading">
    <div><h1>{{ __('argo_reports.escalate_title') }} · <span dir="ltr">{{ $report->reference }}</span></h1><p>{{ __('argo_reports.escalate_help') }}</p></div>
    <div class="argo-heading-actions"><a class="btn btn-label-secondary" href="{{ route('staff.argo.reports.show', ['reference' => $report->reference, 'lang' => $locale]) }}"><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('argo_reports.back_report') }}</a></div>
</div>
@if($errors->has('form'))<div class="alert alert-danger" role="alert">{{ $errors->first('form') }}</div>@endif
@if($errors->has('send'))<div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->get('send') as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
@if(! $closed && ! $readiness['ready'])
    <div class="alert alert-warning" role="alert" data-argo-not-ready>
        <h2 class="h6 mb-2"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('argo.not_ready_title') }}</h2>
        <ul class="mb-2">@foreach($readiness['reasons'] as $reason)<li data-argo-reason="{{ $reason }}">{{ __('argo.not_ready.'.$reason, ['domain' => config('argo.mail.domain')]) }}</li>@endforeach</ul>
        <a class="btn btn-sm btn-label-primary" href="{{ route('staff.argo.settings', ['lang' => $locale]) }}">{{ __('argo.open_settings') }}</a>
    </div>
@endif
<div class="visa-request-grid mb-6">
    <section class="card" aria-labelledby="argo-escalate-original">
        <div class="card-header"><h2 id="argo-escalate-original" class="h5 mb-0"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('argo_reports.original') }}</h2></div>
        <div class="card-body">
            <p class="fw-medium" dir="auto">{{ $report->title }}</p>
            @include('argo.reports._content', ['fileRoute' => 'staff.argo.reports.file'])
        </div>
    </section>
    <section class="card" aria-labelledby="argo-escalate-copy">
        <div class="card-header"><h2 id="argo-escalate-copy" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo_reports.english_copy') }}</h2></div>
        <div class="card-body">
            @if($closed)
                <p class="mb-0" data-argo-escalate-closed>{{ __($report->ticket_reference !== null ? 'argo_reports.already_escalated' : 'argo_reports.already_resolved') }}
                    @if($report->ticket_reference !== null)<a href="{{ route('staff.argo.show', ['reference' => $report->ticket_reference, 'lang' => $locale]) }}" dir="ltr">{{ $report->ticket_reference }}</a>@endif</p>
            @else
                <form method="post" action="{{ route('staff.argo.reports.escalate', ['reference' => $report->reference]) }}" class="d-grid gap-4" data-busy-form data-argo-escalate-form>
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <div>
                        <label class="form-label" for="argo-escalate-title">{{ __('argo_reports.english_title') }}</label>
                        <input @class(['form-control', 'is-invalid' => $errors->has('title')]) id="argo-escalate-title" name="title" maxlength="{{ \App\Argo\ArgoTickets::TITLE_MAX }}" required lang="en" dir="ltr" value="{{ old('title', $english($report->title)) }}" aria-describedby="{{ $described('title') }}" @if($errors->has('title')) aria-invalid="true" @endif>
                        <div class="form-text" id="argo-escalate-title-help">{{ __('argo_reports.english_help') }}</div>
                        @if($errors->has('title'))<div class="invalid-feedback" id="argo-escalate-title-error">{{ $errors->first('title') }}</div>@endif
                    </div>
                    <div>
                        <label class="form-label" for="argo-escalate-description">{{ __('argo_reports.english_description') }}</label>
                        <textarea @class(['form-control', 'is-invalid' => $errors->has('description')]) id="argo-escalate-description" name="description" rows="8" maxlength="{{ \App\Argo\ArgoTickets::DESCRIPTION_MAX }}" required lang="en" dir="ltr" aria-describedby="{{ $described('description') }}" @if($errors->has('description')) aria-invalid="true" @endif>{{ old('description', $english($report->description)) }}</textarea>
                        <div class="form-text" id="argo-escalate-description-help">{{ __('argo_reports.english_help') }}</div>
                        @if($errors->has('description'))<div class="invalid-feedback" id="argo-escalate-description-error">{{ $errors->first('description') }}</div>@endif
                    </div>
                    @if($report->attachments !== [])
                        <fieldset aria-describedby="argo-escalate-attachments-help">
                            <legend class="form-label">{{ __('argo_reports.choose_files') }}</legend>
                            @foreach($report->attachments as $file)
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="attachments[]" id="argo-escalate-file-{{ $file->id }}" value="{{ $file->id }}" @checked(in_array((string) $file->id, $selected, true))>
                                    <label class="form-check-label text-break" for="argo-escalate-file-{{ $file->id }}" dir="auto">{{ $file->original_name }}</label>
                                </div>
                            @endforeach
                            <div class="form-text" id="argo-escalate-attachments-help">{{ __('argo_reports.choose_files_help') }}</div>
                            @if($errors->has('attachments'))<p class="text-danger small mb-0" role="alert">{{ $errors->first('attachments') }}</p>@endif
                        </fieldset>
                    @endif
                    <div>
                        <div class="form-check">
                            <input @class(['form-check-input', 'is-invalid' => $errors->has('reviewed')]) type="checkbox" name="reviewed" id="argo-escalate-reviewed" value="1" required @if($errors->has('reviewed')) aria-invalid="true" aria-describedby="argo-escalate-reviewed-error" @endif>
                            <label class="form-check-label" for="argo-escalate-reviewed">{{ __('argo_reports.reviewed') }}</label>
                        </div>
                        @if($errors->has('reviewed'))<p class="text-danger small mb-0" id="argo-escalate-reviewed-error" role="alert">{{ $errors->first('reviewed') }}</p>@endif
                    </div>
                    @if($readiness['ready'])
                        <div class="alert alert-info mb-0" role="note" data-argo-send-note>
                            <p class="mb-1"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo.send_note', ['email' => $readiness['mailbox']['identity']]) }}</p>
                            <p class="mb-0 small">{{ __('argo.recipients_label') }}: <span dir="ltr">{{ implode(', ', $readiness['recipients']) }}</span></p>
                        </div>
                        <div><x-vuexy-submit :label="__('argo.submit')" :busy-label="__('argo.submitting')" icon="mail" /></div>
                    @else
                        <div><button class="btn btn-primary" type="submit" disabled><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo.submit') }}</button></div>
                    @endif
                </form>
            @endif
        </div>
    </section>
</div>
@endsection
