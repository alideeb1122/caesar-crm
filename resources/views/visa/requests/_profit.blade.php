{{--
    Display only: never submitted, never a business rule; a loss is allowed and only made explicit. visa-request-profit.js fills it
    with exact BigInt thousandths. $fixed (sale_amount, cost_amount, currency_code => value) supplies read-only context values
    for controls that are not on the page (entry correction or change of only one of them).
--}}
@php($fixed ??= [])
<div class="col-12" data-profit-block @foreach($fixed as $name => $fixedValue) data-fixed-{{ str_replace('_', '-', $name) }}="{{ $fixedValue }}" @endforeach>
    <p class="form-label mb-1" id="request-profit-label">{{ __('visa_request_ui.profit') }}</p>
    <output class="d-block fs-5 fw-medium" id="request-profit" for="request-sale_amount request-cost_amount" aria-labelledby="request-profit-label" aria-live="polite" dir="ltr" data-profit>—</output>
    <p class="text-danger fw-medium mb-1" role="status" data-profit-loss hidden><i class="ti tabler-alert-circle" aria-hidden="true"></i> <span data-profit-loss-text data-template="{{ __('visa_request_ui.loss_warning') }}"></span></p>
    <p class="form-text mb-0">{{ __('visa_request_ui.profit_help') }}</p>
</div>
<script src="{{ asset('js/visa-request-profit.js').'?v='.substr(hash_file('sha256', public_path('js/visa-request-profit.js')), 0, 12) }}" defer></script>
