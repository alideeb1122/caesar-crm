@extends('owner.layout')
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1 dir="auto">{{ __('finance_delivery.detail_title', ['reference' => $notification->public_id, 'version' => $notification->record_version]) }}</h1><p>{{ __('finance_delivery.events.'.$notification->event_type) }}</p></div></div>
{{-- The Owner resend is an audited exception and always needs a reason. --}}
@include('finance.delivery._detail', ['retryRoute' => 'owner.finance-delivery.retry', 'retryReason' => true])
@endsection
