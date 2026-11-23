{{-- VISA-PASSPORT-READER: shown by visa-passport-reader.js only, after the traveler fields are enhanced. The file control has no
     name, so the request form never posts it; the file is read on this device and only the applied number reaches a field. --}}
@if($passportReaderAssets !== null)
    <div class="visa-passport-reader mt-4" data-passport-reader hidden role="group" aria-labelledby="passport-reader-title"
        data-assets="{{ json_encode($passportReaderAssets, JSON_UNESCAPED_SLASHES) }}" data-messages="{{ json_encode(__('visa_passport_reader.messages'), JSON_UNESCAPED_UNICODE) }}">
        <h3 class="h6 mb-1" id="passport-reader-title"><i class="ti tabler-e-passport" aria-hidden="true"></i> {{ __('visa_passport_reader.title') }}</h3>
        <p class="form-text mt-0 mb-3" id="passport-reader-help">{{ __('visa_passport_reader.help') }}</p>
        <div class="row g-3">
            <div class="col-sm-5">
                <label class="form-label" for="passport-reader-traveler">{{ __('visa_passport_reader.traveler_label') }}</label>
                <select class="form-select" id="passport-reader-traveler" data-passport-reader-traveler aria-describedby="passport-reader-help"></select>
            </div>
            <div class="col-sm-7">
                <label class="form-label" for="passport-reader-file">{{ __('visa_passport_reader.file_label') }}</label>
                <input class="form-control" type="file" id="passport-reader-file" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" aria-describedby="passport-reader-help passport-reader-status" data-passport-reader-file>
            </div>
        </div>
        <p class="form-text mt-2 mb-0" id="passport-reader-status" role="status" aria-live="polite" data-passport-reader-status></p>
        <div class="visa-passport-reader-result mt-2" data-passport-reader-result hidden>
            <dl class="mb-2">
                <dt>{{ __('visa_passport_reader.found_label') }}</dt>
                <dd><bdi dir="ltr" class="visa-passport-reader-number" data-passport-reader-number></bdi></dd>
                <dt>{{ __('visa_passport_reader.current_label') }}</dt>
                <dd><bdi dir="ltr" data-passport-reader-current></bdi></dd>
            </dl>
            <p class="form-text text-warning mb-2" data-passport-reader-note></p>
            <p class="form-text mb-2">{{ __('visa_passport_reader.check_reminder') }}</p>
            <div class="visa-request-actions">
                <button type="button" class="btn btn-primary btn-sm" data-passport-reader-apply></button>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-passport-reader-dismiss><i class="ti tabler-x" aria-hidden="true"></i> {{ __('visa_passport_reader.dismiss') }}</button>
            </div>
        </div>
    </div>
@endif
