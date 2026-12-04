{{-- One complaint attachment: type, size and the scoped download route ($attachmentUrl); never a stored name. --}}
@if($complaint->attachment !== null)
    @php
        $bytes = (int) $complaint->attachment->size_bytes;
        $size = $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : max(1, (int) ceil($bytes / 1024)).' KB';
    @endphp
    <div class="complaint-attachment border rounded p-3 mt-4" data-complaint-attachment>
        <p class="mb-1 fw-medium"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('complaints.attachment') }}
            <span class="small text-body-secondary" dir="ltr">{{ __('complaints.attachment_meta', ['type' => strtoupper(\App\Complaints\EmployeeComplaints::ATTACHMENT_TYPES[$complaint->attachment->mime_type] ?? '?'), 'size' => $size]) }}</span></p>
        <p class="small text-body-secondary mb-2">{{ __('complaints.attachment_unscanned') }}</p>
        <a class="btn btn-sm btn-label-primary" href="{{ $attachmentUrl }}"><i class="ti tabler-device-floppy" aria-hidden="true"></i>{{ __('complaints.download_attachment') }}</a>
    </div>
@endif
