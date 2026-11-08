{{--
    File rows from HeadVisaReviews::files(): name, type, size and an honest scan badge. A usable file (scanned, or pending on
    Staging with the S13 exception) gets the scoped private download; an unscanned one says so. With $keep (list of checked IDs) each
    row is a keep checkbox for a file-set correction. Storage keys and paths never reach the page.
--}}
@php($keep ??= null)
<ul class="list-unstyled mb-0 visa-request-files">
    @foreach($files as $file)
        {{-- Explicit presentation defaults for metadata-only rows (no ID, no usability): shown without keep or download. --}}
        @php($file = (object) ((array) $file + ['id' => null, 'removed_at' => null, 'usable' => false, 'downloadable' => false, 'context' => 'approved']))
        @php($badge = match (true) {
            $file->removed_at !== null => ['secondary', __('visa_change_ui.file_removed')],
            $file->scan_status === 'available' => ['success', __('visa_review_ui.scan_available')],
            $file->scan_status === 'pending_scan' && $file->usable => ['warning', __('visa_files.unscanned')],
            $file->scan_status === 'pending_scan' => ['warning', __('visa_request_ui.scan_statuses.pending_scan')],
            default => ['danger', __('visa_request_ui.scan_statuses.other')],
        })
        <li class="visa-request-file">
            @if($keep !== null && $file->id !== null)
                <input class="form-check-input mt-1" type="checkbox" name="keep_files[]" value="{{ $file->id }}" id="keep-file-{{ $file->id }}" @checked(in_array((string) $file->id, $keep, true))>
            @else
                <i class="ti tabler-folder" aria-hidden="true"></i>
            @endif
            <div>
                @if($keep !== null && $file->id !== null)
                    <label class="d-block fw-medium visa-request-break" dir="auto" for="keep-file-{{ $file->id }}">{{ $file->original_name }}</label>
                @else
                    <span class="d-block fw-medium visa-request-break" dir="auto">{{ $file->original_name }}</span>
                @endif
                <span class="small text-body-secondary" dir="ltr">{{ $file->mime_type }} · {{ __('visa_request_ui.size_kb', ['size' => number_format(max(1, (int) ceil($file->size_bytes / 1024)))]) }}</span>
                @if($file->context === 'proposed')<span class="badge bg-label-info ms-1">{{ __('visa_files.proposed') }}</span>@endif
            </div>
            <span class="badge bg-label-{{ $badge[0] }}" role="status">{{ $badge[1] }}</span>
            @if($file->downloadable && $file->id !== null)
                <a class="btn btn-sm btn-text-primary" href="{{ route('staff.visa-requests.file', ['publicId' => $publicId, 'id' => $file->id]) }}"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_files.download') }}<span class="visually-hidden">: {{ $file->original_name }}</span></a>
            @endif
        </li>
    @endforeach
</ul>
