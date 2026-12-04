@extends('staff.layout')
{{-- HR's list from EmployeeComplaints::inbox: reference, category, subject, status, identity choice, reviewer and date only; no sender data. --}}
@php
    $catalogTitle = __('complaints.hr_title');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('complaints.hr_title') }}</h1><p>{{ __('complaints.hr_help') }}</p></div></div>
@include('complaints._handled-list', ['indexRoute' => 'staff.complaints.hr.index', 'showRoute' => 'staff.complaints.hr.show'])
@endsection
