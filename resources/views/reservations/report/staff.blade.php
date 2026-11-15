@extends('staff.layout')
@php
    $catalogTitle = __('reservation_report.title');
@endphp
@section('content')
@include('reservations.report._report')
@endsection
