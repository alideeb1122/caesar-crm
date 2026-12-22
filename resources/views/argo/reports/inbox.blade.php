@extends('staff.layout')
{{-- The heads' "Employee reports" tab from ArgoReports::inbox; listing marks nothing read. --}}
@php
    $catalogTitle = __('argo_reports.tab_reports');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading"><div><h1>{{ __('argo_reports.tab_reports') }}</h1><p>{{ __('argo_reports.inbox_help') }}</p></div></div>
@include('argo._tabs', ['tab' => 'reports'])
<section class="card mb-6" aria-labelledby="argo-report-inbox-title">
    <div class="card-header"><h2 id="argo-report-inbox-title" class="h5 mb-0"><i class="ti tabler-messages" aria-hidden="true"></i> {{ __('argo_reports.inbox_title') }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <x-motion-scene />
            <p class="mb-0 text-body-secondary" role="status" data-argo-report-empty>{{ __('argo_reports.empty_inbox') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table argo-table">
                    <caption class="visually-hidden">{{ __('argo_reports.inbox_title') }}</caption>
                    <thead><tr><th scope="col">{{ __('argo.reference') }}</th><th scope="col">{{ __('argo.fields.title') }}</th><th scope="col">{{ __('argo_reports.submitter') }}</th><th scope="col">{{ __('argo_reports.submitted_at') }}</th><th scope="col">{{ __('argo.status') }}</th></tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($items as $item)
                        <tr data-argo-report="{{ $item->reference }}">
                            <td data-label="{{ __('argo.reference') }}"><a href="{{ route('staff.argo.reports.show', ['reference' => $item->reference, 'lang' => $locale]) }}" dir="ltr">{{ $item->reference }}</a></td>
                            <td data-label="{{ __('argo.fields.title') }}" dir="auto" class="text-break">{{ $item->title }}</td>
                            <td data-label="{{ __('argo_reports.submitter') }}">{{ \App\Identity\AccountName::display($item->submitter_ar, $item->submitter_en, $locale) }}</td>
                            <td data-label="{{ __('argo_reports.submitted_at') }}" class="text-nowrap"><span dir="ltr">{{ \App\Argo\ArgoTickets::local($item->submitted_at) }}</span></td>
                            <td data-label="{{ __('argo.status') }}">@include('argo.reports._status', ['status' => $item->status])</td>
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
