@extends($shellLayout)
@php
    $catalogTitle = __('attendance_reports.daily_title');
    $duration = fn (int $seconds): string => __('attendance_ui.duration', ['hours' => intdiv($seconds, 3600), 'minutes' => sprintf('%02d', intdiv($seconds % 3600, 60))]);
    $pageUrl = fn (int $page): string => route($routes.'report', ['lang' => $locale, 'work_date' => $values['work_date']] + ($page > 1 ? ['page' => $page] : []));
    $departmentLabel = fn (int $id): string => ($row = $names['departments'][$id] ?? null) === null ? '#'.$id : (($locale === 'ar' ? $row->name_ar : $row->name_en) ?: $row->code);
@endphp
@section('content')
@include('attendance.partials.assets', ['withScript' => false])
<div class="page-heading">
    <div><h1>{{ __('attendance_reports.daily_title') }}</h1>
        <p><a href="{{ route($routes.'index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('attendance_ui.back') }}</a></p></div>
    @if(in_array($role ?? null, ['hr', 'owner'], true))
        <a class="btn btn-outline-primary" href="{{ route($routes.'exports.index', ['lang' => $locale]) }}#attendance-workbook" data-attendance-workbook-link><i class="ti tabler-device-floppy" aria-hidden="true"></i><span>{{ __('attendance_exports.workbook.title') }}</span></a>
    @endif
</div>
<section class="card mb-6" aria-labelledby="attendance-report-filters">
    <div class="card-body">
        <h2 class="h5" id="attendance-report-filters">{{ __('attendance_ui.filters') }}</h2>
        @include('attendance.partials.errors')
        <form class="attendance-filters" method="get" action="{{ route($routes.'report') }}" role="search" aria-labelledby="attendance-report-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="attendance-field">
                <label class="form-label" for="attendance-report-date">{{ __('attendance_ui.day_field') }}</label>
                <input class="form-control{{ $filterErrors->has('work_date') ? ' is-invalid' : '' }}" id="attendance-report-date" type="date" name="work_date" value="{{ $values['work_date'] }}" dir="ltr" @if($filterErrors->has('work_date')) aria-invalid="true" aria-describedby="attendance-report-date-error" @endif>
                @if($filterErrors->has('work_date'))<div class="invalid-feedback" id="attendance-report-date-error">{{ $filterErrors->first('work_date') }}</div>@endif
            </div>
            <div class="attendance-field attendance-submit">
                <span class="form-label" aria-hidden="true">&nbsp;</span>
                <button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i><span>{{ __('attendance_ui.apply') }}</span></button>
            </div>
        </form>
        <p class="small text-body-secondary mb-0 mt-3">{{ __('attendance_reports.daily_help') }}</p>
    </div>
</section>

@if($reportUnavailable)
    <div class="alert alert-warning" role="alert" data-attendance-report="unavailable">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@elseif($report !== null)
    <section class="card" aria-labelledby="attendance-report-title" data-attendance-report="ready">
        <div class="card-header"><h2 class="h5 mb-0" id="attendance-report-title"><time datetime="{{ $report['work_date'] }}" dir="ltr">{{ $report['work_date'] }}</time></h2></div>
        <div class="card-body">
            @if($report['days'] === [])
                <p class="mb-0" data-attendance-report-empty>{{ __('attendance_reports.daily_empty') }}</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <caption class="visually-hidden">{{ __('attendance_reports.daily_title') }}</caption>
                        <thead><tr>
                            <th scope="col">{{ __('attendance_ui.columns.person') }}</th><th scope="col">{{ __('attendance_ui.columns.department') }}</th>
                            <th scope="col">{{ __('attendance_reports.first_in') }}</th><th scope="col">{{ __('attendance_reports.last_out') }}</th><th scope="col">{{ __('attendance_reports.sessions') }}</th>
                            <th scope="col">{{ __('attendance_ui.regular_total') }}</th><th scope="col">{{ __('attendance_ui.required') }}</th><th scope="col">{{ __('attendance_ui.deficit') }}</th>
                            <th scope="col">{{ __('attendance_ui.overtime_total') }}</th><th scope="col">{{ __('attendance_ui.columns.status') }}</th>
                        </tr></thead>
                        <tbody>
                        @foreach($report['days'] as $day)
                            @php
                                $status = $day['status'];
                                $counted = array_values(array_filter($day['sessions'], fn (array $row): bool => $row['status'] !== 'voided'));
                                $firstIn = $counted === [] ? null : min(array_column($counted, 'opened_at_utc'));
                                $stillOpen = array_filter($counted, fn (array $row): bool => $row['closed_at_utc'] === null || $row['status'] === 'pending_review') !== [];
                                $lastOut = $counted === [] || $stillOpen ? null : max(array_column($counted, 'closed_at_utc'));
                                $departments = $day['proven_department_id'] !== null ? [$day['proven_department_id']] : array_values(array_unique(array_column($day['sessions'], 'department_id')));
                            @endphp
                            <tr data-report-person="{{ $day['user_id'] }}" data-report-status="{{ $status }}">
                                <th scope="row"><a href="{{ route($routes.'day', ['lang' => $locale, 'work_date' => $day['work_date'], 'user' => $day['user_id']] + ($asOwner || $viewer->role !== 'department_head' ? [] : ['view' => 'team'])) }}" dir="auto">{{ \App\Http\Controllers\AttendanceController::label($names['users'][$day['user_id']] ?? null, $locale) }}</a></th>
                                <td dir="auto">{{ implode('، ', array_map($departmentLabel, $departments)) }}</td>
                                <td>@if($firstIn !== null)@include('attendance.partials.time', ['utc' => $firstIn])@else—@endif</td>
                                <td>@if($lastOut !== null)@include('attendance.partials.time', ['utc' => $lastOut])@else{{ $counted === [] ? '—' : __('attendance_reports.still_open') }}@endif</td>
                                <td>{{ count($day['sessions']) }}</td>
                                <td>{{ $duration($day['regular_seconds']) }}</td>
                                <td>{{ $day['required_regular_seconds'] === null ? __('attendance_ui.undetermined') : $duration($day['required_regular_seconds']) }}</td>
                                <td>{{ $day['regular_deficit_seconds'] === null ? __('attendance_ui.undetermined') : $duration($day['regular_deficit_seconds']) }}</td>
                                <td>{{ $duration($day['overtime_seconds']) }}</td>
                                <td>{{ __('attendance_reports.statuses.'.$status) }}
                                    @if(array_filter(array_column($day['sessions'], 'adjusted')) !== [])<span class="badge bg-label-info">{{ __('attendance_reports.adjusted') }}</span>@endif
                                    @if(array_filter(array_column($day['sessions'], 'auto_closed')) !== [])<span class="badge bg-label-warning">{{ __('attendance_reports.auto_closed') }}</span>@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($report['page'] > 1 || $report['has_more'])
                    <nav class="mt-4" aria-label="{{ __('attendance_reports.pages') }}"><ul class="pagination mb-0">
                        @if($report['page'] > 1)<li class="page-item"><a class="page-link" href="{{ $pageUrl($report['page'] - 1) }}">{{ __('attendance_reports.previous') }}</a></li>@endif
                        @if($report['has_more'])<li class="page-item"><a class="page-link" href="{{ $pageUrl($report['page'] + 1) }}">{{ __('attendance_reports.next') }}</a></li>@endif
                    </ul></nav>
                @endif
            @endif
            <p class="alert alert-secondary mt-4 mb-2" role="note">{{ __('attendance_reports.daily_unknown_note') }}</p>
            <div class="attendance-export-area mt-3">
                <p class="small text-body-secondary mb-2">{{ __('attendance_reports.export_pending') }}</p>
                @isset($exportForm)@include('attendance.partials.export', ['exportErrors' => $exportForm['errors']])@endisset
            </div>
        </div>
    </section>
@endif
@endsection
