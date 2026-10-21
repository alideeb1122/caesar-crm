@extends('staff.layout')
@php
    $catalogTitle = __('visa_review_ui.queue_title');
    $item = function (object $row): array {
        foreach (['visa_type', 'service', 'country'] as $prefix) {
            if ($row->{$prefix.'_name_ar_snapshot'} !== null) {
                return [$row->{$prefix.'_name_ar_snapshot'}, $row->{$prefix.'_name_en_snapshot'}];
            }
        }

        return [null, null];
    };
    $stage = function (object $row): string {
        if ($row->change_request_id !== null) {
            return __('visa_review_ui.stages.change_request');
        }
        if ($row->round_state === null) {
            return __('visa_review_ui.stages.none');
        }
        $key = $row->round_state === 'awaiting_head' && $row->claimed_at !== null ? ((int) $row->claimed_by_me === 1 ? 'claimed_by_me' : 'claimed_by_other') : $row->round_state;

        return __('visa_review_ui.stages.'.$key, ['round' => $row->round_number]);
    };
@endphp
@section('content')
@include('visa.requests._header', ['heading' => __('visa_review_ui.queue_title'), 'help' => __('visa_review_ui.queue_help')])
<section class="card" aria-labelledby="reviews-list-title">
    <div class="card-header"><h2 id="reviews-list-title" class="h5 mb-0">{{ __('visa_review_ui.queue_title') }}</h2></div>
    <div class="card-body">
        <form method="get" action="{{ route('staff.visa-reviews.index') }}" class="visa-request-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div>
                <label class="form-label" for="reviews-per-page">{{ __('visa_request_ui.per_page') }}</label>
                <select class="form-select" id="reviews-per-page" name="per_page">
                    @foreach(\App\Visa\EmployeeVisaRequests::PER_PAGE as $size)<option value="{{ $size }}" @selected($size === $perPage)>{{ $size }}</option>@endforeach
                </select>
            </div>
            <button class="btn btn-outline-primary" type="submit">{{ __('visa_request_ui.apply') }}</button>
        </form>
        @if($items->isEmpty())
            <p class="visa-request-empty mb-0" role="status">{{ __('visa_review_ui.queue_empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table visa-request-table">
                    <caption class="visually-hidden">{{ __('visa_review_ui.queue_title') }}</caption>
                    <thead><tr>
                        @foreach(['public_id', 'mode', 'item', 'customer', 'creator', 'stage', 'actions'] as $column)<th scope="col">{{ __('visa_review_ui.columns.'.$column) }}</th>@endforeach
                    </tr></thead>
                    <tbody class="table-border-bottom-0">
                    @foreach($items as $row)
                        @php([$nameAr, $nameEn] = $item($row))
                        <tr>
                            <td data-label="{{ __('visa_review_ui.columns.public_id') }}"><span class="fw-medium" dir="ltr">{{ $row->public_id }}</span></td>
                            <td data-label="{{ __('visa_review_ui.columns.mode') }}">{{ __('visa_request_ui.modes.'.$row->request_mode) }}</td>
                            <td data-label="{{ __('visa_review_ui.columns.item') }}">@if($nameAr !== null)@include('visa.requests._names', ['ar' => $nameAr, 'en' => $nameEn])@else{{ __('visa_request_ui.no_value') }}@endif</td>
                            <td data-label="{{ __('visa_review_ui.columns.customer') }}"><span dir="auto">{{ $row->customer_name }}</span></td>
                            <td data-label="{{ __('visa_review_ui.columns.creator') }}"><span dir="auto">{{ (($locale === 'ar' ? $row->creator_name_ar : $row->creator_name_en) ?: ($row->creator_name_ar ?: $row->creator_name_en)) ?: __('visa_request_ui.unknown_actor') }}</span></td>
                            <td data-label="{{ __('visa_review_ui.columns.stage') }}"><span class="badge bg-label-secondary">{{ $stage($row) }}</span></td>
                            <td data-label="{{ __('visa_review_ui.columns.actions') }}"><a class="btn btn-sm btn-outline-primary" href="{{ route('staff.visa-reviews.show', ['publicId' => $row->public_id, 'lang' => $locale]) }}"><i class="ti tabler-eye" aria-hidden="true"></i>{{ __('visa_review_ui.open') }}<span class="visually-hidden">: {{ $row->public_id }}</span></a></td>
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
