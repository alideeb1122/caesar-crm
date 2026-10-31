@php
    // $kind: departments|users. Chosen identifiers stay checked first; the page below is CalendarScreens::options, scoped server side.
    $field = $kind === 'users' ? 'user_ids' : 'department_ids';
    $selected = array_map('intval', $values[$field]);
    $page = $pages[$kind];
    $next = $page->hasMorePages() ? request()->fullUrlWithQuery([$kind.'_page' => $page->currentPage() + 1]) : null;
@endphp
<fieldset class="calendar-picker mb-4" id="calendar-{{ $field }}" data-calendar-picker="{{ $kind }}" data-audience-list="{{ $kind }}"
    data-options-url="{{ route($routes.'options', ['kind' => $kind, 'lang' => $locale]) }}" data-field="{{ $field }}"
    data-empty="{{ __('calendar_ui.no_choices') }}" data-failed="{{ __('calendar_ui.choices_failed') }}"
    @if($errors->has($field)) aria-invalid="true" aria-describedby="calendar-{{ $field }}-error" @endif>
    <legend class="form-label">{{ __('calendar_ui.fields.'.$field) }}</legend>
    @if($errors->has($field))<div class="invalid-feedback d-block" id="calendar-{{ $field }}-error">{{ $errors->first($field) }}</div>@endif
    @if($selected !== [])
        <p class="small fw-medium mb-1">{{ __('calendar_ui.selected') }}</p>
        <ul class="list-unstyled calendar-choices mb-3" data-picker-selected>
            @foreach($selected as $id)
                @php $row = $chosen[$kind][$id] ?? null; @endphp
                <li class="form-check"><input class="form-check-input" type="checkbox" name="{{ $field }}[]" value="{{ $id }}" id="calendar-{{ $kind }}-chosen-{{ $id }}" checked>
                    <label class="form-check-label" for="calendar-{{ $kind }}-chosen-{{ $id }}" dir="auto">{{ $row === null ? __('calendar_ui.unavailable_recipient', ['id' => $id]) : \App\Http\Controllers\CalendarController::choiceLabel($row, $locale) }}</label></li>
            @endforeach
        </ul>
    @endif
    <div class="calendar-picker-search mb-2">
        <label class="visually-hidden" for="calendar-{{ $kind }}-q">{{ __('calendar_ui.search_'.$kind) }}</label>
        <input class="form-control form-control-sm" id="calendar-{{ $kind }}-q" type="search" name="{{ $kind }}_q" value="{{ $search[$kind] }}" maxlength="100" dir="auto"
            form="calendar-choice-search" placeholder="{{ __('calendar_ui.search_'.$kind) }}" autocomplete="off" data-picker-q>
        <button class="btn btn-sm btn-outline-secondary" type="submit" form="calendar-choice-search" data-picker-search><i class="ti tabler-search" aria-hidden="true"></i>{{ __('calendar_ui.search') }}</button>
    </div>
    <p class="form-text mt-0" data-picker-nojs>{{ __('calendar_ui.search_nojs') }}</p>
    <ul class="list-unstyled calendar-choices calendar-choice-page mb-2" data-picker-list>
        @forelse($page->getCollection()->reject(fn ($row) => in_array((int) $row->id, $selected, true)) as $row)
            <li class="form-check"><input class="form-check-input" type="checkbox" name="{{ $field }}[]" value="{{ $row->id }}" id="calendar-{{ $kind }}-{{ $row->id }}">
                <label class="form-check-label" for="calendar-{{ $kind }}-{{ $row->id }}" dir="auto">{{ \App\Http\Controllers\CalendarController::choiceLabel($row, $locale) }}</label></li>
        @empty
            @if($selected === [] || $page->isEmpty())<li class="text-body-secondary small">{{ __('calendar_ui.no_choices') }}</li>@endif
        @endforelse
    </ul>
    <p class="small text-danger mb-2" role="alert" data-picker-error hidden></p>
    <a class="btn btn-sm btn-text-secondary" href="{{ $next ?? '#' }}" data-picker-more data-next-page="{{ $page->currentPage() + 1 }}" @if(! $next) hidden @endif>{{ __('calendar_ui.more_choices') }}</a>
</fieldset>
