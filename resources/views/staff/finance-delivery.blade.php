@extends('staff.layout')
@php
    $catalogTitle = __('finance_delivery.title');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('finance_delivery.title') }}</h1><p>{{ __('finance_delivery.help') }}</p></div></div>
@include('finance.delivery._list')
@endsection
