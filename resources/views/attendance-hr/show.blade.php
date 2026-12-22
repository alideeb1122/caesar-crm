@extends($shellLayout)
@php
    $catalogTitle = __('attendance_hr_ui.title');
    $label = fn (?string $ar, ?string $en): string => ($locale === 'ar' ? $ar : $en) ?: ($ar ?: $en);
    $old = old('command');
    $routesByCommand = ['correct_time' => 'correct-time', 'add_exit' => 'add-exit', 'approve_auto_close' => 'approve-auto-close', 'void_session' => 'void'];
    $byHr = $row->anchor_origin === 'hr' && $row->origin_kind === 'add_session';@endphp
@section('content')
@include('attendance-hr.partials.head', ['heading' => __('attendance_hr_ui.session_title'), 'fieldPrefix' => is_string($old) ? 'attendance-hr-'.$old.'-' : null])
<p><a href="{{ route('staff.attendance-hr.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('attendance_hr_ui.back_queue') }}</a></p>

<div class="attendance-hr-grid">
    <section class="card" aria-labelledby="attendance-hr-effective-title">
        <div class="card-body">
            <h2 class="h5 mb-4" id="attendance-hr-effective-title">{{ __('attendance_hr_ui.effective') }}</h2>
            <dl class="attendance-facts">
                <dt>{{ __('attendance_hr_ui.person') }}</dt>
                <dd><span class="attendance-name" dir="auto">{{ \App\Identity\AccountName::display($row->display_name_ar, $row->display_name_en, $locale) }}</span> <span class="attendance-code" dir="ltr">{{ $row->account_code }}</span></dd>
                <dt>{{ __('attendance_hr_ui.department') }}</dt>
                <dd><span dir="auto">{{ $label($row->department_name_ar, $row->department_name_en) }}</span> <span class="attendance-code" dir="ltr">{{ $row->department_code }}</span>@if($row->department_status !== 'active') <span class="badge bg-label-secondary">{{ __('attendance_hr_ui.department_inactive') }}</span>@endif</dd>
                <dt>{{ __('attendance_hr_ui.type') }}</dt><dd>{{ __('attendance_ui.type_labels.'.$row->session_type) }}</dd>
                <dt>{{ __('attendance_hr_ui.status') }}</dt><dd><span class="badge bg-label-{{ $row->status === 'pending_review' ? 'warning' : ($row->status === 'voided' ? 'secondary' : 'primary') }}">{{ __('attendance_ui.statuses.'.$row->status) }}</span></dd>
                <dt>{{ __('attendance_ui.work_date') }}</dt><dd><time datetime="{{ $row->effective_work_date }}" dir="ltr">{{ $row->effective_work_date }}</time></dd>
                <dt>{{ __('attendance_hr_ui.start') }}</dt><dd>@include('attendance.partials.time', ['utc' => $row->effective_start_at_utc])</dd>
                <dt>{{ __('attendance_hr_ui.end') }}</dt><dd>@if($row->effective_end_at_utc !== null)@include('attendance.partials.time', ['utc' => $row->effective_end_at_utc])@else{{ __('attendance_ui.in_progress') }}@endif</dd>
                @if($row->status === 'open')
                    <dt>{{ __('attendance_hr_ui.auto_close_deadline') }}</dt><dd>@include('attendance.partials.time', ['utc' => \App\Attendance\AttendanceIntervals::autoCloseAt($row->effective_start_at_utc)])</dd>
                @endif
                <dt>{{ __('attendance_hr_ui.counted') }}</dt>
                <dd>@php($seconds = \App\Attendance\AttendanceIntervals::approvedSeconds($row->status, $row->effective_start_at_utc, $row->effective_end_at_utc)){{ $row->status === 'completed' ? __('attendance_ui.duration', ['hours' => intdiv($seconds, 3600), 'minutes' => intdiv($seconds % 3600, 60)]) : __('attendance_ui.not_counted') }}</dd>
            </dl>
        </div>
    </section>
    <section class="card" aria-labelledby="attendance-hr-original-title">
        <div class="card-body">
            <h2 class="h5 mb-4" id="attendance-hr-original-title">{{ __('attendance_hr_ui.original') }}</h2>
            @if($byHr)
                <p class="mb-0">{{ __('attendance_hr_ui.origin_hr') }}</p>
            @else
                <dl class="attendance-facts mb-0">
                    <dt>{{ __('attendance_hr_ui.original_work_date') }}</dt><dd><time datetime="{{ $row->work_date }}" dir="ltr">{{ $row->work_date }}</time></dd>
                    <dt>{{ __('attendance_hr_ui.original_start') }}</dt><dd>@include('attendance.partials.time', ['utc' => $row->opened_at_utc])</dd>
                    <dt>{{ __('attendance_hr_ui.original_end') }}</dt><dd>@if($row->original_end_at_utc !== null)@include('attendance.partials.time', ['utc' => $row->original_end_at_utc])@else{{ __('attendance_ui.none') }}@endif</dd>
                    @if($row->auto_closed_at_utc !== null)
                        <dt>{{ __('attendance_hr_ui.auto_closed_at') }}</dt><dd>@include('attendance.partials.time', ['utc' => $row->auto_closed_at_utc])</dd>
                    @endif
                </dl>
            @endif
        </div>
    </section>
</div>

<section class="card mb-6" id="attendance-hr-actions" aria-labelledby="attendance-hr-actions-title">
    <div class="card-body">
        <h2 class="h5 mb-4" id="attendance-hr-actions-title">{{ __('attendance_hr_ui.actions_title') }}</h2>
        @if($forms === [])
            <p class="mb-0">{{ __('attendance_hr_ui.no_actions') }}</p>
        @elseif(is_array($pending))
            <p class="mb-0">{{ __('attendance_hr_ui.pending_first') }}</p>
        @else
            @foreach($forms as $command => $form)
                <details class="attendance-hr-action" @if($old === $command || (count($forms) > 0 && $loop->first && $old === null && $row->status === 'pending_review')) open @endif>
                    <summary>{{ __('attendance_hr_ui.actions.'.$command) }}</summary>
                    <form data-busy-form method="post" action="{{ route('staff.attendance-hr.'.$routesByCommand[$command], ['lang' => $locale]) }}" novalidate>
                        @csrf
                        @foreach(['idempotency_key', 'session_id', 'version'] as $hidden)<input type="hidden" name="{{ $hidden }}" value="{{ $form[$hidden] }}">@endforeach
                        <p class="form-text">{{ __('attendance_hr_ui.action_help.'.($command === 'correct_time' && $row->status === 'open' ? 'correct_time_open' : $command)) }}</p>
                        @if($command === 'correct_time')
                            @php($shownStart = \App\Attendance\AttendanceHrInput::local($row->effective_start_at_utc))
                            <input type="hidden" name="start_shown" value="{{ $shownStart }}">
                            @include('attendance-hr.partials.field', ['name' => 'start_at', 'label' => __('attendance_hr_ui.start_at'), 'value' => $shownStart])
                            @if($row->status !== 'open')
                                @php($shownEnd = \App\Attendance\AttendanceHrInput::local($row->effective_end_at_utc))
                                <input type="hidden" name="end_shown" value="{{ $shownEnd }}">
                                @include('attendance-hr.partials.field', ['name' => 'end_at', 'label' => __('attendance_hr_ui.end_at'), 'value' => $shownEnd])
                            @endif
                        @elseif($command !== 'void_session')
                            @include('attendance-hr.partials.field', ['name' => 'end_at', 'label' => __($command === 'approve_auto_close' ? 'attendance_hr_ui.actual_end_at' : 'attendance_hr_ui.end_at')])
                        @endif
                        @include('attendance-hr.partials.field', ['name' => 'reason', 'kind' => 'reason', 'label' => __('attendance_hr_ui.reason'), 'help' => __('attendance_hr_ui.reason_help')])
                        @if($command === 'void_session')
                            @php($confirmInvalid = $form['old'] !== [] && $commandErrors->has('confirm'))
                            <div class="form-check mb-4">
                                <input class="form-check-input{{ $confirmInvalid ? ' is-invalid' : '' }}" type="checkbox" name="confirm" value="1" id="attendance-hr-void_session-confirm" required @if($confirmInvalid) aria-invalid="true" aria-describedby="attendance-hr-void_session-confirm-error" @endif>
                                <label class="form-check-label" for="attendance-hr-void_session-confirm">{{ __('attendance_hr_ui.confirm_void') }}</label>
                                @if($confirmInvalid)<div class="invalid-feedback" id="attendance-hr-void_session-confirm-error">{{ $commandErrors->first('confirm') }}</div>@endif
                            </div>
                        @endif
                        <button type="submit" class="btn {{ $command === 'void_session' ? 'btn-outline-danger' : 'btn-primary' }}"><i class="ti tabler-{{ $command === 'void_session' ? 'x' : 'circle-check' }}" aria-hidden="true"></i><span>{{ __('attendance_hr_ui.submit.'.$command) }}</span></button>
                    </form>
                </details>
            @endforeach
        @endif
    </div>
</section>

<section class="card" aria-labelledby="attendance-hr-history-title">
    <div class="card-body">
        <h2 class="h5 mb-4" id="attendance-hr-history-title">{{ __('attendance_hr_ui.history_title') }}</h2>
        @if($history === [])
            <p class="text-body-secondary mb-0">{{ __('attendance_hr_ui.history_empty') }}</p>
        @else
            @if($total > count($history))
                <div class="alert alert-info" role="status">{{ __('attendance_hr_ui.history_truncated', ['shown' => count($history), 'total' => $total]) }}</div>
            @endif
            <ol class="attendance-hr-history">
                @foreach($history as $entry)
                    <li>
                        <p class="mb-1"><strong>{{ __('attendance_hr_ui.kinds.'.$entry['kind']) }}</strong>@if($entry['eligible_attestation']) · {{ __('attendance_hr_ui.history_attested') }}@endif</p>
                        <p class="mb-1 small">{{ __('attendance_hr_ui.history_by') }} <span class="attendance-name" dir="auto">{{ \App\Http\Controllers\AttendanceController::label($actors[$entry['actor_user_id']] ?? null, $locale) }}</span> · {{ __('attendance_hr_ui.history_at') }} @include('attendance.partials.time', ['utc' => $entry['created_at']])</p>
                        <p class="mb-1 attendance-hr-reason" dir="auto">{{ $entry['reason'] }}</p>
                        <dl class="attendance-facts small mb-0">
                            @foreach(['before' => 'history_before', 'after' => 'history_after'] as $side => $key)
                                @if($entry[$side] !== null)
                                    <dt>{{ __('attendance_hr_ui.'.$key) }}</dt>
                                    <dd>{{ __('attendance_ui.statuses.'.$entry[$side]['status']) }} · @include('attendance.partials.time', ['utc' => $entry[$side]['start_at_utc']]) – @if($entry[$side]['end_at_utc'] !== null)@include('attendance.partials.time', ['utc' => $entry[$side]['end_at_utc']])@else{{ __('attendance_ui.none') }}@endif</dd>
                                @endif
                            @endforeach
                        </dl>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</section>
@endsection
