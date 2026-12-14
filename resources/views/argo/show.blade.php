@extends('staff.layout')
{{-- One ticket from ArgoTickets::show: content, files, manual status and the separate SMTP and Sent-copy outcomes. --}}
@php
    $catalogTitle = $ticket->reference;
    $name = fn (?string $ar, ?string $en): string => \App\Identity\AccountName::display($ar, $en, $locale);
    $kb = fn (int $bytes): string => number_format(max(1, (int) ceil($bytes / 1024))).' KB';
    $retryable = in_array($ticket->smtp, ['pending', 'failed'], true) || ($ticket->smtp === 'accepted' && in_array($ticket->copy, ['pending', 'failed', 'unknown'], true));
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading">
    <div><h1><span dir="ltr">{{ $ticket->reference }}</span> · <span dir="auto">{{ $ticket->title }}</span></h1><p>{{ __('argo.detail') }}</p></div>
    <div class="argo-heading-actions"><a class="btn btn-label-secondary" href="{{ route('staff.argo.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('argo.back') }}</a></div>
</div>
@if($errors->has('form'))<div class="alert alert-danger" role="alert">{{ $errors->first('form') }}</div>@endif
<div class="visa-request-grid mb-6">
    <section class="card" aria-labelledby="argo-detail-title">
        <div class="card-header"><h2 id="argo-detail-title" class="h5 mb-0"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('argo.detail') }}</h2></div>
        <div class="card-body">
            <dl class="argo-facts">
                <dt>{{ __('argo.status') }}</dt>
                <dd>@include('argo._status', ['status' => $ticket->status])@if($ticket->overdue) <span class="badge argo-overdue" data-argo-overdue><i class="ti tabler-clock" aria-hidden="true"></i> {{ __('argo.follow_up') }}</span>@endif</dd>
                <dt>{{ __('argo.submitter') }}</dt><dd>{{ $name($ticket->submitter_ar, $ticket->submitter_en) }}</dd>
                <dt>{{ __('argo.submitted_at') }}</dt><dd><span dir="ltr">{{ \App\Argo\ArgoTickets::local($ticket->submitted_at) }}</span></dd>
            </dl>
            @if($ticket->status_changed_at !== null)
                <p class="small text-body-secondary" data-argo-changed>{{ __('argo.changed_by', ['time' => \App\Argo\ArgoTickets::local($ticket->status_changed_at), 'name' => $name($ticket->changed_ar, $ticket->changed_en)]) }}</p>
            @endif
            <h3 class="h6 mt-4">{{ __('argo.description') }}</h3>
            <p class="argo-description" dir="auto">{{ $ticket->description }}</p>
            <h3 class="h6 mt-4">{{ __('argo.attachments') }}</h3>
            @if($ticket->attachments === [])
                <p class="text-body-secondary mb-0">{{ __('argo.no_attachments') }}</p>
            @else
                <ul class="list-unstyled mb-0">
                    @foreach($ticket->attachments as $file)
                        <li class="visa-request-file"><a href="{{ route('staff.argo.file', ['reference' => $ticket->reference, 'id' => $file->id, 'lang' => $locale]) }}" data-argo-file><i class="ti tabler-folder" aria-hidden="true"></i> <span dir="auto" class="text-break">{{ $file->original_name }}</span></a> <span class="small text-body-secondary" dir="ltr">{{ $kb((int) $file->size_bytes) }}</span></li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
    <section class="card" aria-labelledby="argo-status-title">
        <div class="card-header"><h2 id="argo-status-title" class="h5 mb-0"><i class="ti tabler-adjustments-horizontal" aria-hidden="true"></i> {{ __('argo.set_status') }}</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('staff.argo.status', ['reference' => $ticket->reference]) }}" data-busy-form data-argo-status-form>
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <fieldset class="mb-4">
                    <legend class="form-label">{{ __('argo.status') }}</legend>
                    @foreach(\App\Argo\ArgoTickets::STATUSES as $status)
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="status" id="argo-status-{{ $status }}" value="{{ $status }}" @checked($ticket->status === $status)>
                            <label class="form-check-label" for="argo-status-{{ $status }}">{{ __('argo.statuses.'.$status) }}</label>
                        </div>
                    @endforeach
                </fieldset>
                <x-vuexy-submit :label="__('argo.save_status')" :busy-label="__('argo.saving_status')" icon="circle-check" />
            </form>
        </div>
    </section>
</div>
<section class="card mb-6" aria-labelledby="argo-mail-title" data-argo-mail>
    <div class="card-header"><h2 id="argo-mail-title" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo.mail_title') }}</h2></div>
    <div class="card-body">
        @if($ticket->sender_email !== null)
            <dl class="argo-facts mb-4">
                <dt>{{ __('argo.mail_from') }}</dt><dd><span dir="ltr">{{ $ticket->sender_email }}</span></dd>
                <dt>{{ __('argo.mail_to') }}</dt><dd><span dir="ltr" class="text-break">{{ implode(', ', $ticket->recipients) }}</span></dd>
            </dl>
        @endif
        <div class="argo-outcomes">
            <div class="argo-outcome" data-argo-outcome="smtp" data-state="{{ $ticket->smtp }}">
                <h3 class="h6 mb-1">{{ __('argo.smtp_label') }}</h3>
                <p class="mb-1 fw-medium">{{ __('argo.smtp.'.$ticket->smtp) }}</p>
                @if(in_array($ticket->smtp, ['accepted', 'failed', 'unknown'], true))<p class="small mb-1">{{ __('argo.smtp_help.'.$ticket->smtp) }}</p>@endif
                @if($ticket->smtp_error !== null && $ticket->smtp !== 'accepted')<p class="small text-body-secondary mb-1">{{ __('argo.reason', ['reason' => __('argo.errors.'.$ticket->smtp_error)]) }}</p>@endif
                <p class="small text-body-secondary mb-2">{{ __('argo.attempts', ['count' => (int) $ticket->smtp_attempts]) }}</p>
                @if($ticket->can_resend)
                    <form method="post" action="{{ route('staff.argo.resend', ['reference' => $ticket->reference]) }}" data-busy-form data-argo-resend>
                        @csrf<input type="hidden" name="lang" value="{{ $locale }}">
                        <x-vuexy-submit :label="__('argo.resend')" :busy-label="__('argo.resending')" icon="mail" class="btn-sm" />
                    </form>
                @endif
            </div>
            <div class="argo-outcome" data-argo-outcome="copy" data-state="{{ $ticket->copy ?? 'none' }}">
                <h3 class="h6 mb-1">{{ __('argo.copy_label') }}</h3>
                <p class="mb-1 fw-medium">{{ __('argo.copy.'.($ticket->copy ?? 'none')) }}</p>
                @if(in_array($ticket->copy, ['failed', 'unknown'], true))<p class="small mb-1">{{ __('argo.copy_help.'.$ticket->copy) }}</p>@endif
                @if($ticket->copy_error !== null && $ticket->copy !== 'saved')<p class="small text-body-secondary mb-1">{{ __('argo.reason', ['reason' => __('argo.errors.'.$ticket->copy_error)]) }}</p>@endif
                @if($ticket->copy !== null)<p class="small text-body-secondary mb-2">{{ __('argo.attempts', ['count' => (int) $ticket->copy_attempts]) }}</p>@endif
                @if($ticket->can_save_copy)
                    <form method="post" action="{{ route('staff.argo.sent-copy', ['reference' => $ticket->reference]) }}" data-busy-form data-argo-save-copy>
                        @csrf<input type="hidden" name="lang" value="{{ $locale }}">
                        <x-vuexy-submit :label="__('argo.save_copy')" :busy-label="__('argo.saving_copy')" icon="folder" class="btn-sm" />
                    </form>
                @endif
            </div>
        </div>
        @if(! $ticket->mine && $retryable)<p class="small text-body-secondary mt-3 mb-0" data-argo-only-sender>{{ __('argo.only_sender') }}</p>@endif
    </div>
</section>
@endsection
