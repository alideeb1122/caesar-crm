@extends($shellLayout)
@php
    $catalogTitle = __('attendance_ui.title');
    $viewRole = $viewer->role;
    $open = $clock['open'] ?? null;
    $overdue = $open !== null && $clock['server_time_utc'] >= $open['auto_close_at_utc'];
    $commandError = $commandErrors->first('command');
    $texts = collect(['sending', 'outcome_unknown', 'not_found_yet', 'checking', 'check_failed', 'session_ended', 'expired', 'throttled', 'denied',
        'storage_unavailable', 'recovered', 'elapsed', 'clocked_in', 'clocked_out', 'replayed', 'recorded'])
        ->mapWithKeys(fn (string $key): array => [$key => __('attendance_ui.'.$key)])->all();
    $teamUrl = fn (string $view): string => route($routes.'index', ['lang' => $locale] + ($view === 'team' ? ['view' => 'team'] : []));
    $pageUrl = fn (int $page): string => route($routes.'index', ['lang' => $locale, 'page' => $page] + array_diff_key($context, ['page' => true]));
@endphp
@section('content')
@include('attendance.partials.assets', ['withScript' => true])
<div class="page-heading">
    <div><h1>{{ __('attendance_ui.title') }}</h1><p>{{ __('attendance_ui.help.'.$viewRole) }}</p></div>
</div>
<nav class="mb-4" aria-label="{{ __('attendance_reports.nav') }}" data-attendance-reports>
    <a href="{{ route($routes.'month', ['lang' => $locale] + ($scope === 'team' ? ['view' => 'team'] : [])) }}"><i class="ti tabler-calendar-stats" aria-hidden="true"></i> {{ __('attendance_reports.month_title') }}</a>
    @if($viewer->role !== 'employee')
        · <a href="{{ route($routes.'report', ['lang' => $locale]) }}"><i class="ti tabler-table" aria-hidden="true"></i> {{ __('attendance_reports.daily_title') }}</a>
    @endif
</nav>
{{-- EMP-LEAVE: nothing about leave is rendered while the feature is off (D-110); LeaveRequests rechecks the account itself. --}}
@if(\App\Attendance\LeaveRequests::enabled() && ($asOwner || \App\Attendance\LeaveAccess::eligible($viewRole, $department ?? null)))
    <section class="card mb-6" aria-labelledby="attendance-leave-title" data-attendance-leave>
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <h2 class="h5 mb-1" id="attendance-leave-title">{{ __('attendance_leave.title') }}</h2>
                <p class="mb-0 text-body-secondary">{{ __('attendance_leave.entry.'.$viewRole) }}</p>
            </div>
            <a class="btn {{ $viewRole === 'employee' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route($routes.'leave.index', ['lang' => $locale] + ($viewRole === 'employee' ? [] : ['view' => 'waiting'])) }}">
                <i class="ti tabler-{{ $viewRole === 'employee' ? 'calendar' : 'checklist' }}" aria-hidden="true"></i><span>{{ __($viewRole === 'employee' ? 'attendance_leave.submit_entry' : 'attendance_leave.review_entry') }}</span>
            </a>
        </div>
    </section>
@endif
@if($auxUnavailable ?? false)
    <div class="alert alert-warning" role="alert">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@endif

@if($recorder)
    <section class="card mb-6 attendance-clock" id="attendance-clock" aria-labelledby="attendance-clock-title" aria-busy="false"
        data-attendance-clock data-account="{{ $user->id }}" data-attempt-url="{{ route('staff.attendance.attempt', ['lang' => $locale]) }}"
        data-clock-in-url="{{ route('staff.attendance.clock-in', ['lang' => $locale]) }}" data-clock-out-url="{{ route('staff.attendance.clock-out', ['lang' => $locale]) }}" data-csrf="{{ csrf_token() }}"
        data-texts='@json($texts)'>
        <div class="card-body">
            <h2 class="h5 mb-4" id="attendance-clock-title">{{ __('attendance_ui.clock_title') }}</h2>
            @if($commandError)
                <div class="alert alert-danger" role="alert" tabindex="-1" data-error-summary>{{ $commandError }}</div>
            @endif
            <div class="alert alert-danger" role="alert" data-attendance-message hidden></div>
            {{-- After a refusal the shown state may be stale (e.g. an automatic closure): reload the server state, no new attempt. --}}
            <p data-attendance-refresh hidden><a class="btn btn-outline-primary" href="{{ route($routes.'index', ['lang' => $locale]) }}"><i class="ti tabler-history" aria-hidden="true"></i><span>{{ __('attendance_ui.refresh_state') }}</span></a></p>
            <div class="alert alert-warning attendance-pending" role="alert" data-attendance-pending hidden>
                <p class="mb-3" data-attendance-pending-text></p>
                <div class="attendance-actions">
                    <button type="button" class="btn btn-warning" data-attendance-check><i class="ti tabler-search" aria-hidden="true"></i><span>{{ __('attendance_ui.check_outcome') }}</span></button>
                    <button type="button" class="btn btn-outline-warning" data-attendance-retry><i class="ti tabler-history" aria-hidden="true"></i><span>{{ __('attendance_ui.retry_same') }}</span></button>
                    <a class="btn btn-outline-secondary" href="{{ route('login', ['lang' => $locale]) }}" data-attendance-login hidden><i class="ti tabler-lock" aria-hidden="true"></i><span>{{ __('attendance_ui.sign_in') }}</span></a>
                </div>
            </div>
            <p class="visually-hidden" role="status" aria-live="polite" data-attendance-live></p>

            @if($clockUnavailable)
                <div class="alert alert-warning mb-0" role="alert">{{ __('attendance_ui.current_unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif <a href="{{ route($routes.'index', ['lang' => $locale]) }}">{{ __('attendance_ui.reload') }}</a></div>
            @elseif($open !== null)
                <dl class="attendance-facts">
                    <dt>{{ __('attendance_ui.open_since', ['type' => __('attendance_ui.types.'.$open['session_type'])]) }}</dt>
                    <dd>@include('attendance.partials.time', ['utc' => $open['opened_at_utc']])</dd>
                    <dt>{{ __('attendance_ui.work_date') }}</dt>
                    <dd><time datetime="{{ $open['work_date'] }}" dir="ltr">{{ $open['work_date'] }}</time></dd>
                    <dt>{{ __('attendance_ui.auto_close_at') }}</dt>
                    <dd>@include('attendance.partials.time', ['utc' => $open['auto_close_at_utc']])</dd>
                </dl>
                <p class="text-body-secondary small" data-attendance-elapsed data-opened-at="{{ $open['opened_at_utc'] }}" data-server-now="{{ $clock['server_time_utc'] }}" hidden></p>
                @if($overdue)
                    <div class="alert alert-warning" role="alert"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('attendance_ui.overdue') }} <a href="{{ route($routes.'index', ['lang' => $locale]) }}">{{ __('attendance_ui.reload') }}</a></div>
                @endif
                <div class="attendance-actions">
                    @php($form = $forms['out'])
                    <form method="post" action="{{ route('staff.attendance.clock-out', ['lang' => $locale]) }}" data-attendance-command="clock_out">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ $form['idempotency_key'] }}">
                        <input type="hidden" name="session_id" value="{{ $form['session_id'] }}">
                        <input type="hidden" name="version" value="{{ $form['version'] }}">
                        <input type="hidden" name="type" value="{{ $form['type'] }}">
                        <button type="submit" class="btn btn-primary attendance-command"><i class="ti tabler-circle-check" aria-hidden="true"></i><span>{{ __('attendance_ui.end_session') }}</span></button>
                    </form>
                </div>
            @else
                <dl class="attendance-facts">
                    <dt>{{ __('attendance_ui.work_date') }}</dt>
                    <dd><time datetime="{{ $clock['work_date'] }}" dir="ltr">{{ $clock['work_date'] }}</time></dd>
                    <dt>{{ __('attendance_ui.last_movement') }}</dt>
                    <dd>@if($clock['last_movement_at_utc'] !== null)@include('attendance.partials.time', ['utc' => $clock['last_movement_at_utc']])@else{{ __('attendance_ui.no_movement') }}@endif</dd>
                </dl>
                <p class="mb-4">{{ __('attendance_ui.no_open') }}</p>
                <div class="attendance-actions">
                    @foreach($forms as $name => $form)
                        <form method="post" action="{{ route('staff.attendance.clock-in', ['lang' => $locale]) }}" data-attendance-command="clock_in">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ $form['idempotency_key'] }}">
                            <input type="hidden" name="type" value="{{ $form['type'] }}">
                            <button type="submit" class="btn {{ $name === 'regular' ? 'btn-primary' : 'btn-outline-primary' }} attendance-command"><i class="ti tabler-{{ $name === 'regular' ? 'clock' : 'plus' }}" aria-hidden="true"></i><span>{{ __('attendance_ui.start_'.$name) }}</span></button>
                        </form>
                    @endforeach
                </div>
            @endif
            <p class="small text-body-secondary mt-4 mb-0">{{ __('attendance_ui.times_note') }}</p>
        </div>
    </section>
@endif

@if($viewRole === 'department_head')
    <nav class="nav nav-pills attendance-views mb-4" aria-label="{{ __('attendance_ui.views') }}">
        @foreach(['mine' => 'user', 'team' => 'users'] as $view => $icon)
            <a class="nav-link {{ $scope === $view ? 'active' : '' }}" href="{{ $teamUrl($view) }}" @if($scope === $view) aria-current="page" @endif><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i><span>{{ __('attendance_ui.view_'.$view) }}</span></a>
        @endforeach
    </nav>
@endif

<section class="card" aria-labelledby="attendance-history-title">
    <div class="card-header">
        <h2 class="h5 mb-1" id="attendance-history-title">{{ __('attendance_ui.history.'.$scope) }}</h2>
        @if($scope === 'team')<p class="small text-body-secondary mb-0">{{ __('attendance_ui.team_note') }}</p>@endif
    </div>
    <div class="card-body">
        @include('attendance.partials.errors')
        <form class="attendance-filters" method="get" action="{{ route($routes.'index') }}" role="search" aria-label="{{ __('attendance_ui.filters') }}">
            <input type="hidden" name="lang" value="{{ $locale }}">
            @if($scope === 'team')<input type="hidden" name="view" value="team">@endif
            @foreach(['from', 'to'] as $field)
                <div class="attendance-field">
                    <label class="form-label" for="attendance-{{ $field }}">{{ __('attendance_ui.'.$field) }}</label>
                    <input class="form-control{{ $filterErrors->has($field) || $filterErrors->has('range') ? ' is-invalid' : '' }}" id="attendance-{{ $field }}" type="date" name="{{ $field }}" value="{{ $values[$field] }}" dir="ltr" aria-describedby="attendance-range-help{{ $filterErrors->has($field) ? ' attendance-'.$field.'-error' : '' }}" @if($filterErrors->has($field) || $filterErrors->has('range')) aria-invalid="true" @endif>
                    @if($filterErrors->has($field))<div class="invalid-feedback" id="attendance-{{ $field }}-error">{{ $filterErrors->first($field) }}</div>@endif
                </div>
            @endforeach
            @if($scope !== 'mine')
                @include('attendance.partials.person', ['personRequired' => false])
            @endif
            <div class="attendance-field attendance-submit">
                <span class="form-label" aria-hidden="true">&nbsp;</span>
                <button type="submit" class="btn btn-outline-primary"><i class="ti tabler-search" aria-hidden="true"></i><span>{{ __('attendance_ui.apply') }}</span></button>
            </div>
            <p class="form-text attendance-range-help" id="attendance-range-help">{{ __('attendance_ui.range_help') }}</p>
        </form>

        @if($listUnavailable)
            <div class="alert alert-warning mb-0" role="alert">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
        @elseif($list === null)
            {{-- Invalid filters: nothing was read, so nothing is claimed about the period. --}}
        @elseif($list['rows'] === [])
            <p class="text-body-secondary mb-0">{{ __('attendance_ui.empty') }}</p>
        @else
            @include('attendance.partials.sessions', ['rows' => $list['rows'], 'showPerson' => $scope !== 'mine', 'dayLinks' => true, 'caption' => __('attendance_ui.history.'.$scope)])
            @if($list['page'] > 1 || $list['has_more'])
                <nav class="attendance-pages" aria-label="{{ __('attendance_ui.pages') }}">
                    @if($list['page'] > 1)<a class="btn btn-sm btn-outline-secondary" href="{{ $pageUrl($list['page'] - 1) }}" rel="prev">{{ __('attendance_ui.previous_page') }}</a>@endif
                    <span>{{ __('attendance_ui.page', ['page' => $list['page']]) }}</span>
                    @if($list['has_more'] && $list['page'] < 1000)<a class="btn btn-sm btn-outline-secondary" href="{{ $pageUrl($list['page'] + 1) }}" rel="next">{{ __('attendance_ui.next_page') }}</a>@endif
                </nav>
            @endif
        @endif
        @if($scope === 'mine')
            <p class="mt-4 mb-0"><a href="{{ route($routes.'day', ['lang' => $locale]) }}"><i class="ti tabler-chart-bar" aria-hidden="true"></i> {{ __('attendance_ui.day_summary') }}</a></p>
        @endif
    </div>
</section>
@endsection
