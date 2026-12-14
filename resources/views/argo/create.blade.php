@extends('staff.layout')
{{-- Compose and send one Argo ticket; ArgoTickets::create re-checks readiness and refuses before storing any file. --}}
@php
    $catalogTitle = __('argo.new_title');
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $described = fn (string $field, string $help): string => $help.($errors->has($field) ? ' argo-'.$field.'-error' : '');
    $max = \App\Argo\ArgoTickets::MAX_FILES;
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading"><div><h1>{{ __('argo.new_title') }}</h1><p>{{ __('argo.help') }}</p></div>
    <div class="argo-heading-actions"><a class="btn btn-label-secondary" href="{{ route('staff.argo.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('argo.back') }}</a></div>
</div>
@if($errors->has('form'))<div class="alert alert-danger" role="alert">{{ $errors->first('form') }}</div>@endif
@if(! $readiness['ready'])
    <div class="alert alert-warning" role="alert" data-argo-not-ready>
        <h2 class="h6 mb-2"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('argo.not_ready_title') }}</h2>
        <ul class="mb-2">@foreach($readiness['reasons'] as $reason)<li data-argo-reason="{{ $reason }}">{{ __('argo.not_ready.'.$reason, ['domain' => config('argo.mail.domain')]) }}</li>@endforeach</ul>
        <a class="btn btn-sm btn-label-primary" href="{{ route('staff.argo.settings', ['lang' => $locale]) }}">{{ __('argo.open_settings') }}</a>
    </div>
@endif
<section class="card mb-6" aria-labelledby="argo-form-title">
    <div class="card-header"><h2 id="argo-form-title" class="h5 mb-0"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('argo.new') }}</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('staff.argo.store') }}" enctype="multipart/form-data" class="d-grid gap-4" data-busy-form data-argo-form>
            @csrf
            <input type="hidden" name="lang" value="{{ $locale }}">
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            <div>
                <label class="form-label" for="argo-title">{{ __('argo.fields.title') }}</label>
                <input class="form-control{{ $invalid('title') }}" id="argo-title" name="title" maxlength="{{ \App\Argo\ArgoTickets::TITLE_MAX }}" required dir="auto" value="{{ old('title') }}" aria-describedby="{{ $described('title', 'argo-title-help') }}" @if($errors->has('title')) aria-invalid="true" @endif>
                <div class="form-text" id="argo-title-help">{{ __('argo.title_help') }}</div>
                @if($errors->has('title'))<div class="invalid-feedback" id="argo-title-error">{{ $errors->first('title') }}</div>@endif
            </div>
            <div>
                <label class="form-label" for="argo-description">{{ __('argo.fields.description') }}</label>
                <textarea class="form-control{{ $invalid('description') }}" id="argo-description" name="description" rows="7" maxlength="{{ \App\Argo\ArgoTickets::DESCRIPTION_MAX }}" required dir="auto" aria-describedby="{{ $described('description', 'argo-description-help') }}" @if($errors->has('description')) aria-invalid="true" @endif>{{ old('description') }}</textarea>
                <div class="form-text" id="argo-description-help">{{ __('argo.description_help') }}</div>
                @if($errors->has('description'))<div class="invalid-feedback" id="argo-description-error">{{ $errors->first('description') }}</div>@endif
            </div>
            <div>
                <label class="form-label" for="argo-attachments">{{ __('argo.fields.attachments') }}</label>
                <input class="form-control{{ $invalid('attachments') }}" type="file" id="argo-attachments" name="attachments[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx,.pptx" aria-describedby="{{ $described('attachments', 'argo-attachments-help') }}" @if($errors->has('attachments')) aria-invalid="true" @endif>
                <div class="form-text" id="argo-attachments-help">{{ __('argo.attachments_help', ['max' => $max]) }}</div>
                @if($errors->has('attachments'))<div class="invalid-feedback" id="argo-attachments-error">{{ $errors->first('attachments') }}</div>@endif
            </div>
            @if($readiness['ready'])
                <div class="alert alert-info mb-0" role="note" data-argo-send-note>
                    <p class="mb-1"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo.send_note', ['email' => $readiness['mailbox']['identity']]) }}</p>
                    <p class="mb-0 small">{{ __('argo.recipients_label') }}: <span dir="ltr">{{ implode(', ', $readiness['recipients']) }}</span></p>
                </div>
                <div><x-vuexy-submit :label="__('argo.submit')" :busy-label="__('argo.submitting')" icon="mail" /></div>
            @else
                <div><button class="btn btn-primary" type="submit" disabled aria-describedby="argo-not-ready-help"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo.submit') }}</button>
                    <p class="form-text mb-0" id="argo-not-ready-help">{{ __('argo.not_ready_title') }}</p></div>
            @endif
        </form>
    </div>
</section>
@endsection
