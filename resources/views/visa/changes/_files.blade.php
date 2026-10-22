{{-- The exact file snapshot of the current approved version, metadata only: no link, preview or download. --}}
<section class="card" aria-labelledby="change-files-title">
    <div class="card-header"><h2 id="change-files-title" class="h5 mb-1"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_change_ui.files_title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_change_ui.files_help') }}</p></div>
    <div class="card-body">
        @if($files === [])
            <p class="mb-0" role="status">{{ __('visa_change_ui.files_empty') }}</p>
        @else
            <ul class="list-unstyled mb-0 visa-request-files">
                @foreach($files as $file)
                    @php($scan = $file->removed_at !== null ? ['secondary', 'file_removed'] : ($file->scan_status === 'available' ? ['success', 'scan_available'] : ($file->scan_status === 'pending_scan' ? ['warning', 'scan_pending'] : ['warning', 'scan_other'])))
                    <li class="visa-request-file">
                        <i class="ti tabler-folder" aria-hidden="true"></i>
                        <div>
                            <span class="d-block fw-medium visa-request-break" dir="auto">{{ $file->original_name }}</span>
                            <span class="small text-body-secondary" dir="ltr">{{ $file->mime_type }} · {{ __('visa_request_ui.size_kb', ['size' => number_format(max(1, (int) ceil($file->size_bytes / 1024)))]) }}</span>
                        </div>
                        <span class="badge bg-label-{{ $scan[0] }}">{{ __('visa_change_ui.'.$scan[1]) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
