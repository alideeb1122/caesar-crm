@extends($shellLayout)
@php
    $catalogTitle = __('attendance_exceptions.title');
    $label = fn ($row): string => ($locale === 'ar' ? $row->name_ar : $row->name_en) ?: ($row->name_ar ?: $row->name_en);
    $old = $form['old'];
@endphp
@section('content')
@include('attendance-hr.partials.head', ['heading' => __('attendance_exceptions.title'), 'withScript' => $exceptionScope === 'users'])
<p>{{ __('attendance_exceptions.help') }}</p>
<p><a href="{{ route('staff.attendance-hr.index', ['lang' => $locale]) }}">{{ __('attendance_hr_ui.back_queue') }}</a></p>
<section class="card mb-6" aria-labelledby="exception-scope-title">
    <div class="card-body">
        <h2 class="h5" id="exception-scope-title">{{ __('attendance_exceptions.create') }}</h2>
        <form method="get" action="{{ route('staff.attendance-hr.exceptions') }}" class="attendance-filters">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}">
            <div class="attendance-field"><label class="form-label" for="exception-scope">{{ __('attendance_exceptions.scope') }}</label>
                <select class="form-select" id="exception-scope" name="scope">@foreach(__('attendance_exceptions.scopes') as $key => $text)<option value="{{ $key }}" @selected($exceptionScope === $key)>{{ $text }}</option>@endforeach</select>
            </div>
            @if($exceptionScope === 'users')@include('attendance.partials.person')@endif
            <div class="attendance-field attendance-submit"><button class="btn btn-outline-primary" type="submit">{{ __('attendance_exceptions.choose') }}</button></div>
        </form>
        @if($pending === null && ($exceptionScope !== 'users' || $chosen !== null))
            <form data-busy-form method="post" action="{{ route('staff.attendance-hr.exceptions.create', ['lang' => $locale]) }}" class="mt-6">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $form['idempotency_key'] }}"><input type="hidden" name="scope" value="{{ $exceptionScope }}">
                @if($chosen)<p><bdi>{{ \App\Http\Controllers\AttendanceController::label($chosen, $locale) }}</bdi><input type="hidden" name="user_ids[]" value="{{ $chosen->id }}"><input type="hidden" name="user" value="{{ $chosen->id }}"></p>@endif
                @if($exceptionScope === 'departments')
                    <fieldset class="mb-4"><legend class="h6">{{ __('attendance_exceptions.scopes.departments') }}</legend>
                        <p class="form-text">{{ __('attendance_exceptions.departments_help') }}</p>
                        @foreach($departments as $departmentChoice)<div class="form-check"><input class="form-check-input" type="checkbox" name="department_ids[]" value="{{ $departmentChoice->id }}" id="exception-dept-{{ $departmentChoice->id }}" @checked(in_array((int) $departmentChoice->id, $old['department_ids'] ?? [], true))><label class="form-check-label" for="exception-dept-{{ $departmentChoice->id }}"><bdi>{{ $label($departmentChoice) }} · {{ $departmentChoice->code }}</bdi></label></div>@endforeach
                    </fieldset>
                @endif
                <div class="attendance-filters mb-4">
                    <div class="attendance-field"><label class="form-label" for="exception-type">{{ __('attendance_exceptions.type') }}</label><select class="form-select" id="exception-type" name="exception_type">@foreach(__('attendance_exceptions.types') as $key => $text)<option value="{{ $key }}" @selected(($old['exception_type'] ?? '') === $key)>{{ $text }}</option>@endforeach</select></div>
                    @foreach(['start_work_date' => 'start', 'end_work_date' => 'end'] as $field => $text)<div class="attendance-field"><label class="form-label" for="exception-{{ $field }}">{{ __('attendance_exceptions.'.$text) }}</label><input class="form-control" type="date" id="exception-{{ $field }}" name="{{ $field }}" value="{{ $old[$field] ?? '' }}" required></div>@endforeach
                </div>
                <div class="mb-4"><label class="form-label" for="exception-reason">{{ __('attendance_exceptions.reason') }}</label><input class="form-control" id="exception-reason" name="reason" maxlength="1000" value="{{ $old['reason'] ?? '' }}" required></div>
                <button class="btn btn-primary" type="submit">{{ __('attendance_exceptions.create') }}</button>
            </form>
        @endif
    </div>
</section>
<section class="card" aria-labelledby="exceptions-history-title"><div class="card-body">
    <h2 class="h5" id="exceptions-history-title">{{ __('attendance_exceptions.history') }}</h2>
    <form method="get" action="{{ route('staff.attendance-hr.exceptions') }}" class="attendance-filters mb-4">
        <input type="hidden" name="lang" value="{{ $locale }}">
        @foreach(['from' => 'start', 'to' => 'end'] as $field => $text)<div class="attendance-field"><label class="form-label" for="exceptions-{{ $field }}">{{ __('attendance_exceptions.'.$text) }}</label><input class="form-control" id="exceptions-{{ $field }}" name="{{ $field }}" type="date" value="{{ $$field }}" required></div>@endforeach
        <div class="attendance-field attendance-submit"><button class="btn btn-outline-primary" type="submit">{{ __('attendance_ui.find') }}</button></div>
    </form>
    @if($list['has_more'])<p class="alert alert-warning" role="status">{{ __('attendance_exceptions.more') }}</p>@endif
    @forelse($list['rows'] as $exception)
        <article class="border rounded p-4 mb-4">
            <h3 class="h6"><bdi>#{{ $exception->id }}</bdi> · {{ __('attendance_exceptions.types.'.$exception->exception_type) }} · {{ __('attendance_exceptions.scopes.'.$exception->scope) }}</h3>
            <p><bdi>{{ $exception->start_work_date }} — {{ $exception->end_work_date }}</bdi> · <span class="badge bg-label-{{ $exception->cancelled_at ? 'secondary' : 'success' }}">{{ __('attendance_exceptions.'.($exception->cancelled_at ? 'cancelled' : 'active')) }}</span></p>
            @foreach($list['departments'][$exception->id] ?? [] as $target)<p class="mb-1"><bdi>{{ $label($target) }} · {{ $target->code }}</bdi></p>@endforeach
            @foreach($list['users'][$exception->id] ?? [] as $target)<p class="mb-1"><bdi>{{ \App\Http\Controllers\AttendanceController::label($target, $locale) }}</bdi></p>@endforeach
            <p class="text-break" dir="auto">{{ $exception->reason }}</p>
            @if($exception->cancelled_at)<p class="text-break" dir="auto">{{ $exception->cancel_reason }}</p>
            @elseif($pending === null)
                <details @if((string) ($cancelOld['id'] ?? '') === (string) $exception->id) open @endif><summary>{{ __('attendance_exceptions.cancel') }}</summary><form data-busy-form method="post" action="{{ route('staff.attendance-hr.exceptions.cancel', ['lang' => $locale]) }}" class="mt-3">
                    @csrf<input type="hidden" name="idempotency_key" value="{{ bin2hex(random_bytes(16)) }}"><input type="hidden" name="id" value="{{ $exception->id }}">
                    <input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}">
                    <label class="form-label" for="exception-cancel-{{ $exception->id }}">{{ __('attendance_exceptions.cancel_reason') }}</label><input class="form-control mb-3" id="exception-cancel-{{ $exception->id }}" name="reason" maxlength="1000" value="{{ (string) ($cancelOld['id'] ?? '') === (string) $exception->id ? ($cancelOld['reason'] ?? '') : '' }}" required><button class="btn btn-outline-danger" type="submit">{{ __('attendance_exceptions.cancel') }}</button>
                </form></details>
            @endif
        </article>
    @empty<p>{{ __('attendance_exceptions.empty') }}</p>@endforelse
</div></section>
@endsection
