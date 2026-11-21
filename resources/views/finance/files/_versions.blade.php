{{-- Every version of one file, newest first; only a usable version (clean, or unscanned under the Staging exception) links to its download. $downloadRoute names the staff or Owner route. --}}
@php
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
@endphp
<section class="card mb-6" aria-labelledby="department-file-versions-title">
    <div class="card-header"><h2 id="department-file-versions-title" class="h5 mb-0"><i class="ti tabler-history" aria-hidden="true"></i> {{ __('department_files.versions') }}</h2></div>
    <div class="card-body">
        <p class="small text-body-secondary">{{ ($unscannedMode ?? false) ? __('department_files.unscanned_note') : __('department_files.scan_note') }} {{ __('department_files.utc_note') }}</p>
        <div class="table-responsive">
            <table class="table visa-request-table">
                <thead><tr>@foreach(['number', 'source', 'name', 'size', 'by', 'created', 'state', 'download'] as $column)<th scope="col">{{ __('department_files.version_columns.'.$column) }}</th>@endforeach</tr></thead>
                <tbody class="table-border-bottom-0">
                @foreach($versions as $version)
                    <tr>
                        <td data-label="{{ __('department_files.version_columns.number') }}">{{ $version->version_number }}</td>
                        <td data-label="{{ __('department_files.version_columns.source') }}">{{ __('department_files.sources.'.$version->source) }}</td>
                        <td data-label="{{ __('department_files.version_columns.name') }}"><bdi>{{ $version->original_name }}</bdi></td>
                        <td data-label="{{ __('department_files.version_columns.size') }}"><bdi dir="ltr">{{ number_format($version->size_bytes / 1024, 1) }} KB</bdi></td>
                        <td data-label="{{ __('department_files.version_columns.by') }}">{{ ($locale === 'ar' ? $version->creator_name_ar : $version->creator_name_en) ?: $version->creator_name_ar }}</td>
                        <td data-label="{{ __('department_files.version_columns.created') }}"><time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($version->created_at)) }}Z">{{ $time($version->created_at) }}</time></td>
                        <td data-label="{{ __('department_files.version_columns.state') }}">@include('finance.files._state', ['state' => $version->state])</td>
                        <td data-label="{{ __('department_files.version_columns.download') }}">@if($version->state === 'available')<a class="btn btn-sm btn-outline-primary" href="{{ route($downloadRoute, ['id' => $file->id, 'version' => $version->id, 'lang' => $locale]) }}">{{ __('department_files.download') }}</a>@elseif($version->state === 'unscanned')<a class="btn btn-sm btn-outline-warning" href="{{ route($downloadRoute, ['id' => $file->id, 'version' => $version->id, 'lang' => $locale]) }}" title="{{ __('department_files.unscanned_download') }}">{{ __('department_files.download') }} — {{ __('department_files.unscanned_label') }}</a>@else<span class="text-body-secondary">{{ __('department_files.not_available') }}</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>
