@extends('owner.layout')
@section('content')
{{-- Read-only (D-283): exactly HR's complaint list, from EmployeeComplaints::ownerInbox; no sender data, no command. --}}
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('hr_workspace.owner.complaints_title') }}</h1><p>{{ __('hr_workspace.owner.complaints_help') }}</p></div>
    <span class="badge bg-label-secondary">{{ __('hr_workspace.owner.read_only') }}</span></div>
@include('owner.partials.hr-tabs')
@include('complaints._handled-list', ['indexRoute' => 'owner.hr.complaints.index', 'showRoute' => 'owner.hr.complaints.show'])
@endsection
