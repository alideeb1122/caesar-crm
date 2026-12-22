@extends('staff.layout')
{{-- The department's shared Argo tickets from ArgoTickets::list; overdue follow-up is the only orange mark. --}}
@php
    $catalogTitle = __('argo.title');
    $name = fn (object $row): string => \App\Identity\AccountName::display($row->submitter_ar, $row->submitter_en, $locale);
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading">
    <div><h1>{{ __('argo.title') }}</h1><p>{{ __('argo.help') }}</p></div>
    <div class="argo-heading-actions">
        <a class="btn btn-primary" href="{{ route('staff.argo.create', ['lang' => $locale]) }}" data-argo-new><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('argo.new') }}</a>
        <a class="btn btn-label-secondary" href="{{ route('staff.argo.settings', ['lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i> {{ __('argo.settings_menu') }}</a>
    </div>
</div>
@include('argo._tabs', ['tab' => 'tickets'])
<section class="card mb-6" aria-labelledby="argo-list-title">
    <div class="card-header"><h2 id="argo-list-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('argo.list_title') }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <x-motion-scene />
            <p class="mb-0 text-body-secondary" role="status" data-argo-empty>{{ __('argo.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table argo-table">
                    <caption class="visually-hidden">{{ __('argo.list_title') }}</caption>
                    <thead><tr><th scope="col">{{ __('argo.reference') }}</th><th scope="col">{{ __('argo.fields.title') }}</th><th scope="col">{{ __('argo.submitter') }}</th><th scope="col">{{ __('argo.submitted_at') }}</th><th scope="col">{{ __('argo.status') }}</th><th scope="col">{{ __('argo.email') }}</th></tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($items as $item)
                        <tr data-argo-ticket="{{ $item->reference }}" @if($item->overdue) class="argo-overdue-row" @endif>
                            <td data-label="{{ __('argo.reference') }}"><a href="{{ route('staff.argo.show', ['reference' => $item->reference, 'lang' => $locale]) }}" dir="ltr">{{ $item->reference }}</a></td>
                            <td data-label="{{ __('argo.fields.title') }}" dir="auto" class="text-break">{{ $item->title }}</td>
                            <td data-label="{{ __('argo.submitter') }}">{{ $name($item) }}</td>
                            <td data-label="{{ __('argo.submitted_at') }}" class="text-nowrap"><span dir="ltr">{{ \App\Argo\ArgoTickets::local($item->submitted_at) }}</span></td>
                            <td data-label="{{ __('argo.status') }}">
                                @include('argo._status', ['status' => $item->status])
                                @if($item->overdue)<span class="badge argo-overdue" data-argo-overdue title="{{ __('argo.follow_up_help') }}"><i class="ti tabler-clock" aria-hidden="true"></i> {{ __('argo.follow_up') }}</span>@endif
                            </td>
                            <td data-label="{{ __('argo.email') }}"><span class="small" data-argo-smtp="{{ $item->smtp }}">{{ $item->smtp === null ? '—' : __('argo.smtp.'.$item->smtp) }}</span></td>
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
