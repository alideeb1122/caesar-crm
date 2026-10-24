@extends('staff.layout')
@php($catalogTitle = __('visa_request_ui.list_title'))
@section('content')
@include('visa.requests._header', ['heading' => __('visa_request_ui.list_title'), 'help' => __('visa_request_ui.list_help')])
<section class="card" aria-labelledby="requests-list-title">
    <div class="card-header visa-request-toolbar">
        <h2 id="requests-list-title" class="h5 mb-0">{{ __('visa_request_ui.list_title') }}</h2>
        <a class="btn btn-primary" href="{{ route('staff.visa-requests.create', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('visa_request_ui.new_request') }}</a>
    </div>
    <div class="card-body">
        @include('visa.requests._filters', ['action' => route('staff.visa-requests.index')])
        @include('visa.requests._list', ['reader' => 'employee', 'caption' => __('visa_request_ui.list_title'),
            'emptyText' => \App\Visa\VisaRequestSearch::filtered($filters) ? __('visa_workspace.empty_filtered') : __('visa_request_ui.empty')])
    </div>
</section>
@endsection
