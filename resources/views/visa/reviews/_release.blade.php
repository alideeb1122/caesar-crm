{{--
    D-254 Staging-only release of the shown unscanned test files. The head's explicit post names exactly these file IDs; the
    server re-checks role, department, environment, flag and bytes, and records who released what and when. Nothing is marked
    scanned. Releasing again is harmless, so no command key is needed.
--}}
<div class="alert alert-warning mb-4" role="status" id="files-release">
    <h3 class="h6 mb-1"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('visa_files.release_title') }}</h3>
    <p class="mb-3" id="files-release-help">{{ __('visa_files.release_help') }}</p>
    @error('release')<p class="text-danger mb-3" role="alert">{{ $message }}</p>@enderror
    <form method="post" action="{{ route('staff.visa-requests.files-release', ['publicId' => $item->public_id, 'lang' => $locale]) }}">
        @csrf
        <input type="hidden" name="back" value="{{ $back }}">
        @foreach($releaseIds as $releaseId)<input type="hidden" name="attachment_ids[]" value="{{ $releaseId }}">@endforeach
        <div class="visa-request-actions"><x-vuexy-submit :label="__('visa_files.release_action')" :busy-label="__('visa_review_ui.working')" icon="circle-check" aria-describedby="files-release-help" /></div>
    </form>
</div>