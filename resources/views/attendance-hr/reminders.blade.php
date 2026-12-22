@extends($shellLayout)
@php
    $catalogTitle = __('attendance_reminders.title');
    $old = $form['old'] ?? [];
    $state = fn (array $setting): string => $setting['enabled'] ? __('attendance_reminders.at', ['time' => $setting['time']]) : __('attendance_reminders.disabled');
@endphp
@section('content')
@include('attendance-hr.partials.head', ['heading' => __('attendance_reminders.title'), 'withScript' => true])
<p>{{ __('attendance_reminders.help') }}</p>
<p><a href="{{ route('staff.attendance-hr.index', ['lang' => $locale]) }}">{{ __('attendance_hr_ui.back_queue') }}</a></p>
@if($unavailable)
    <div class="alert alert-warning" role="alert">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@endif
<section class="card mb-6" aria-labelledby="reminder-person-title">
    <div class="card-body">
        <h2 class="h5" id="reminder-person-title">{{ __('attendance_reminders.person') }}</h2>
        <form method="get" action="{{ route('staff.attendance-hr.reminders') }}" class="attendance-filters" role="search" aria-labelledby="reminder-person-title">
            <input type="hidden" name="lang" value="{{ $locale }}">
            @include('attendance.partials.person')
            <div class="attendance-field attendance-submit"><button class="btn btn-outline-primary" type="submit"><i class="ti tabler-search" aria-hidden="true"></i><span>{{ __('attendance_ui.apply') }}</span></button></div>
        </form>
    </div>
</section>
@if($chosen !== null && $settings !== null)
    <section class="card mb-6" aria-labelledby="reminder-current-title" data-reminder-current="{{ $settings['current']['enabled'] ? 'enabled' : 'disabled' }}">
        <div class="card-body">
            <h2 class="h5" id="reminder-current-title"><bdi>{{ \App\Http\Controllers\AttendanceController::label($chosen, $locale) }}</bdi></h2>
            <dl class="attendance-facts">
                <dt>{{ __('attendance_reminders.work_date') }}</dt><dd><time datetime="{{ $settings['work_date'] }}" dir="ltr">{{ $settings['work_date'] }}</time></dd>
                <dt>{{ __('attendance_reminders.current') }}</dt><dd>{{ $state($settings['current']) }}@if($settings['current']['id'] === null) <span class="badge bg-label-secondary">{{ __('attendance_reminders.default') }}</span>@endif</dd>
            </dl>
            <p class="small text-body-secondary mb-0">{{ __('attendance_reminders.boundary_note') }}</p>
            @if($pending === null && $form !== null)
                <form data-busy-form method="post" action="{{ route('staff.attendance-hr.reminders.set', ['lang' => $locale]) }}" class="mt-6" novalidate>
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $form['idempotency_key'] }}"><input type="hidden" name="user_id" value="{{ $chosen->id }}">
                    <div class="attendance-filters mb-4">
                        <div class="attendance-field"><label class="form-label" for="reminder-effective_from">{{ __('attendance_reminders.effective_from') }}</label>
                            <input class="form-control" type="date" id="reminder-effective_from" name="effective_from" min="{{ $settings['work_date'] }}" value="{{ $old['effective_from'] ?? $settings['work_date'] }}" dir="ltr" required></div>
                        <div class="attendance-field"><label class="form-label" for="reminder-enabled">{{ __('attendance_reminders.enabled') }}</label>
                            <select class="form-select" id="reminder-enabled" name="enabled">
                                <option value="1" @selected(($old['enabled'] ?? '1') === '1')>{{ __('attendance_reminders.on') }}</option>
                                <option value="0" @selected(($old['enabled'] ?? '1') === '0')>{{ __('attendance_reminders.off') }}</option>
                            </select></div>
                        <div class="attendance-field"><label class="form-label" for="reminder-time">{{ __('attendance_reminders.time') }}</label>
                            <input class="form-control" type="time" id="reminder-time" name="time" step="60" value="{{ $old['time'] ?? ($settings['current']['time'] ?? \App\Attendance\AttendanceReminders::DEFAULT_TIME) }}" dir="ltr" aria-describedby="reminder-time-help">
                            <p class="form-text mb-0" id="reminder-time-help">{{ __('attendance_reminders.time_help') }}</p></div>
                    </div>
                    <div class="mb-4"><label class="form-label" for="reminder-reason">{{ __('attendance_reminders.reason') }}</label><input class="form-control" id="reminder-reason" name="reason" maxlength="1000" value="{{ $old['reason'] ?? '' }}" required></div>
                    <button class="btn btn-primary" type="submit"><i class="ti tabler-device-floppy" aria-hidden="true"></i><span>{{ __('attendance_reminders.save') }}</span></button>
                </form>
            @endif
        </div>
    </section>
    <section class="card" aria-labelledby="reminder-history-title"><div class="card-body">
        <h2 class="h5" id="reminder-history-title">{{ __('attendance_reminders.history') }}</h2>
        @if($settings['versions'] === [])
            <p class="mb-0">{{ __('attendance_reminders.no_versions') }}</p>
        @else
            <div class="table-responsive"><table class="table table-sm">
                <caption class="visually-hidden">{{ __('attendance_reminders.history') }}</caption>
                <thead><tr><th scope="col">{{ __('attendance_reminders.effective_from') }}</th><th scope="col">{{ __('attendance_reminders.current') }}</th><th scope="col">{{ __('attendance_reminders.reason') }}</th><th scope="col">{{ __('attendance_reminders.recorded') }}</th></tr></thead>
                <tbody>
                @foreach($settings['versions'] as $version)
                    <tr><td><time datetime="{{ $version['effective_from'] }}" dir="ltr">{{ $version['effective_from'] }}</time></td><td>{{ $state($version) }}</td>
                        <td class="text-break" dir="auto">{{ $version['reason'] }}</td><td>@include('attendance.partials.time', ['utc' => $version['created_at']])</td></tr>
                @endforeach
                </tbody>
            </table></div>
            @if($settings['has_more'])<p class="alert alert-warning mb-0" role="status">{{ __('attendance_reminders.more') }}</p>@endif
        @endif
    </div></section>
@elseif($chosen === null && ! $unavailable)
    <p class="text-body-secondary">{{ __('attendance_reminders.pick_person') }}</p>
@endif
@endsection
