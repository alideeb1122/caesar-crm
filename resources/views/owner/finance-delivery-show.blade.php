@extends('owner.layout')
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1 dir="auto">{{ __('finance_delivery.detail_title', ['reference' => $notification->public_id, 'version' => $notification->record_version]) }}</h1><p>{{ __('finance_delivery.events.'.$notification->event_type) }}</p></div></div>
@include('finance.delivery._detail')
@endsection
