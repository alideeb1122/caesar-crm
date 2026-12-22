@extends('staff.layout')
{{-- One employee report for a head: the text, every answer, the response form and the way to the reviewed escalation. --}}
@php
    $catalogTitle = $report->reference;
    $chosen = in_array(old('kind'), \App\Argo\ArgoReports::RESPONSES, true) ? old('kind') : 'reply';
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading">
    <div><h1><span dir="ltr">{{ $report->reference }}</span> · <span dir="auto">{{ $report->title }}</span></h1><p>{{ __('argo_reports.handle_help') }}</p></div>
    <div class="argo-heading-actions"><a class="btn btn-label-secondary" href="{{ route('staff.argo.reports.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('argo_reports.back_inbox') }}</a></div>
</div>
@if($errors->has('form'))<div class="alert alert-danger" role="alert">{{ $errors->first('form') }}</div>@endif
<div class="visa-request-grid mb-6">
    <section class="card" aria-labelledby="argo-report-detail-title">
        <div class="card-header"><h2 id="argo-report-detail-title" class="h5 mb-0"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('argo_reports.detail') }}</h2></div>
        <div class="card-body">
            <dl class="argo-facts">
                <dt>{{ __('argo.status') }}</dt><dd>@include('argo.reports._status', ['status' => $report->status])</dd>
                <dt>{{ __('argo_reports.submitter') }}</dt><dd>{{ \App\Identity\AccountName::display($report->submitter_ar, $report->submitter_en, $locale) }}</dd>
                <dt>{{ __('argo_reports.submitted_at') }}</dt><dd><span dir="ltr">{{ \App\Argo\ArgoTickets::local($report->submitted_at) }}</span></dd>
                @if($report->ticket_reference !== null)<dt>{{ __('argo_reports.ticket') }}</dt><dd><a href="{{ route('staff.argo.show', ['reference' => $report->ticket_reference, 'lang' => $locale]) }}" dir="ltr" data-argo-report-ticket>{{ $report->ticket_reference }}</a></dd>@endif
            </dl>
            @include('argo.reports._content', ['fileRoute' => 'staff.argo.reports.file'])
        </div>
    </section>
    <section class="card" aria-labelledby="argo-report-respond-title">
        <div class="card-header"><h2 id="argo-report-respond-title" class="h5 mb-0"><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('argo_reports.respond') }}</h2></div>
        <div class="card-body">
            @if($report->status === 'resolved')
                <p class="mb-0 text-body-secondary" data-argo-report-resolved>{{ __('argo_reports.already_resolved') }}</p>
            @else
                <form method="post" action="{{ route('staff.argo.reports.respond', ['reference' => $report->reference]) }}" data-busy-form data-argo-report-respond>
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <fieldset class="mb-4">
                        <legend class="form-label">{{ __('argo_reports.kind') }}</legend>
                        @foreach(\App\Argo\ArgoReports::RESPONSES as $kind)
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="radio" name="kind" id="argo-report-kind-{{ $kind }}" value="{{ $kind }}" aria-describedby="argo-report-kind-{{ $kind }}-help" @checked($chosen === $kind)>
                                <label class="form-check-label" for="argo-report-kind-{{ $kind }}">{{ __('argo_reports.kinds.'.$kind) }}</label>
                                <div class="form-text" id="argo-report-kind-{{ $kind }}-help">{{ __('argo_reports.kind_help.'.$kind) }}</div>
                            </div>
                        @endforeach
                        @if($errors->has('kind'))<p class="text-danger small mb-0" role="alert">{{ $errors->first('kind') }}</p>@endif
                    </fieldset>
                    <div class="mb-4">
                        <label class="form-label" for="argo-report-body">{{ __('argo_reports.body') }}</label>
                        <textarea @class(['form-control', 'is-invalid' => $errors->has('body')]) id="argo-report-body" name="body" rows="5" maxlength="{{ \App\Argo\ArgoReports::BODY_MAX }}" required dir="auto" @if($errors->has('body')) aria-invalid="true" aria-describedby="argo-report-body-error" @endif>{{ old('body') }}</textarea>
                        @if($errors->has('body'))<div class="invalid-feedback" id="argo-report-body-error">{{ $errors->first('body') }}</div>@endif
                    </div>
                    <x-vuexy-submit :label="__('argo_reports.save_response')" :busy-label="__('argo_reports.saving_response')" icon="circle-check" />
                </form>
                @if($report->ticket_reference === null)
                    <hr class="my-5">
                    <h3 class="h6">{{ __('argo_reports.escalate_title') }}</h3>
                    <p class="small text-body-secondary">{{ __('argo_reports.escalate_hint') }}</p>
                    <a class="btn btn-outline-primary" href="{{ route('staff.argo.reports.review', ['reference' => $report->reference, 'lang' => $locale]) }}" data-argo-report-escalate-link><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo_reports.review_open') }}</a>
                @endif
            @endif
        </div>
    </section>
</div>
@include('argo.reports._messages')
@endsection
