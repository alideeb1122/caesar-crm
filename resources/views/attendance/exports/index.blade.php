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
@if(($workbook ?? null) !== null)
    {{-- HR-ATT-WORKBOOK: HR's and the Owner's company workbook; the server rechecks the session and role and sends the file directly. --}}
    <section class="card mb-6" id="attendance-workbook" aria-labelledby="attendance-workbook-title" data-attendance-workbook>
        <div class="card-body">
            <h2 class="h5" id="attendance-workbook-title">{{ __('attendance_exports.workbook.title') }}</h2>
            <p class="small text-body-secondary" id="attendance-workbook-help">{{ __('attendance_exports.workbook.help') }}</p>
            @if($workbook['errors']->any())<div class="alert alert-danger" role="alert" id="attendance-workbook-error">{{ $workbook['errors']->first() }}</div>@endif
            <form method="post" action="{{ route($routes.'exports.workbook', ['lang' => $locale]) }}" aria-labelledby="attendance-workbook-title" aria-describedby="attendance-workbook-help">
                @csrf
                <fieldset class="attendance-choices mb-3" @if($workbook['errors']->any()) aria-describedby="attendance-workbook-error" @endif>
                    <legend class="form-label">{{ __('attendance_exports.workbook.mode') }}</legend>
                    @foreach(['monthly', 'custom'] as $mode)
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="mode" id="attendance-workbook-{{ $mode }}" value="{{ $mode }}" required @checked($workbook['mode'] === $mode)>
                            <label class="form-check-label" for="attendance-workbook-{{ $mode }}">{{ __('attendance_exports.workbook.modes.'.$mode) }}</label>
                        </div>
                    @endforeach
                </fieldset>
                <div class="attendance-filters mb-3">
                    <div class="attendance-field" data-workbook-period="monthly">
                        <label class="form-label" for="attendance-workbook-month">{{ __('attendance_reports.month') }}</label>
                        <input class="form-control" id="attendance-workbook-month" type="month" name="month" value="{{ $workbook['month'] }}" dir="ltr">
                    </div>
                    <div class="attendance-field" data-workbook-period="custom">
                        <label class="form-label" for="attendance-workbook-start">{{ __('attendance_exports.workbook.start') }}</label>
                        <input class="form-control" id="attendance-workbook-start" type="date" name="start" value="{{ $workbook['start'] }}" dir="ltr">
                    </div>
                    <div class="attendance-field" data-workbook-period="custom">
                        <label class="form-label" for="attendance-workbook-end">{{ __('attendance_exports.workbook.end') }}</label>
                        <input class="form-control" id="attendance-workbook-end" type="date" name="end" value="{{ $workbook['end'] }}" dir="ltr">
                    </div>
                </div>
                <button type="submit" class="btn btn-primary"><i class="ti tabler-device-floppy" aria-hidden="true"></i><span>{{ __('attendance_exports.workbook.submit') }}</span></button>
            </form>
        </div>
    </section>
@endif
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
