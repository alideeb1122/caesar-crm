{{-- A report's own text and files; $fileRoute is the viewer's own download route. --}}
@php
    $kb = fn (int $bytes): string => number_format(max(1, (int) ceil($bytes / 1024))).' KB';
@endphp
<h3 class="h6 mt-4">{{ __('argo.description') }}</h3>
<p class="argo-description" dir="auto">{{ $report->description }}</p>
<h3 class="h6 mt-4">{{ __('argo.attachments') }}</h3>
@if($report->attachments === [])
    <p class="text-body-secondary mb-0">{{ __('argo.no_attachments') }}</p>
@else
    <ul class="list-unstyled mb-0">
        @foreach($report->attachments as $file)
            <li class="visa-request-file"><a href="{{ route($fileRoute, ['reference' => $report->reference, 'id' => $file->id, 'lang' => $locale]) }}" data-argo-report-file><i class="ti tabler-folder" aria-hidden="true"></i> <span dir="auto" class="text-break">{{ $file->original_name }}</span></a> <span class="small text-body-secondary" dir="ltr">{{ $kb((int) $file->size_bytes) }}</span></li>
        @endforeach
    </ul>
@endif
