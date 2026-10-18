@extends('staff.layout')
@php
    $catalogTitle = __('visa_request_ui.list_title');
    $item = function (object $row): array {
        foreach (['visa_type', 'service', 'country'] as $prefix) {
            if ($row->{$prefix.'_name_ar_snapshot'} !== null) {
                return [$row->{$prefix.'_name_ar_snapshot'}, $row->{$prefix.'_name_en_snapshot'}];
            }
        }

        return [null, null];
    };
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_request_ui.list_title'), 'help' => __('visa_request_ui.list_help')])
<section class="card" aria-labelledby="requests-list-title">
    <div class="card-header visa-request-toolbar">
        <h2 id="requests-list-title" class="h5 mb-0">{{ __('visa_request_ui.list_title') }}</h2>
        <a class="btn btn-primary" href="{{ route('staff.visa-requests.create', ['lang' => $locale]) }}"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('visa_request_ui.new_request') }}</a>
    </div>
    <div class="card-body">
        <form method="get" action="{{ route('staff.visa-requests.index') }}" class="visa-request-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="requests-per-page">{{ __('visa_request_ui.per_page') }}</label>
                <select class="form-select" id="requests-per-page" name="per_page">
                    @foreach(\App\Visa\EmployeeVisaRequests::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $perPage)>{{ $size }}</option>@endforeach
                </select>
            </div>
            <button class="btn btn-outline-primary" type="submit">{{ __('visa_request_ui.apply') }}</button>
        </form>
        @if($items->isEmpty())
            <p class="visa-request-empty mb-0" role="status">{{ __('visa_request_ui.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('visa_request_ui.list_title') }}</caption>
                    <thead><tr>
                        @foreach(['public_id', 'mode', 'item', 'customer', 'submission_date', 'status', 'actions'] as $column)<th scope="col">{{ __('visa_request_ui.columns.'.$column) }}</th>@endforeach
                    </tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($items as $row)
                        @php([$nameAr, $nameEn] = $item($row))
                        <tr>
                            <td data-label="{{ __('visa_request_ui.columns.public_id') }}"><span class="fw-medium" dir="ltr">{{ $row->public_id }}</span></td>
                            <td data-label="{{ __('visa_request_ui.columns.mode') }}">{{ __('visa_request_ui.modes.'.$row->request_mode) }}</td>
                            <td data-label="{{ __('visa_request_ui.columns.item') }}">@if($nameAr !== null)@include('visa.requests._names', ['ar' => $nameAr, 'en' => $nameEn])@else{{ __('visa_request_ui.no_value') }}@endif</td>
                            <td data-label="{{ __('visa_request_ui.columns.customer') }}"><span dir="auto">{{ $row->customer_name }}</span></td>
                            <td data-label="{{ __('visa_request_ui.columns.submission_date') }}"><span dir="ltr">{{ $row->submission_date }}</span></td>
                            <td data-label="{{ __('visa_request_ui.columns.status') }}">
                                <span class="badge bg-label-primary">{{ __('visa_request_ui.statuses.'.$row->status) }}</span>
                                <span class="badge bg-label-secondary">{{ __('visa_request_ui.preparation.'.$row->preparation_status) }}</span>
                            </td>
                            <td data-label="{{ __('visa_request_ui.columns.actions') }}"><a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-requests.show', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><i class="ti tabler-eye" aria-hidden="true"></i>{{ __('visa_request_ui.view') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @include('visa.requests._pagination', ['paginator' => $items])
    </div>
</section>
@endsection
