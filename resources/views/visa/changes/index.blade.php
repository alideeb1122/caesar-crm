@extends('staff.layout')
@php
    $catalogTitle = __('visa_change_ui.queue_title');
    $item = function (object $row): array {
        foreach (['visa_type', 'service', 'country'] as $prefix) {
            if ($row->{$prefix.'_name_ar_snapshot'} !== null) {
                return [$row->{$prefix.'_name_ar_snapshot'}, $row->{$prefix.'_name_en_snapshot'}];
            }
        }

        return [null, null];
    };
    $stage = fn (object $row): string => __('visa_change_ui.stages.'.($row->claimed_at === null ? 'claim' : ((int) $row->claimed_by_me === 1 ? 'claimed_by_me' : 'claimed_by_other')));
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_change_ui.queue_title'), 'help' => __('visa_change_ui.queue_help')])
<section class="card" aria-labelledby="changes-list-title">
    <div class="card-header"><h2 id="changes-list-title" class="h5 mb-0">{{ __('visa_change_ui.queue_title') }}</h2></div>
    <div class="card-body">
        <form method="get" action="{{ route('staff.visa-changes.index') }}" class="visa-request-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="changes-per-page">{{ __('visa_request_ui.per_page') }}</label>
                <select class="form-select" id="changes-per-page" name="per_page">
                    @foreach(\App\Visa\EmployeeVisaRequests::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $perPage)>{{ $size }}</option>@endforeach
                </select>
            </div>
            <button class="btn btn-outline-primary" type="submit">{{ __('visa_request_ui.apply') }}</button>
        </form>
        @if($items->isEmpty())
            <x-motion-scene />
            <p class="visa-request-empty mb-0" role="status">{{ __('visa_change_ui.queue_empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('visa_change_ui.queue_title') }}</caption>
                    <thead><tr>
                        @foreach(['public_id', 'item', 'customer', 'creator', 'status', 'submitted', 'stage', 'actions'] as $column)<th scope="col">{{ __('visa_change_ui.columns.'.$column) }}</th>@endforeach
                    </tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($items as $row)
                        @php([$nameAr, $nameEn] = $item($row))
                        <tr>
                            <td data-label="{{ __('visa_change_ui.columns.public_id') }}"><bdi class="fw-medium visa-request-pid" dir="ltr">{{ $row->public_id }}</bdi></td>
                            <td data-label="{{ __('visa_change_ui.columns.item') }}">@if($nameAr !== null)@include('visa.requests._names', ['ar' => $nameAr, 'en' => $nameEn])@else{{ __('visa_request_ui.no_value') }}@endif</td>
                            <td data-label="{{ __('visa_change_ui.columns.customer') }}"><span dir="auto">{{ $row->customer_name }}</span></td>
                            <td data-label="{{ __('visa_change_ui.columns.creator') }}"><span dir="auto">{{ \App\Identity\AccountName::display($row->creator_name_ar, $row->creator_name_en, $locale) ?: __('visa_request_ui.unknown_actor') }}</span></td>
                            <td data-label="{{ __('visa_change_ui.columns.status') }}">@include('visa.changes._value', ['field' => 'status', 'value' => $row->status])</td>
                            <td data-label="{{ __('visa_change_ui.columns.submitted') }}"><span dir="ltr">{{ substr((string) $row->submitted_at, 0, 19) }}</span></td>
                            <td data-label="{{ __('visa_change_ui.columns.stage') }}"><span class="badge bg-label-secondary">{{ $stage($row) }}</span></td>
                            <td data-label="{{ __('visa_change_ui.columns.actions') }}"><a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-changes.show', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><i class="ti tabler-eye" aria-hidden="true"></i>{{ __('visa_change_ui.open') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a></td>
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
