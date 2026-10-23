@extends('owner.layout')
@section('content')
{{-- Read-only: the Owner sees every department's finance delivery and has no send or retry action (D-087). --}}
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('finance_delivery.owner_title') }}</h1><p>{{ __('finance_delivery.owner_help') }}</p></div></div>
@include('finance.delivery._list')
@endsection
