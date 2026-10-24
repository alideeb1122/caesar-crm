@extends('staff.layout')
@php($catalogTitle = __('visa_review_ui.queue_title'))
@section('content')
@include('visa.requests._header', ['heading' => __('visa_review_ui.queue_title'), 'help' => __($filters['view'] === 'all' ? 'visa_workspace.head_all_help' : 'visa_review_ui.queue_help')])
<section class="card" aria-labelledby="reviews-list-title">
    <div class="card-header"><h2 id="reviews-list-title" class="h5 mb-0">{{ __('visa_review_ui.queue_title') }}</h2></div>
    <div class="card-body">
        @include('visa.requests._filters', ['action' => route('staff.visa-reviews.index')])
        @include('visa.requests._list', ['reader' => 'head', 'caption' => __('visa_review_ui.queue_title'),
            'emptyText' => \App\Visa\VisaRequestSearch::filtered($filters) ? __('visa_workspace.empty_filtered') : __($filters['view'] === 'all' ? 'visa_workspace.head_empty' : 'visa_review_ui.queue_empty')])
    </div>
</section>
@endsection
