@extends('staff.layout')
{{-- A RESERVATIONS employee's internal Argo reports: the form and their own list. Submitting emails nobody. --}}
@php
    $catalogTitle = __('argo_reports.title');
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $described = fn (string $field): string => 'argo-report-'.$field.'-help'.($errors->has($field) ? ' argo-report-'.$field.'-error' : '');
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading argo-heading"><div><h1>{{ __('argo_reports.title') }}</h1><p>{{ __('argo_reports.help') }}</p></div></div>
@if($errors->has('form'))<div class="alert alert-danger" role="alert">{{ $errors->first('form') }}</div>@endif
<section class="card mb-6" aria-labelledby="argo-report-form-title">
    <div class="card-header"><h2 id="argo-report-form-title" class="h5 mb-0"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('argo_reports.new') }}</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('staff.argo-reports.store') }}" enctype="multipart/form-data" class="d-grid gap-4" data-busy-form data-argo-report-form>
            @csrf
            <input type="hidden" name="lang" value="{{ $locale }}">
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            <div>
                <label class="form-label" for="argo-report-title">{{ __('argo.fields.title') }}</label>
                <input class="form-control{{ $invalid('title') }}" id="argo-report-title" name="title" maxlength="{{ \App\Argo\ArgoTickets::TITLE_MAX }}" required dir="auto" value="{{ old('title') }}" aria-describedby="{{ $described('title') }}" @if($errors->has('title')) aria-invalid="true" @endif>
                <div class="form-text" id="argo-report-title-help">{{ __('argo.title_help') }}</div>
                @if($errors->has('title'))<div class="invalid-feedback" id="argo-report-title-error">{{ $errors->first('title') }}</div>@endif
            </div>
            <div>
                <label class="form-label" for="argo-report-description">{{ __('argo.fields.description') }}</label>
                <textarea class="form-control{{ $invalid('description') }}" id="argo-report-description" name="description" rows="5" maxlength="{{ \App\Argo\ArgoTickets::DESCRIPTION_MAX }}" required dir="auto" aria-describedby="{{ $described('description') }}" @if($errors->has('description')) aria-invalid="true" @endif>{{ old('description') }}</textarea>
                <div class="form-text" id="argo-report-description-help">{{ __('argo.description_help') }}</div>
                @if($errors->has('description'))<div class="invalid-feedback" id="argo-report-description-error">{{ $errors->first('description') }}</div>@endif
            </div>
            <div>
                <label class="form-label" for="argo-report-attachments">{{ __('argo.fields.attachments') }}</label>
                <input class="form-control{{ $invalid('attachments') }}" type="file" id="argo-report-attachments" name="attachments[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.docx,.xlsx,.pptx" aria-describedby="{{ $described('attachments') }}" @if($errors->has('attachments')) aria-invalid="true" @endif>
                <div class="form-text" id="argo-report-attachments-help">{{ __('argo_reports.attachments_help', ['max' => \App\Argo\ArgoTickets::MAX_FILES]) }}</div>
                @if($errors->has('attachments'))<div class="invalid-feedback" id="argo-report-attachments-error">{{ $errors->first('attachments') }}</div>@endif
            </div>
            <div><x-vuexy-submit :label="__('argo_reports.submit')" :busy-label="__('argo_reports.submitting')" icon="circle-check" /></div>
        </form>
    </div>
</section>
<section class="card mb-6" aria-labelledby="argo-report-list-title">
    <div class="card-header"><h2 id="argo-report-list-title" class="h5 mb-0"><i class="ti tabler-list-check" aria-hidden="true"></i> {{ __('argo_reports.mine') }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <x-motion-scene />
            <p class="mb-0 text-body-secondary" role="status" data-argo-report-empty>{{ __('argo_reports.empty_mine') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table argo-table">
                    <caption class="visually-hidden">{{ __('argo_reports.mine') }}</caption>
                    <thead><tr><th scope="col">{{ __('argo.reference') }}</th><th scope="col">{{ __('argo.fields.title') }}</th><th scope="col">{{ __('argo_reports.submitted_at') }}</th><th scope="col">{{ __('argo.status') }}</th></tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($items as $item)
                        <tr data-argo-report="{{ $item->reference }}">
                            <td data-label="{{ __('argo.reference') }}"><a href="{{ route('staff.argo-reports.show', ['reference' => $item->reference, 'lang' => $locale]) }}" dir="ltr">{{ $item->reference }}</a></td>
                            <td data-label="{{ __('argo.fields.title') }}" dir="auto" class="text-break">{{ $item->title }}</td>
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
