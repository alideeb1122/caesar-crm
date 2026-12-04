@extends('owner.layout')
@section('content')
{{-- Read-only (D-283): exactly HR's view of one complaint, from EmployeeComplaints::ownerOne; there is no form on this page. --}}
@include('finance.delivery._assets')
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('owner.hr.complaints.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('complaints.owner_back') }}</a>
<div class="alert alert-secondary" role="note" data-complaint-read-only><i class="ti tabler-eye" aria-hidden="true"></i> {{ __('complaints.owner_read_only') }}</div>
@include('complaints._handled', ['attachmentUrl' => route('owner.hr.complaints.attachment', ['reference' => $complaint->reference, 'lang' => $locale])])
@endsection
