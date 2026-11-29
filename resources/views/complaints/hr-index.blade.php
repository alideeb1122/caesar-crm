@extends('staff.layout')
{{-- HR's list from EmployeeComplaints::inbox: reference, subject, status, identity choice and date only; no sender data. --}}
@php
    $catalogTitle = __('complaints.hr_title');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('complaints.hr_title') }}</h1><p>{{ __('complaints.hr_help') }}</p></div></div>
<nav class="nav nav-pills gap-2 mb-6" aria-label="{{ __('complaints.hr_filter') }}">
    @foreach([null, ...\App\Complaints\EmployeeComplaints::STATUSES] as $option)
        <a class="nav-link {{ $status === $option ? 'active' : '' }}" href="{{ route('staff.complaints.hr.index', ['lang' => $locale] + ($option === null ? [] : ['status' => $option])) }}" @if($status === $option) aria-current="page" @endif>{{ $option === null ? __('complaints.hr_all') : __('complaints.states.'.$option) }}</a>
    @endforeach
</nav>
<section class="card mb-6" aria-labelledby="complaint-hr-list-title">
    <div class="card-header"><h2 id="complaint-hr-list-title" class="h5 mb-0">{{ __('complaints.hr_title') }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <p class="mb-0 text-body-secondary" role="status" data-complaints-empty>{{ __('complaints.hr_empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('complaints.reference') }}</th><th scope="col">{{ __('complaints.field_subject') }}</th><th scope="col">{{ __('complaints.submitter') }}</th><th scope="col">{{ __('complaints.submitted_at') }}</th><th scope="col">{{ __('complaints.status') }}</th></tr></thead>
                    <tbody>
                    @foreach($items as $item)
                        <tr data-complaint="{{ $item->reference }}">
                            <td><a href="{{ route('staff.complaints.hr.show', ['reference' => $item->reference, 'lang' => $locale]) }}" dir="ltr">{{ $item->reference }}</a></td>
                            <td dir="auto">{{ $item->subject }}</td>
                            <td>{{ __('complaints.identities.'.$item->identity_mode) }}</td>
                            <td><span dir="ltr">{{ $item->submitted_on }}</span></td>
                            <td><span class="badge bg-label-{{ $item->status === 'closed' ? 'secondary' : ($item->status === 'submitted' ? 'warning' : 'info') }}" data-complaint-status="{{ $item->status }}">{{ __('complaints.states.'.$item->status) }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
@include('visa.requests._pagination', ['paginator' => $items])
@endsection
