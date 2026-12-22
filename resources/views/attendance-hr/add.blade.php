@extends($shellLayout)
@php
    $catalogTitle = __('attendance_hr_ui.title');
    $label = fn (?string $ar, ?string $en): string => ($locale === 'ar' ? $ar : $en) ?: ($ar ?: $en);
    $chosenLabel = \App\Http\Controllers\AttendanceController::label($chosen, $locale);
    $invalid = $filterErrors->has('user');
@endphp
@section('content')
@include('attendance-hr.partials.head', ['heading' => __('attendance_hr_ui.add_title'), 'withScript' => $chosen === null, 'fieldPrefix' => 'attendance-hr-add_session-'])
<p><a href="{{ route('staff.attendance-hr.index', ['lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('attendance_hr_ui.back_queue') }}</a></p>
@if($auxUnavailable)
    <div class="alert alert-warning" role="alert">{{ __('attendance_ui.unavailable') }} @if($reference){{ __('attendance_ui.reference', ['reference' => $reference]) }}@endif</div>
@endif

<section class="card" id="attendance-hr-actions" aria-labelledby="attendance-hr-add-title">
    <div class="card-body">
        <h2 class="h5 mb-1" id="attendance-hr-add-title">{{ __('attendance_hr_ui.add_title') }}</h2>
        <p class="text-body-secondary">{{ __('attendance_hr_ui.add_help') }}</p>

        @if($chosen === null)
            @include('attendance.partials.errors')
            {{-- Step 1, one person chooser: native search and radios without JavaScript, one searchable combobox with it. --}}
            <form class="attendance-filters" method="get" action="{{ route('staff.attendance-hr.add') }}" role="search" aria-label="{{ __('attendance_hr_ui.person') }}">
                <input type="hidden" name="lang" value="{{ $locale }}">
                @unless($auxUnavailable)
                    <div class="attendance-field attendance-person" data-attendance-person data-options-url="{{ route('staff.attendance-hr.options', ['lang' => $locale]) }}"
                        data-message-short="{{ __('attendance_ui.search_short') }}" data-message-loading="{{ __('attendance_ui.searching') }}" data-message-empty="{{ __('attendance_hr_ui.no_people') }}"
                        data-message-failed="{{ __('attendance_ui.options_failed') }}" data-message-session="{{ __('attendance_ui.session_ended') }}" data-message-results="{{ __('attendance_ui.matches') }}">
                        <div class="attendance-combo" data-attendance-person-combo hidden>
                            <label class="form-label" for="attendance-person">{{ __('attendance_hr_ui.person') }}</label>
                            <input class="form-control{{ $invalid ? ' is-invalid' : '' }}" id="attendance-person" type="text" role="combobox" aria-autocomplete="list" aria-expanded="false"
                                aria-controls="attendance-person-list" aria-describedby="attendance-person-help attendance-person-live" autocomplete="off" dir="auto" maxlength="100"
                                value="" data-attendance-person-input @if($invalid) aria-invalid="true" @endif>
                            <input type="hidden" name="user" value="" data-attendance-person-id disabled>
                            <ul class="list-group attendance-options" id="attendance-person-list" role="listbox" aria-label="{{ __('attendance_hr_ui.person') }}" data-attendance-person-list hidden></ul>
                            <div class="form-text" id="attendance-person-help">{{ __('attendance_hr_ui.combo_help') }}</div>
                            <p class="small text-body-secondary mb-0" id="attendance-person-live" role="status" aria-live="polite" data-attendance-person-live></p>
                        </div>
                        <fieldset class="attendance-choices{{ $invalid ? ' is-invalid' : '' }}" id="attendance-user" tabindex="-1" data-attendance-person-fallback aria-describedby="attendance-user-help{{ $invalid ? ' attendance-user-error' : '' }}">
                            <legend class="form-label">{{ __('attendance_hr_ui.person') }}</legend>
                            <div class="attendance-search">
                                <label class="visually-hidden" for="attendance-q">{{ __('attendance_ui.search_people') }}</label>
                                <input class="form-control" id="attendance-q" type="search" name="q" value="{{ $values['q'] }}" maxlength="100" autocomplete="off" dir="auto" placeholder="{{ __('attendance_ui.search_people') }}">
                                <button type="submit" class="btn btn-outline-secondary"><i class="ti tabler-search" aria-hidden="true"></i><span>{{ __('attendance_ui.find') }}</span></button>
                            </div>
                            @foreach($choices as $choice)
                                <div class="form-check"><input class="form-check-input" type="radio" name="user" value="{{ $choice->id }}" id="attendance-user-{{ $choice->id }}"><label class="form-check-label attendance-name" for="attendance-user-{{ $choice->id }}" dir="auto">{{ \App\Http\Controllers\AttendanceController::label($choice, $locale) }}</label></div>
                            @endforeach
                            @if($choices === [])<p class="small text-body-secondary mb-0">{{ __('attendance_hr_ui.no_people') }}</p>@endif
                            <div class="form-text" id="attendance-user-help">{{ __('attendance_hr_ui.people_note') }}</div>
                        </fieldset>
                        @if($invalid)<div class="invalid-feedback d-block" id="attendance-user-error">{{ $filterErrors->first('user') }}</div>@endif
                    </div>
                    <div class="attendance-field attendance-submit">
                        <button type="submit" class="btn btn-primary"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'left' : 'right' }}" aria-hidden="true"></i><span>{{ __('attendance_hr_ui.continue') }}</span></button>
                    </div>
                @endunless
            </form>
        @else
            {{-- Step 2: the explicit period for the chosen person; the attestation covers this period only. --}}
            <dl class="attendance-facts">
                <dt>{{ __('attendance_hr_ui.person') }}</dt>
                <dd><span class="attendance-name" dir="auto">{{ $chosenLabel }}</span> · <a href="{{ route('staff.attendance-hr.add', ['lang' => $locale]) }}">{{ __('attendance_hr_ui.change_person') }}</a></dd>
            </dl>
            @if(is_array($pending))
                <p class="mb-0">{{ __('attendance_hr_ui.pending_first') }}</p>
            @elseif(! $auxUnavailable)
                @php
                    $old = $form['old'];
                    $fieldError = fn (string $name): bool => $old !== [] && $commandErrors->has($name);
                @endphp
                <form data-busy-form method="post" action="{{ route('staff.attendance-hr.add-session', ['lang' => $locale]) }}" novalidate>
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $form['idempotency_key'] }}">
                    <input type="hidden" name="user_id" value="{{ $form['user_id'] }}">
                    <div class="mb-4">
                        <label class="form-label" for="attendance-hr-add_session-department_id">{{ __('attendance_hr_ui.department') }}</label>
                        <select class="form-select{{ $fieldError('department_id') ? ' is-invalid' : '' }}" id="attendance-hr-add_session-department_id" name="department_id" required @if($fieldError('department_id')) aria-invalid="true" @endif>
                            <option value="">{{ __('attendance_hr_ui.choose_department') }}</option>
                            @foreach($departments as $department)
                                <option value="{{ $department->id }}" @selected(($old['department_id'] ?? '') === (string) $department->id)>{{ $label($department->name_ar, $department->name_en) }} · {{ $department->code }}@if($department->status !== 'active') ({{ __('attendance_hr_ui.department_inactive') }})@endif</option>
                            @endforeach
                        </select>
                        @if($fieldError('department_id'))<div class="invalid-feedback">{{ $commandErrors->first('department_id') }}</div>@endif
                    </div>
                    <fieldset class="mb-4" id="attendance-hr-add_session-type" tabindex="-1">
                        <legend class="form-label">{{ __('attendance_hr_ui.choose_type') }}</legend>
                        @foreach(['regular', 'overtime'] as $type)
                            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="type" value="{{ $type }}" id="attendance-hr-type-{{ $type }}" required @checked(($old['type'] ?? '') === $type)><label class="form-check-label" for="attendance-hr-type-{{ $type }}">{{ __('attendance_ui.type_labels.'.$type) }}</label></div>
                        @endforeach
                        @if($fieldError('type'))<div class="invalid-feedback d-block">{{ $commandErrors->first('type') }}</div>@endif
                    </fieldset>
                    @include('attendance-hr.partials.field', ['name' => 'start_at', 'label' => __('attendance_hr_ui.start_at')])
                    @include('attendance-hr.partials.field', ['name' => 'end_at', 'label' => __('attendance_hr_ui.end_at'), 'required' => false, 'help' => __('attendance_hr_ui.end_optional')])
                    @include('attendance-hr.partials.field', ['name' => 'reason', 'kind' => 'reason', 'label' => __('attendance_hr_ui.reason'), 'help' => __('attendance_hr_ui.reason_help')])
                    <div class="form-check mb-4">
                        {{-- Never pre-checked, not even after a returned submission: the attestation is given again for the period shown. --}}
                        <input class="form-check-input{{ $fieldError('attest') ? ' is-invalid' : '' }}" type="checkbox" name="attest" value="1" id="attendance-hr-add_session-attest" required aria-describedby="attendance-hr-attest-help">
                        <label class="form-check-label" for="attendance-hr-add_session-attest">{{ __('attendance_hr_ui.attest') }}</label>
                        <div class="form-text" id="attendance-hr-attest-help">{{ __('attendance_hr_ui.attest_help') }}</div>
                        @if($fieldError('attest'))<div class="invalid-feedback d-block">{{ $commandErrors->first('attest') }}</div>@endif
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="ti tabler-plus" aria-hidden="true"></i><span>{{ __('attendance_hr_ui.submit.add_session') }}</span></button>
                </form>
            @endif
        @endif
    </div>
</section>
@endsection
