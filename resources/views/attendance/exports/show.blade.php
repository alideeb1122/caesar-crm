@extends($shellLayout)
@php
    // One of the reader's own requests (AttendanceExportRequests::show); the actions shown are exactly what the service allows.
    $catalogTitle = __('attendance_exports.title');
@endphp
@section('content')
@include('attendance.partials.assets', ['withScript' => false])
<div class="page-heading">
    <div><h1>{{ __('attendance_exports.title') }}</h1>
        <p><a href="{{ route($routes.'exports.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('attendance_exports.back_list') }}</a></p></div>
</div>
@if(session('status'))<div class="alert alert-success" role="status" tabindex="-1">{{ session('status') }}</div>@endif
@if(session('export_error'))<div class="alert alert-warning" role="alert" tabindex="-1">{{ session('export_error') }}</div>@endif
@if($export === null)
    <div class="alert alert-warning" role="alert" data-attendance-export="unavailable">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@else
    <section class="card" aria-labelledby="attendance-export-heading" data-attendance-export="{{ $export['state'] }}">
        <div class="card-header"><h2 class="h5 mb-0" id="attendance-export-heading">{{ __('attendance_exports.kinds.'.$export['kind']) }} · <bdi dir="ltr">{{ $export['period'] }}</bdi></h2></div>
        <div class="card-body">
            <dl class="attendance-facts">
                @if($export['subject'] !== null)
                    <dt>{{ __('attendance_exports.columns.person') }}</dt><dd dir="auto">{{ $export['subject']['row'] === null ? __('attendance_exports.unknown_person', ['id' => $export['subject']['id']]) : \App\Http\Controllers\AttendanceController::label($export['subject']['row'], $locale) }}</dd>
                @endif
                <dt>{{ __('attendance_exports.columns.format') }}</dt><dd>{{ __('attendance_exports.formats.'.$export['format']) }} · {{ $export['locale'] === 'ar' ? 'العربية' : 'English' }}</dd>
                <dt>{{ __('attendance_exports.columns.status') }}</dt><dd>@include('attendance.exports.state', ['export' => $export])</dd>
                <dt>{{ __('attendance_exports.requested_at') }}</dt><dd>@include('attendance.partials.time', ['utc' => $export['created_at']])</dd>
                @if(in_array($export['state'], ['queued', 'processing'], true) && $export['attempts'] > 0)
                    <dt>{{ __('attendance_exports.attempts') }}</dt><dd>{{ __('attendance_exports.attempts_value', ['attempts' => $export['attempts'], 'max' => \App\Attendance\Exports\AttendanceExportWorker::MAX_ATTEMPTS]) }}</dd>
                @endif
                @if($export['read_at_utc'] !== null)
                    <dt>{{ __('attendance_exports.read_at') }}</dt><dd>@include('attendance.partials.time', ['utc' => $export['read_at_utc']])</dd>
                    <dt>{{ __('attendance_exports.rows') }}</dt><dd>{{ $export['rows'] }}</dd>
                @endif
                @if($export['ready_at'] !== null)
                    <dt>{{ __('attendance_exports.ready_at') }}</dt><dd>@include('attendance.partials.time', ['utc' => $export['ready_at']])</dd>
                    <dt>{{ __('attendance_exports.expires_at') }}</dt><dd>@include('attendance.partials.time', ['utc' => $export['expires_at']])</dd>
                @endif
            </dl>
            <p class="mb-2" data-export-help>{{ __('attendance_exports.state_help.'.$export['state']) }}</p>
            @if($export['state'] === 'failed' && $export['failure'] !== null)<p class="mb-2" data-export-failure="{{ $export['failure'] }}">{{ __('attendance_exports.failures.'.$export['failure']) }}</p>@endif
            @if(! $export['current'])<p class="alert alert-secondary mb-2" role="note">{{ __('attendance_exports.not_current') }}</p>@endif
            @if($asOwner)<p class="small text-body-secondary">{{ __('attendance_exports.owner_note') }}</p>@endif
            <div class="attendance-actions mt-3">
                @if($export['downloadable'])
                    <a class="btn btn-primary" href="{{ route($routes.'exports.download', ['id' => $export['id'], 'lang' => $locale]) }}" data-export-download><i class="ti tabler-device-floppy" aria-hidden="true"></i><span>{{ __('attendance_exports.download') }}</span> <span class="small" dir="ltr">{{ $export['name'] }}</span></a>
                @endif
                @if($export['retryable'])
                    <form method="post" action="{{ route($routes.'exports.retry', ['id' => $export['id'], 'lang' => $locale]) }}" data-busy-form>
                        @csrf
                        <button type="submit" class="btn btn-outline-primary submit-button" data-submit-button data-busy-label="{{ __('attendance_exports.retrying') }}" aria-describedby="attendance-export-retries">
                            <i class="ti tabler-history" data-submit-icon aria-hidden="true"></i><span class="submit-spinner" data-submit-spinner aria-hidden="true" hidden></span><span data-submit-label>{{ __('attendance_exports.retry') }}</span>
                        </button>
                        <span class="visually-hidden" data-submit-status role="status" aria-live="polite"></span>
                    </form>
                    <p class="small text-body-secondary mb-0 align-self-center" id="attendance-export-retries">{{ __('attendance_exports.retries_left', ['count' => \App\Attendance\Exports\AttendanceExportRequests::MAX_RETRIES - $export['retries']]) }}</p>
                @endif
                @if(in_array($export['state'], ['queued', 'processing'], true))
                    <a class="btn btn-outline-secondary" href="{{ route($routes.'exports.show', ['id' => $export['id'], 'lang' => $locale]) }}" data-export-refresh><i class="ti tabler-history" aria-hidden="true"></i><span>{{ __('attendance_exports.refresh') }}</span></a>
                @endif
            </div>
        </div>
    </section>
@endif
@endsection
