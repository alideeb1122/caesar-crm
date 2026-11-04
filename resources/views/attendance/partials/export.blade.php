{{-- ATT6-INTEGRATION: one compact export disclosure per report. The server rechecks the session, role and scope and decides
     whether the file is ready at once or prepared in the background; the attempt key survives a refused or unknown submit. --}}
<details class="attendance-export" id="attendance-export" @if($exportErrors->any()) open @endif>
    <summary class="btn btn-outline-primary"><i class="ti tabler-folder" aria-hidden="true"></i><span>{{ __('attendance_exports.export') }}</span></summary>
    <form method="post" action="{{ route($routes.'exports.store', ['lang' => $locale]) }}" class="attendance-export-form" data-busy-form aria-labelledby="attendance-export-title">
        @csrf
        <h3 class="h6 mb-2" id="attendance-export-title">{{ __('attendance_exports.export') }}: {{ __('attendance_exports.kinds.'.$exportForm['kind']) }}</h3>
        <input type="hidden" name="idempotency_key" value="{{ $exportForm['idempotency_key'] }}">
        @foreach($exportForm['fields'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
        @if($exportErrors->any())<div class="alert alert-danger" role="alert" id="attendance-export-error">{{ $exportErrors->first() }}</div>@endif
        <fieldset class="attendance-choices attendance-export-formats" @if($exportErrors->any()) aria-describedby="attendance-export-error" @endif>
            <legend class="form-label">{{ __('attendance_exports.format') }}</legend>
            @foreach(['xlsx', 'pdf'] as $format)
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="format" id="attendance-export-{{ $format }}" value="{{ $format }}" required @checked($exportForm['format'] === $format)>
                    <label class="form-check-label" for="attendance-export-{{ $format }}">{{ __('attendance_exports.formats.'.$format) }}</label>
                </div>
            @endforeach
        </fieldset>
        <p class="small text-body-secondary mb-3" id="attendance-export-help">{{ __('attendance_exports.form_help') }}</p>
        <div class="attendance-actions">
            <button type="submit" class="btn btn-primary submit-button" data-submit-button data-busy-label="{{ __('attendance_exports.preparing') }}" aria-describedby="attendance-export-help">
                <i class="ti tabler-device-floppy" data-submit-icon aria-hidden="true"></i><span class="submit-spinner" data-submit-spinner aria-hidden="true" hidden></span><span data-submit-label>{{ __('attendance_exports.prepare') }}</span>
            </button>
            <a class="btn btn-outline-secondary" href="{{ route($routes.'exports.index', ['lang' => $locale]) }}"><i class="ti tabler-list-check" aria-hidden="true"></i><span>{{ __('attendance_exports.all_requests') }}</span></a>
        </div>
        <span class="visually-hidden" data-submit-status role="status" aria-live="polite"></span>
    </form>
</details>
