{{-- The exact file snapshot of the current approved version, with scan state and the scoped download of usable files. --}}
<section class="card" aria-labelledby="change-files-title">
    <div class="card-header"><h2 id="change-files-title" class="h5 mb-1"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('visa_change_ui.files_title') }}</h2><p class="mb-0 small text-body-secondary">{{ __('visa_change_ui.files_help') }}</p></div>
    <div class="card-body">
        @if($files === [])
            <p class="mb-0" role="status">{{ __('visa_change_ui.files_empty') }}</p>
        @else
            @include('visa.requests._file_items', ['files' => $files, 'publicId' => $item->public_id, 'keep' => null])
        @endif
    </div>
</section>
