@extends('staff.layout')
{{-- The department's Argo recipients and the head's own mailbox link; the mailbox password is never rendered back. --}}
@php
    $catalogTitle = __('argo.settings.title');
    $time = fn (?string $value): string => $value === null ? '' : \App\Argo\ArgoTickets::local($value);
    $name = fn (object $row, string $who): string => \App\Identity\AccountName::display($row->{$who.'_name_ar'}, $row->{$who.'_name_en'}, $locale) ?: __('argo.recipients.unknown_user');
    $form = session('argo_form');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading"><div><h1>{{ __('argo.settings.title') }}</h1><p>{{ __('argo.settings.help') }}</p></div>
    <div class="argo-heading-actions"><a class="btn btn-label-secondary" href="{{ route('staff.argo.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('argo.back') }}</a></div>
</div>
<div class="visa-request-grid mb-6">
    <section class="card" aria-labelledby="argo-mailbox-title" data-argo-mailbox="{{ $mailbox['usable'] ? 'usable' : ($mailbox['linked'] === null ? 'none' : 'stale') }}">
        <div class="card-header"><h2 id="argo-mailbox-title" class="h5 mb-0"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('argo.mailbox.title') }}</h2></div>
        <div class="card-body">
            <p class="small">{{ __('argo.mailbox.help', ['host' => config('argo.mail.host')]) }}</p>
            @if(! $mailbox['enabled'])<div class="alert alert-warning" role="status" data-argo-mail-disabled>{{ __('argo.mailbox.disabled') }}</div>@endif
            @if(! $mailbox['corporate'])<div class="alert alert-warning" role="status">{{ __('argo.mailbox.identity_missing', ['domain' => config('argo.mail.domain')]) }}</div>@endif
            <p class="mb-2" role="status">
                @if($mailbox['usable']){{ __('argo.mailbox.state_connected', ['time' => $time($mailbox['connected_at'])]) }}
                @elseif($mailbox['linked'] !== null){{ __('argo.mailbox.state_changed') }}
                @else{{ __('argo.mailbox.state_none') }}@endif
            </p>
            <form method="post" action="{{ route('staff.argo.mailbox.connect') }}" data-busy-form autocomplete="off" class="mb-4" data-argo-connect>
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <div class="mb-4">
                    <label class="form-label" for="argo-mailbox-username">{{ __('argo.mailbox.username') }}</label>
                    <input class="form-control" id="argo-mailbox-username" type="text" value="{{ $mailbox['identity'] }}" readonly dir="ltr" aria-describedby="argo-mailbox-username-help">
                    <p class="form-text mb-0" id="argo-mailbox-username-help">{{ __('argo.mailbox.username_help') }}</p>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="argo-mailbox-password">{{ __('argo.mailbox.password') }}</label>
                    <input class="form-control @if($errors->has('mailbox_password')) is-invalid @endif" id="argo-mailbox-password" name="mailbox_password" type="password" required maxlength="{{ \App\Argo\ArgoMailboxes::SECRET_MAX }}" autocomplete="new-password" dir="ltr" aria-describedby="argo-mailbox-password-help" @disabled(! $mailbox['enabled'] || ! $mailbox['corporate'])>
                    <p class="form-text mb-0" id="argo-mailbox-password-help">{{ __('argo.mailbox.password_help') }}</p>
                </div>
                @if($mailbox['enabled'] && $mailbox['corporate'])
                    <x-vuexy-submit :label="__($mailbox['linked'] === null ? 'argo.mailbox.connect' : 'argo.mailbox.reconnect')" :busy-label="__('argo.mailbox.connecting')" icon="plug-connected" />
                @endif
            </form>
            @if($mailbox['linked'] !== null)
                <form method="post" action="{{ route('staff.argo.mailbox.disconnect') }}" data-busy-form data-argo-disconnect>
                    @csrf<input type="hidden" name="lang" value="{{ $locale }}">
                    <x-vuexy-submit :label="__('argo.mailbox.disconnect')" :busy-label="__('argo.mailbox.disconnecting')" icon="x" class="btn-label-secondary" />
                </form>
            @endif
        </div>
    </section>
    <section class="card" aria-labelledby="argo-recipients-title" data-argo-recipients>
        <div class="card-header"><h2 id="argo-recipients-title" class="h5 mb-0"><i class="ti tabler-users" aria-hidden="true"></i> {{ __('argo.recipients.title') }}</h2></div>
        <div class="card-body">
            <p class="small">{{ __('argo.recipients.help') }}</p>
            <h3 class="h6">{{ __('argo.recipients.current') }}</h3>
            @if($open === [])
                <div class="alert alert-warning" role="status">{{ __('argo.recipients.empty') }}</div>
            @else
                <ul class="list-unstyled mb-4">
                    @foreach($open as $row)
                        <li class="visa-request-file" data-argo-recipient="{{ $row->email_address }}">
                            <div><span class="d-block fw-medium text-break" dir="ltr">{{ $row->email_address }}</span>
                                <span class="small text-body-secondary">{{ __('argo.recipients.since', ['time' => $time($row->effective_from), 'name' => $name($row, 'created')]) }}</span></div>
                            <form method="post" data-busy-form action="{{ route('staff.argo.recipients.end', ['id' => $row->id]) }}">
                                @csrf<input type="hidden" name="lang" value="{{ $locale }}"><input type="hidden" name="idempotency_key" value="{{ $keys['end'] }}">
                                <x-vuexy-submit :label="__('argo.recipients.end')" :busy-label="__('argo.recipients.ending')" icon="x" class="btn-sm" />
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
            <h3 class="h6">{{ __('argo.recipients.add_title') }}</h3>
            <form method="post" data-busy-form action="{{ route('staff.argo.recipients.store') }}">
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <input type="hidden" name="idempotency_key" value="{{ $keys['add'] }}">
                <div class="mb-4">
                    <label class="form-label" for="argo-recipient-email">{{ __('argo.recipients.email') }}</label>
                    <input class="form-control @if($form === 'add' && $errors->has('email')) is-invalid @endif" id="argo-recipient-email" name="email" type="email" maxlength="254" required dir="ltr" autocomplete="off">
                </div>
                <x-vuexy-submit :label="__('argo.recipients.add')" :busy-label="__('argo.recipients.adding')" icon="plus" />
            </form>
        </div>
    </section>
</div>
<section class="card" aria-labelledby="argo-history-title">
    <div class="card-header visa-request-toolbar"><h2 id="argo-history-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('argo.recipients.history') }}</h2></div>
    <div class="card-body">
        <form method="get" action="{{ route('staff.argo.settings') }}" class="visa-request-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div><label class="form-label" for="argo-per-page">{{ __('argo.recipients.per_page') }}</label>
                <select class="form-select" id="argo-per-page" name="per_page">@foreach(\App\Argo\ArgoRecipients::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $perPage)>{{ $size }}</option>@endforeach</select></div>
            <button class="btn btn-outline-primary" type="submit">{{ __('argo.recipients.apply') }}</button>
        </form>
        @if($history->isEmpty())
            <p class="mb-0" role="status">{{ __('argo.recipients.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('argo.recipients.history') }}</caption>
                    <thead><tr><th scope="col">{{ __('argo.recipients.email') }}</th><th scope="col">{{ __('argo.recipients.from') }}</th><th scope="col">{{ __('argo.recipients.until') }}</th></tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($history as $row)
                        <tr>
                            <td data-label="{{ __('argo.recipients.email') }}"><span dir="ltr" class="text-break">{{ $row->email_address }}</span></td>
                            <td data-label="{{ __('argo.recipients.from') }}"><span dir="ltr">{{ $time($row->effective_from) }}</span> · {{ $name($row, 'created') }}</td>
                            <td data-label="{{ __('argo.recipients.until') }}">@if($row->effective_until === null)<span class="badge bg-label-success">{{ __('argo.recipients.open_now') }}</span>@else<span dir="ltr">{{ $time($row->effective_until) }}</span> · {{ $name($row, 'ended') }}@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @include('visa.requests._pagination', ['paginator' => $history])
    </div>
</section>
@endsection
