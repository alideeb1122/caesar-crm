@unless($auxUnavailable ?? false)
@php
    // One person chooser. Without JavaScript: a native search submit and inline radio choices (at most 25, from
    // AttendanceScreens). With it: the same field becomes one searchable combobox over the scoped options endpoint. A report
    // screen passes its period ($optionsPeriod) so people proven required in it are choosable too.
    $chosenId = preg_match('/\A[1-9][0-9]{0,17}\z/', $values['user']) === 1 ? (int) $values['user'] : null;
    $chosenLabel = $chosenId === null ? '' : \App\Http\Controllers\AttendanceController::label($names['users'][$chosenId] ?? null, $locale);
    $listed = array_map(fn (object $row): int => (int) $row->id, $choices);
    $invalid = $filterErrors->has('user');
@endphp
<div class="attendance-field attendance-person" data-attendance-person data-options-url="{{ route($routes.'options', ['lang' => $locale] + ($optionsPeriod ?? [])) }}"
    data-message-short="{{ __('attendance_ui.search_short') }}" data-message-loading="{{ __('attendance_ui.searching') }}" data-message-empty="{{ __('attendance_ui.no_matches') }}"
    data-message-failed="{{ __('attendance_ui.options_failed') }}" data-message-session="{{ __('attendance_ui.session_ended') }}" data-message-results="{{ __('attendance_ui.matches') }}">
    <div class="attendance-combo" data-attendance-person-combo hidden>
        <label class="form-label" for="attendance-person">{{ __('attendance_ui.person') }}</label>
        <input class="form-control{{ $invalid ? ' is-invalid' : '' }}" id="attendance-person" type="text" role="combobox" aria-autocomplete="list" aria-expanded="false"
            aria-controls="attendance-person-list" aria-describedby="attendance-person-help attendance-person-live" autocomplete="off" dir="auto" maxlength="100"
            value="{{ $chosenLabel }}" data-attendance-person-input @if($invalid) aria-invalid="true" @endif>
        <input type="hidden" name="user" value="{{ $chosenId ?? '' }}" data-attendance-person-id disabled>
        <ul class="list-group attendance-options" id="attendance-person-list" role="listbox" aria-label="{{ __('attendance_ui.person') }}" data-attendance-person-list hidden></ul>
        <div class="form-text" id="attendance-person-help">{{ __($personRequired ? 'attendance_ui.combo_help_required' : 'attendance_ui.combo_help') }}</div>
        <p class="small text-body-secondary mb-0" id="attendance-person-live" role="status" aria-live="polite" data-attendance-person-live></p>
    </div>
    <fieldset class="attendance-choices{{ $invalid ? ' is-invalid' : '' }}" id="attendance-user" tabindex="-1" data-attendance-person-fallback aria-describedby="attendance-user-help{{ $invalid ? ' attendance-user-error' : '' }}">
        <legend class="form-label">{{ __('attendance_ui.person') }}</legend>
        <div class="attendance-search">
            <label class="visually-hidden" for="attendance-q">{{ __('attendance_ui.search_people') }}</label>
            <input class="form-control" id="attendance-q" type="search" name="q" value="{{ $values['q'] }}" maxlength="100" autocomplete="off" dir="auto" placeholder="{{ __('attendance_ui.search_people') }}">
            <button type="submit" class="btn btn-outline-secondary"><i class="ti tabler-search" aria-hidden="true"></i><span>{{ __('attendance_ui.find') }}</span></button>
        </div>
        @unless($personRequired)
            <div class="form-check"><input class="form-check-input" type="radio" name="user" value="" id="attendance-user-all" @checked($chosenId === null)><label class="form-check-label" for="attendance-user-all">{{ __('attendance_ui.everyone') }}</label></div>
        @endunless
        @if($chosenId !== null && ! in_array($chosenId, $listed, true))
            <div class="form-check"><input class="form-check-input" type="radio" name="user" value="{{ $chosenId }}" id="attendance-user-{{ $chosenId }}" checked><label class="form-check-label attendance-name" for="attendance-user-{{ $chosenId }}" dir="auto">{{ $chosenLabel }}</label></div>
        @endif
        @foreach($choices as $choice)
            <div class="form-check"><input class="form-check-input" type="radio" name="user" value="{{ $choice->id }}" id="attendance-user-{{ $choice->id }}" @checked($chosenId === (int) $choice->id)><label class="form-check-label attendance-name" for="attendance-user-{{ $choice->id }}" dir="auto">{{ \App\Http\Controllers\AttendanceController::label($choice, $locale) }}</label></div>
        @endforeach
        @if($choices === [])<p class="small text-body-secondary mb-0">{{ __('attendance_ui.no_matches') }}</p>@endif
        <div class="form-text" id="attendance-user-help">{{ __('attendance_ui.choices_note') }}</div>
    </fieldset>
    @if($invalid)<div class="invalid-feedback d-block" id="attendance-user-error">{{ $filterErrors->first('user') }}</div>@endif
</div>
@endunless
