@extends($shellLayout)
{{-- Rows come only from LeaveRequests, already scoped to this viewer; a decision form appears only at the viewer's own stage. --}}
@php
    $routes = $area.'.attendance.leave.';
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: $ar);
    $damascus = fn (?string $utc): string => $utc === null ? '' : \App\Reservations\GroundReminders::local($utc);
    $invalid = fn (string $field): string => $errors->has($field) ? ' is-invalid' : '';
    $deciding = \App\Attendance\LeaveAccess::waiting($viewer) !== [];
    $badge = ['pending_head' => 'warning', 'pending_hr' => 'info', 'approved' => 'success', 'rejected' => 'danger'];
@endphp
@section('content')
@include('attendance.partials.assets')
<div class="page-heading"><div><h1>{{ __('attendance_leave.title') }}</h1><p>{{ __('attendance_leave.help.'.$viewer->role) }}</p></div></div>
<nav class="mb-4" aria-label="{{ __('attendance_ui.title') }}"><a href="{{ route($area.'.attendance.index', ['lang' => $locale]) }}"><i class="ti tabler-clock" aria-hidden="true"></i> {{ __('attendance_leave.back') }}</a></nav>
@if(session('status'))<div class="alert alert-success" role="status" tabindex="-1" data-leave-status>{{ session('status') }}</div>@endif
@if($errors->has('form'))<div class="alert alert-danger" role="alert" tabindex="-1">{{ $errors->first('form') }}</div>@endif

@if($canSubmit)
    <section class="card mb-6" aria-labelledby="leave-form-title" id="leave-form">
        <div class="card-header"><h2 id="leave-form-title" class="h5 mb-0"><i class="ti tabler-calendar" aria-hidden="true"></i> {{ __('attendance_leave.submit_entry') }}</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('staff.attendance.leave.store') }}" class="d-grid gap-4" data-busy-form>
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                <div class="row g-4">
                    @foreach(['start_work_date', 'end_work_date'] as $field)
                        <div class="col-md-6">
                            <label class="form-label" for="leave-{{ $field }}">{{ __('attendance_leave.fields.'.$field) }}</label>
                            <input class="form-control{{ $invalid($field) }}" id="leave-{{ $field }}" type="date" name="{{ $field }}" min="{{ $earliestStart }}" required dir="ltr"
                                value="{{ old($field) }}" aria-describedby="leave-dates-help{{ $errors->has($field) ? ' leave-'.$field.'-error' : '' }}" @if($errors->has($field)) aria-invalid="true" @endif>
                            @if($errors->has($field))<div class="invalid-feedback" id="leave-{{ $field }}-error">{{ $errors->first($field) }}</div>@endif
                        </div>
                    @endforeach
                </div>
                <p class="form-text mb-0" id="leave-dates-help">{{ __('attendance_leave.dates_help', ['date' => $earliestStart]) }}</p>
                <div>
                    <label class="form-label" for="leave-reason">{{ __('attendance_leave.fields.reason') }}</label>
                    <textarea class="form-control{{ $invalid('reason') }}" id="leave-reason" name="reason" rows="3" maxlength="1000" required dir="auto" @if($errors->has('reason')) aria-invalid="true" aria-describedby="leave-reason-error" @endif>{{ old('reason') }}</textarea>
                    @if($errors->has('reason'))<div class="invalid-feedback" id="leave-reason-error">{{ $errors->first('reason') }}</div>@endif
                </div>
                <p class="form-text mb-0"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('attendance_leave.route_note') }}</p>
                <div><x-vuexy-submit :label="__('attendance_leave.submit')" :busy-label="__('attendance_leave.submitting')" icon="circle-check" /></div>
            </form>
        </div>
    </section>
@endif

@if($deciding)
    <nav class="nav nav-pills gap-2 mb-6" aria-label="{{ __('attendance_leave.views') }}">
        @foreach(['waiting' => 'checklist', 'all' => 'list'] as $option => $icon)
            <a class="nav-link {{ $view === $option ? 'active' : '' }}" href="{{ route($routes.'index', ['lang' => $locale] + ($option === 'waiting' ? ['view' => 'waiting'] : [])) }}" @if($view === $option) aria-current="page" @endif><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i> {{ __('attendance_leave.view_'.$option) }}</a>
        @endforeach
    </nav>
@endif

<section class="card mb-6" aria-labelledby="leave-list-title">
    <div class="card-header"><h2 id="leave-list-title" class="h5 mb-0">{{ __($canSubmit ? 'attendance_leave.list_mine' : 'attendance_leave.list_'.$view) }}</h2></div>
    <div class="card-body">
        @if($items->isEmpty())
            <x-motion-scene />
            <p class="mb-0 text-body-secondary" role="status" data-leave-empty>{{ __($canSubmit ? 'attendance_leave.empty_mine' : 'attendance_leave.empty') }}</p>
        @else
            <ul class="list-unstyled mb-0 d-grid gap-4">
                @foreach($items as $item)
                    @php($bag = $errors->getBag('leave_'.$item->id))
                    <li class="border rounded p-4" id="leave-{{ $item->id }}" data-leave="{{ $item->id }}">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <span class="badge bg-label-{{ $badge[$item->status] }}" data-leave-status="{{ $item->status }}">{{ __('attendance_leave.statuses.'.$item->status) }}</span>
                            <strong dir="ltr">{{ $item->start_work_date }}@if($item->end_work_date !== $item->start_work_date) → {{ $item->end_work_date }}@endif</strong>
                            <span class="text-body-secondary small">{{ __('attendance_leave.days', ['count' => $item->days]) }}</span>
                        </div>
                        <dl class="attendance-facts mb-0">
                            @unless($canSubmit)
                                <dt>{{ __('attendance_leave.employee') }}</dt>
                                <dd><bdi>{{ \App\Identity\AccountName::display($item->display_name_ar, $item->display_name_en, $locale) }}</bdi> <span dir="ltr" class="text-body-secondary">{{ $item->account_code }}</span> — {{ $name($item->department_name_ar, $item->department_name_en) }}</dd>
                            @endunless
                            <dt>{{ __('attendance_leave.fields.reason') }}</dt><dd dir="auto">{{ $item->reason }}</dd>
                            <dt>{{ __('attendance_leave.submitted_at') }}</dt><dd><span dir="ltr">{{ $damascus($item->submitted_at) }}</span></dd>
                            @foreach(['head', 'hr', 'owner'] as $stage)
                                @if($item->{$stage.'_decision'} !== null)
                                    <dt>{{ __('attendance_leave.decided_by.'.$stage) }}</dt>
                                    <dd data-leave-decision="{{ $stage }}">{{ __('attendance_leave.outcomes.'.$item->{$stage.'_decision'}) }} — <bdi>{{ $name($item->{$stage.'_name_ar'}, $item->{$stage.'_name_en'}) }}</bdi>, <span dir="ltr">{{ $damascus($item->{$stage.'_decided_at'}) }}</span>
                                        @if($item->{$stage.'_reason'} !== null)<br><span class="text-body-secondary">{{ __('attendance_leave.decision_reason') }}:</span> <span dir="auto">{{ $item->{$stage.'_reason'} }}</span>@endif
                                    </dd>
                                @endif
                            @endforeach
                        </dl>
                        @if($item->stage !== null)
                            <form data-busy-form method="post" action="{{ route($routes.'decide', ['id' => $item->id]) }}" class="d-grid gap-3 mt-4" data-leave-decide="{{ $item->stage }}">
                                @csrf
                                <input type="hidden" name="lang" value="{{ $locale }}">
                                @if($view === 'waiting')<input type="hidden" name="view" value="waiting">@endif
                                @if($bag->has('form'))<div class="alert alert-danger mb-0" role="alert">{{ $bag->first('form') }}</div>@endif
                                @if($item->stage === 'owner')<p class="form-text mb-0"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('attendance_leave.owner_note') }}</p>@endif
                                <div>
                                    <label class="form-label" for="leave-reason-{{ $item->id }}">{{ __($item->stage === 'owner' ? 'attendance_leave.reason_owner' : 'attendance_leave.reason_decision') }}</label>
                                    <textarea class="form-control{{ $bag->has('reason') ? ' is-invalid' : '' }}" id="leave-reason-{{ $item->id }}" name="reason" rows="2" maxlength="1000" dir="auto" @if($item->stage === 'owner') required @endif @if($bag->has('reason')) aria-invalid="true" aria-describedby="leave-reason-{{ $item->id }}-error" @endif>{{ (string) old('decision_id') === (string) $item->id ? old('reason') : '' }}</textarea>
                                    @if($bag->has('reason'))<div class="invalid-feedback" id="leave-reason-{{ $item->id }}-error">{{ $bag->first('reason') }}</div>@endif
                                </div>
                                <div class="d-flex flex-wrap gap-2">
                                    <button type="submit" name="decision" value="approve" class="btn btn-success"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ __($item->stage === 'head' ? 'attendance_leave.approve_forward' : 'attendance_leave.approve_final') }}</button>
                                    <button type="submit" name="decision" value="reject" class="btn btn-outline-danger"><i class="ti tabler-ban" aria-hidden="true"></i> {{ __('attendance_leave.reject') }}</button>
                                </div>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
@include('visa.requests._pagination', ['paginator' => $items])
@endsection
