@extends('staff.layout')
@php
    $catalogTitle = __('visa_finance_report.title');
@endphp
@section('content')
@include('visa.finance-report._report')
@endsection
