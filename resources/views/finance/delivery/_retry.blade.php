{{--
    Manual resend card (D-186/D-187). Everything shown is read from the server when the page loads (FinanceDeliveryReads);
    the button is only offered when a resend looks possible, and the command rechecks role, scope and state when posted.
    Without JavaScript the button stays disabled: the form has no action and no submit button, so it can never navigate.
--}}
@php
    $phase = $retry['phase'];
    $phaseColors = ['eligible' => 'warning', 'waiting' => 'info', 'processing' => 'info', 'busy' => 'info', 'delivered' => 'success'];
    $phaseIcons = ['eligible' => 'alert-circle', 'waiting' => 'clock', 'processing' => 'mail', 'busy' => 'clock', 'delivered' => 'circle-check'];
    $messages = collect(['accepted', 'replayed', 'uncertain', 'reason_invalid', 'state_changed', 'refused', 'signed_out', 'forbidden'])
        ->mapWithKeys(fn (string $key): array => [$key => __('finance_retry.ui.'.$key)])->all();
@endphp
<section class="card mb-6" aria-labelledby="finance-retry-title">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div class="finance-retry-heading"><h2 id="finance-retry-title" class="h5 mb-1"><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_retry.ui.title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('finance_retry.ui.help') }}</p></div>
        <a class="btn btn-sm btn-label-secondary" href="{{ request()->fullUrl() }}"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('finance_retry.ui.refresh') }}</a>
    </div>
    <div class="card-body">
        <div class="alert alert-{{ $phaseColors[$phase] ?? 'secondary' }} d-flex gap-2 mb-3" role="status" data-retry-phase="{{ $phase }}">
            <i class="ti tabler-{{ $phaseIcons[$phase] ?? 'alert-circle' }}" aria-hidden="true"></i>
            <div>{{ __('finance_retry.ui.phases.'.$phase) }}@if($retry['requested_at'] !== null) {!! __('finance_retry.ui.requested_at', ['time' => $stamp($retry['requested_at'])]) !!}@endif</div>
        </div>
        <p class="small mb-1">{{ __('finance_retry.ui.counts', $retry['counts']) }}</p>
        <p class="small text-body-secondary mb-0">{{ __('finance_retry.ui.checked') }}</p>
        @if($phase === 'eligible')
            <form class="finance-retry-form mt-4" method="post" novalidate data-finance-retry data-endpoint="{{ route($retryRoute, ['id' => $n->id, 'lang' => $locale]) }}" data-messages="{{ json_encode($messages, JSON_UNESCAPED_UNICODE) }}">
                @csrf
                @if($retryReason)
                    <div class="mb-3">
                        <label class="form-label" for="finance-retry-reason">{{ __('finance_retry.ui.reason_label') }}</label>
                        <textarea id="finance-retry-reason" name="reason" class="form-control" rows="3" maxlength="1000" required aria-describedby="finance-retry-reason-help finance-retry-reason-error"></textarea>
                        <div id="finance-retry-reason-help" class="form-text">{{ __('finance_retry.ui.reason_help') }}</div>
                        <div id="finance-retry-reason-error" class="invalid-feedback" data-retry-reason-error></div>
                    </div>
                @endif
                <button type="button" class="btn btn-primary" data-retry-start disabled><i class="ti tabler-mail" aria-hidden="true"></i> {{ __('finance_retry.ui.start') }}</button>
                <noscript><p class="small text-body-secondary mt-2 mb-0">{{ __('finance_retry.ui.noscript') }}</p></noscript>
                <div class="alert alert-warning mt-3 mb-0" role="group" aria-labelledby="finance-retry-confirm-title" data-retry-confirm hidden>
                    <h3 id="finance-retry-confirm-title" class="h6 mb-1">{{ __('finance_retry.ui.confirm_title') }}</h3>
                    <p class="mb-3">{{ __('finance_retry.ui.confirm_text') }}</p>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-primary" data-retry-confirm-button>{{ __('finance_retry.ui.confirm') }}</button>
                        <button type="button" class="btn btn-label-secondary" data-retry-cancel>{{ __('finance_retry.ui.cancel') }}</button>
                    </div>
                </div>
                <p class="finance-retry-progress small mt-3 mb-0" role="status" data-retry-progress hidden><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> {{ __('finance_retry.ui.submitting') }}</p>
                <div class="alert mt-3 mb-0" role="alert" tabindex="-1" data-retry-result hidden>
                    <p class="mb-0" data-retry-message></p>
                    <p class="small mt-2 mb-0" data-retry-reload-warning hidden>{{ __('finance_retry.ui.reload_warning') }}</p>
                    <button type="button" class="btn btn-sm btn-warning mt-3" data-retry-again hidden>{{ __('finance_retry.ui.retry_same') }}</button>
                </div>
            </form>
            <script src="{{ asset('js/finance-retry.js').'?v='.substr(hash_file('sha256', public_path('js/finance-retry.js')), 0, 12) }}" defer></script>
        @endif
    </div>
</section>
