{{--
    File set of a correction or change: tick the anchor files to keep (keep_files[]) and add new ones (attachments[]), 1-10 in
    total. Native file inputs cannot be refilled after a redraw, so $redrawn says plainly that chosen files must be picked again.
--}}
<fieldset class="mt-4" aria-describedby="request-attachments-help request-attachments-error">
    <legend class="form-label fs-6"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_request_ui.fields.attachments') }}</legend>
    @if($note ?? null)<p class="form-text"><span class="fw-medium">{{ __('visa_review_ui.note') }}:</span> <span class="visa-request-notes" dir="auto">{{ $note }}</span></p>@endif
    <input type="hidden" name="files_shown" value="1">
    <p class="form-label mb-2">{{ __('visa_files.keep_label') }}</p>
    @include('visa.requests._file_items', ['files' => $files, 'publicId' => $item->public_id, 'keep' => $keep])
    <label class="form-label mt-4" for="request-attachments">{{ __('visa_files.new_label') }}</label>
    <input class="form-control @error('attachments') is-invalid @enderror" id="request-attachments" name="attachments[]" type="file" multiple accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" aria-describedby="request-attachments-help request-attachments-error">
    <p id="request-attachments-help" class="form-text mb-0">{{ __('visa_files.files_help') }}</p>
    @if($redrawn)<p class="form-text text-warning mb-0" role="status">{{ __('visa_files.reselect') }}</p>@endif
    @include('visa.requests._error', ['field' => 'attachments'])
</fieldset>
