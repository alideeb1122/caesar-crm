@extends('staff.layout')
{{-- One own report from ArgoReports::mineOne: its status, text, files and the answers meant for its submitter. --}}
@php
    $catalogTitle = $report->reference;
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading">
    <div><h1><span dir="ltr">{{ $report->reference }}</span> · <span dir="auto">{{ $report->title }}</span></h1><p>{{ __('argo_reports.status_help.'.$report->status) }}</p></div>
    <div class="argo-heading-actions"><a class="btn btn-label-secondary" href="{{ route('staff.argo-reports.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('argo_reports.back_mine') }}</a></div>
</div>
@include('argo.reports._messages')
<section class="card mb-6" aria-labelledby="argo-report-detail-title">
    <div class="card-header"><h2 id="argo-report-detail-title" class="h5 mb-0"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('argo_reports.detail') }}</h2></div>
    <div class="card-body">
        <dl class="argo-facts">
            <dt>{{ __('argo.status') }}</dt><dd>@include('argo.reports._status', ['status' => $report->status])</dd>
            <dt>{{ __('argo_reports.submitted_at') }}</dt><dd><span dir="ltr">{{ \App\Argo\ArgoTickets::local($report->submitted_at) }}</span></dd>
        </dl>
        @include('argo.reports._content', ['fileRoute' => 'staff.argo-reports.file'])
    </div>
</section>
@endsection
