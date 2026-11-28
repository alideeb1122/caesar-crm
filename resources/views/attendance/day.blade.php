@extends($shellLayout)
@php
    $catalogTitle = __('attendance_ui.title');
    $duration = fn (int $seconds): string => __('attendance_ui.duration', ['hours' => intdiv($seconds, 3600), 'minutes' => sprintf('%02d', intdiv($seconds % 3600, 60))]);
    $back = route($routes.'index', ['lang' => $locale] + ($scope === 'team' ? ['view' => 'team'] : []));
    if ($summary !== null) {
        $known = $summary['requirement_known'];
        // Null is undetermined or not final; it is never shown as zero or as "complete".
        $deficit = match (true) {
            ! $known => __('attendance_ui.undetermined'),
            $summary['regular_deficit_seconds'] !== null => $summary['regular_deficit_seconds'] === 0 ? __('attendance_ui.no_shortfall') : $duration($summary['regular_deficit_seconds']),
            $summary['open_sessions'] > 0 || $summary['pending_review_sessions'] > 0 => __('attendance_ui.deficit_open'),
            default => __('attendance_ui.deficit_day_open'),
        };
    }
@endphp
@section('content')
@include('attendance.partials.assets', ['withScript' => $scope !== 'mine'])
<div class="page-heading">
    <div><h1>{{ __('attendance_ui.day_title') }}</h1><p><a href="{{ $back }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('attendance_ui.back') }}</a></p></div>
</div>
@if($auxUnavailable ?? false)
    <div class="alert alert-warning" role="alert">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@endif
<section class="card mb-6" aria-labelledby="attendance-day-filters">
    <div class="card-body">
        <h2 class="h5" id="attendance-day-filters">{{ __('attendance_ui.filters') }}</h2>
        @include('attendance.partials.errors')
        <form class="attendance-filters" method="get" action="{{ route($routes.'day') }}" role="search" aria-labelledby="attendance-day-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            @if($scope === 'team')<input type="hidden" name="view" value="team">@endif
            <div class="attendance-field">
                <label class="form-label" for="attendance-work_date">{{ __('attendance_ui.day_field') }}</label>
                <input class="form-control{{ $filterErrors->has('work_date') ? ' is-invalid' : '' }}" id="attendance-work_date" type="date" name="work_date" value="{{ $values['work_date'] }}" dir="ltr" @if($filterErrors->has('work_date')) aria-invalid="true" aria-describedby="attendance-work_date-error" @endif>
                @if($filterErrors->has('work_date'))<div class="invalid-feedback" id="attendance-work_date-error">{{ $filterErrors->first('work_date') }}</div>@endif
            </div>
            @if($scope !== 'mine')
                @include('attendance.partials.person', ['personRequired' => true, 'optionsPeriod' => ['work_date' => $values['work_date']]])
            @endif
            <div class="attendance-field attendance-submit">
                <button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i><span>{{ __('attendance_ui.apply') }}</span></button>
            </div>
        </form>
    </div>
</section>

@if($summaryUnavailable)
    <div class="alert alert-warning" role="alert">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@elseif($needsPerson)
    <p class="text-body-secondary">{{ __('attendance_ui.pick_person') }}</p>
@elseif($summary !== null)
    <section class="card" aria-labelledby="attendance-day-title">
        <div class="card-header">
            <h2 class="h5 mb-1" id="attendance-day-title">
                <time datetime="{{ $summary['work_date'] }}" dir="ltr">{{ $summary['work_date'] }}</time>
                @if($scope !== 'mine')<span class="attendance-name" dir="auto"> · {{ \App\Http\Controllers\AttendanceController::label($names['users'][$summary['user_id']] ?? null, $locale) }}</span>@endif
            </h2>
        </div>
        <div class="card-body">
            <dl class="attendance-facts attendance-summary">
                <dt>{{ __('attendance_ui.regular_total') }}</dt><dd>{{ $duration($summary['regular_seconds']) }}</dd>
                <dt>{{ __('attendance_ui.overtime_total') }}</dt><dd>{{ $duration($summary['overtime_seconds']) }}</dd>
                <dt>{{ __('attendance_ui.required') }}</dt><dd>{{ $known ? $duration($summary['required_regular_seconds']) : __('attendance_ui.undetermined') }}@if($summary['day_exempt'] ?? false) <span class="badge bg-label-info">{{ __('attendance_ui.day_exempt') }}</span>@endif @if($summary['day_on_leave'] ?? false)<span class="badge bg-label-info" data-attendance-on-leave>{{ __('attendance_leave.day_on_leave') }}</span>@endif</dd>
                <dt>{{ __('attendance_ui.remaining') }}</dt><dd>{{ $summary['remaining_regular_seconds'] === null ? __('attendance_ui.undetermined') : $duration($summary['remaining_regular_seconds']) }}</dd>
                <dt>{{ __('attendance_ui.deficit') }}</dt><dd data-attendance-deficit>{{ $deficit }}</dd>
                <dt>{{ __('attendance_ui.open_sessions') }}</dt><dd>{{ $summary['open_sessions'] }}</dd>
                <dt>{{ __('attendance_ui.pending_sessions') }}</dt><dd>{{ $summary['pending_review_sessions'] }}</dd>
            </dl>
            @if(! $known)<p class="alert alert-secondary" role="note">{{ __('attendance_ui.undetermined_help') }}</p>@endif
            <p class="small text-body-secondary">{{ __('attendance_ui.overtime_note') }} @if($summary['pending_review_sessions'] > 0){{ __('attendance_ui.pending_note') }}@endif {{ __('attendance_ui.times_note') }}</p>
            @if($summary['sessions'] === [])
                <p class="text-body-secondary mb-0">{{ __('attendance_ui.empty_day') }}</p>
            @else
                @include('attendance.partials.sessions', ['rows' => $summary['sessions'], 'showPerson' => false, 'dayLinks' => false, 'caption' => __('attendance_ui.day_title')])
            @endif
        </div>
    </section>
@endif
@endsection
