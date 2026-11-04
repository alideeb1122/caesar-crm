@extends($shellLayout)
@php
    $catalogTitle = __('attendance_reports.month_title');
    $duration = fn (int $seconds): string => __('attendance_ui.duration', ['hours' => intdiv($seconds, 3600), 'minutes' => sprintf('%02d', intdiv($seconds % 3600, 60))]);
    $back = route($routes.'index', ['lang' => $locale] + ($scope === 'team' ? ['view' => 'team'] : []));
    $dayUrl = fn (string $date): string => route($routes.'day', ['lang' => $locale, 'work_date' => $date] + ($scope === 'team' ? ['view' => 'team'] : [])
        + ($values['user'] !== '' ? ['user' => $values['user']] : []));
@endphp
@section('content')
@include('attendance.partials.assets', ['withScript' => $scope !== 'mine'])
<div class="page-heading">
    <div><h1>{{ __('attendance_reports.month_title') }}</h1><p><a href="{{ $back }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('attendance_ui.back') }}</a></p></div>
</div>
@if($auxUnavailable ?? false)
    <div class="alert alert-warning" role="alert">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@endif
<section class="card mb-6" aria-labelledby="attendance-month-filters">
    <div class="card-body">
        <h2 class="h5" id="attendance-month-filters">{{ __('attendance_ui.filters') }}</h2>
        @include('attendance.partials.errors')
        <form class="attendance-filters" method="get" action="{{ route($routes.'month') }}" role="search" aria-labelledby="attendance-month-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            @if($scope === 'team')<input type="hidden" name="view" value="team">@endif
            <div class="attendance-field">
                <label class="form-label" for="attendance-month">{{ __('attendance_reports.month') }}</label>
                <input class="form-control{{ $filterErrors->has('month') ? ' is-invalid' : '' }}" id="attendance-month" type="month" name="month" value="{{ $values['month'] }}" dir="ltr" @if($filterErrors->has('month')) aria-invalid="true" aria-describedby="attendance-month-error" @endif>
                @if($filterErrors->has('month'))<div class="invalid-feedback" id="attendance-month-error">{{ $filterErrors->first('month') }}</div>@endif
            </div>
            @if($scope !== 'mine')
                @include('attendance.partials.person', ['personRequired' => true, 'optionsPeriod' => ['month' => $values['month']]])
            @endif
            <div class="attendance-field attendance-submit">
                <span class="form-label" aria-hidden="true">&nbsp;</span>
                <button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i><span>{{ __('attendance_ui.apply') }}</span></button>
            </div>
        </form>
    </div>
</section>

@if($monthUnavailable)
    <div class="alert alert-warning" role="alert" data-attendance-month="unavailable">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@elseif($needsPerson)
    <p class="text-body-secondary">{{ __('attendance_reports.pick_person') }}</p>
@elseif($month !== null)
    <section class="card" aria-labelledby="attendance-month-title" data-attendance-month="ready">
        <div class="card-header">
            <h2 class="h5 mb-1" id="attendance-month-title"><bdi dir="ltr">{{ $month['month'] }}</bdi>
                @if($scope !== 'mine')<span class="attendance-name" dir="auto"> · {{ \App\Http\Controllers\AttendanceController::label($names['users'][$month['user_id']] ?? null, $locale) }}</span>@endif
            </h2>
            @if($month['through_work_date'] !== null)<p class="small text-body-secondary mb-0">{{ __('attendance_reports.through', ['date' => $month['through_work_date']]) }}</p>@endif
        </div>
        <div class="card-body">
            @if($month['days'] === [])
                <p class="mb-0">{{ __('attendance_reports.future_month') }}</p>
            @else
                <dl class="attendance-facts attendance-summary">
                    @foreach($month['days_by_status'] as $status => $count)
                        <dt>{{ __('attendance_reports.statuses.'.$status) }}</dt><dd data-month-count="{{ $status }}">{{ $count }}</dd>
                    @endforeach
                    <dt>{{ __('attendance_reports.coverage') }}</dt><dd data-month-coverage="{{ $month['known_days'] }}/{{ $month['closed_days'] }}">{{ __('attendance_reports.coverage_value', ['known' => $month['known_days'], 'closed' => $month['closed_days'], 'unknown' => $month['unknown_days']]) }}</dd>
                    <dt>{{ __('attendance_reports.required_days') }}</dt><dd data-month-proven="required_days">{{ $month['required_days'] }}</dd>
                    <dt>{{ __('attendance_reports.not_recorded_days') }}</dt><dd data-month-proven="not_recorded_days">{{ $month['not_recorded_days'] }}</dd>
                    <dt>{{ __('attendance_ui.regular_total') }}</dt><dd>{{ $duration($month['regular_seconds']) }}</dd>
                    <dt>{{ __('attendance_reports.required_known') }}</dt><dd>{{ $duration($month['known_required_regular_seconds']) }}</dd>
                    <dt>{{ __('attendance_reports.deficit_known') }}</dt><dd>{{ $duration($month['known_regular_deficit_seconds']) }}</dd>
                    <dt>{{ __('attendance_reports.required_total') }}</dt><dd data-month-total="required">{{ $month['required_regular_seconds'] === null ? __('attendance_ui.undetermined') : $duration($month['required_regular_seconds']) }}</dd>
                    <dt>{{ __('attendance_reports.deficit_total') }}</dt><dd data-month-total="deficit">{{ $month['regular_deficit_seconds'] === null ? __('attendance_ui.undetermined') : $duration($month['regular_deficit_seconds']) }}</dd>
                    <dt>{{ __('attendance_ui.overtime_total') }}</dt><dd>{{ $duration($month['overtime_seconds']) }}</dd>
                    <dt>{{ __('attendance_reports.adjusted') }}</dt><dd>{{ $month['adjusted_sessions'] }}</dd>
                    <dt>{{ __('attendance_reports.auto_closed') }}</dt><dd>{{ $month['auto_closed_sessions'] }}</dd>
                </dl>
                <p class="alert alert-secondary" role="note">{{ __('attendance_reports.unknown_note') }}</p>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <caption class="visually-hidden">{{ __('attendance_reports.month_title') }}</caption>
                        <thead><tr><th scope="col">{{ __('attendance_ui.columns.work_date') }}</th><th scope="col">{{ __('attendance_ui.columns.status') }}</th>
                            <th scope="col">{{ __('attendance_ui.regular_total') }}</th><th scope="col">{{ __('attendance_ui.deficit') }}</th><th scope="col">{{ __('attendance_ui.overtime_total') }}</th><th scope="col">{{ __('attendance_reports.sessions') }}</th></tr></thead>
                        <tbody>
                        @foreach($month['days'] as $day)
                            <tr data-month-day="{{ $day['status'] }}">
                                <td><a href="{{ $dayUrl($day['work_date']) }}"><time datetime="{{ $day['work_date'] }}" dir="ltr">{{ $day['work_date'] }}</time></a></td>
                                <td>{{ __('attendance_reports.statuses.'.$day['status']) }}</td>
                                <td>{{ $duration($day['regular_seconds']) }}</td>
                                <td>{{ $day['regular_deficit_seconds'] === null ? __('attendance_ui.undetermined') : $duration($day['regular_deficit_seconds']) }}</td>
                                <td>{{ $duration($day['overtime_seconds']) }}</td>
                                <td>{{ $day['sessions'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="attendance-export-area mt-3">
                    <p class="small text-body-secondary mb-2">{{ __('attendance_reports.export_pending') }}</p>
                    @isset($exportForm)@include('attendance.partials.export', ['exportErrors' => $exportForm['errors']])@endisset
                </div>
            @endif
        </div>
    </section>
@endif
@endsection
