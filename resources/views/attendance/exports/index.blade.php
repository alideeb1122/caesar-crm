@extends($shellLayout)
@php
    // Rows come only from AttendanceExportRequests::page: the reader's own requests, already authorized.
    $catalogTitle = __('attendance_exports.title');
    $pageUrl = fn (int $page): string => route($routes.'exports.index', ['lang' => $locale] + ($page > 1 ? ['page' => $page] : []));
@endphp
@section('content')
@include('attendance.partials.assets', ['withScript' => false])
<div class="page-heading">
    <div><h1>{{ __('attendance_exports.title') }}</h1>
        <p><a href="{{ route($routes.(($role ?? null) === 'employee' ? 'month' : 'report'), ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('attendance_exports.back') }}</a></p></div>
</div>
@if(session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif
@if($asOwner)<p class="small text-body-secondary">{{ __('attendance_exports.owner_note') }}</p>@endif
@if($list === null)
    <div class="alert alert-warning" role="alert" data-attendance-exports="unavailable">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@else
    <section class="card" aria-labelledby="attendance-exports-title" data-attendance-exports="ready">
        <div class="card-body">
            <h2 class="visually-hidden" id="attendance-exports-title">{{ __('attendance_exports.title') }}</h2>
            @if($list['rows'] === [])
                <p class="mb-0" data-attendance-exports-empty>{{ __('attendance_exports.empty') }}</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle attendance-table">
                        <caption class="visually-hidden">{{ __('attendance_exports.title') }}</caption>
                        <thead><tr>
                            <th scope="col">{{ __('attendance_exports.columns.report') }}</th><th scope="col">{{ __('attendance_exports.columns.period') }}</th>
                            <th scope="col">{{ __('attendance_exports.columns.format') }}</th><th scope="col">{{ __('attendance_exports.columns.requested') }}</th>
                            <th scope="col">{{ __('attendance_exports.columns.status') }}</th>
                        </tr></thead>
                        <tbody>
                        @foreach($list['rows'] as $export)
                            <tr data-export-id="{{ $export['id'] }}" data-export-state="{{ $export['state'] }}">
                                <td data-label="{{ __('attendance_exports.columns.report') }}"><a href="{{ route($routes.'exports.show', ['id' => $export['id'], 'lang' => $locale]) }}">{{ __('attendance_exports.kinds.'.$export['kind']) }}</a></td>
                                <td data-label="{{ __('attendance_exports.columns.period') }}"><bdi dir="ltr">{{ $export['period'] }}</bdi>@if($export['subject'] !== null) <span class="attendance-name" dir="auto">· {{ $export['subject']['row'] === null ? __('attendance_exports.unknown_person', ['id' => $export['subject']['id']]) : \App\Http\Controllers\AttendanceController::label($export['subject']['row'], $locale) }}</span>@endif</td>
                                <td data-label="{{ __('attendance_exports.columns.format') }}">{{ __('attendance_exports.formats.'.$export['format']) }}</td>
                                <td data-label="{{ __('attendance_exports.columns.requested') }}">@include('attendance.partials.time', ['utc' => $export['created_at']])</td>
                                <td data-label="{{ __('attendance_exports.columns.status') }}">@include('attendance.exports.state', ['export' => $export])</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($list['page'] > 1 || $list['has_more'])
                    <nav class="mt-4" aria-label="{{ __('attendance_exports.pages') }}"><ul class="pagination mb-0">
                        @if($list['page'] > 1)<li class="page-item"><a class="page-link" href="{{ $pageUrl($list['page'] - 1) }}">{{ __('attendance_exports.previous') }}</a></li>@endif
                        @if($list['has_more'])<li class="page-item"><a class="page-link" href="{{ $pageUrl($list['page'] + 1) }}">{{ __('attendance_exports.next') }}</a></li>@endif
                    </ul></nav>
                @endif
            @endif
        </div>
    </section>
@endif
@endsection
