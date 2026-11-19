{{-- File rows newest first. $showRoute names the staff or Owner detail route; $withDepartment adds the department column. --}}
@php
    $time = fn (?string $value): string => substr((string) $value, 0, 19);
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: $ar);
@endphp
@if($files->isEmpty())
    <p class="mb-0" role="status">{{ __('department_files.empty') }}</p>
@else
    <div class="table-responsive">
        <table class="table visa-request-table">
            <caption class="visually-hidden">{{ __('department_files.folders') }}</caption>
            <thead><tr>
                @foreach(['title', ...($withDepartment ? ['department'] : []), 'folder', 'owner', 'version', 'state', 'updated', 'details'] as $column)<th scope="col">{{ __('department_files.columns.'.$column) }}</th>@endforeach
            </tr></thead>
            <tbody class="table-border-bottom-0">
            @foreach($files as $row)
                <tr>
                    <td data-label="{{ __('department_files.columns.title') }}"><bdi>{{ $row->title }}</bdi></td>
                    @if($withDepartment)<td data-label="{{ __('department_files.columns.department') }}">{{ $name($row->department_name_ar, $row->department_name_en) }}</td>@endif
                    <td data-label="{{ __('department_files.columns.folder') }}"><bdi>{{ $row->folder_name }}</bdi></td>
                    <td data-label="{{ __('department_files.columns.owner') }}">{{ $name($row->owner_name_ar, $row->owner_name_en) }}</td>
                    <td data-label="{{ __('department_files.columns.version') }}">{{ $row->current_version_number ?? '—' }} / {{ $row->latest_version_number }}</td>
                    <td data-label="{{ __('department_files.columns.state') }}">@include('finance.files._state', ['state' => $row->current_version_id !== null ? 'available' : ((int) $row->pending_versions > 0 ? 'pending_scan' : 'none')])
                        @if($row->current_version_id !== null && (int) $row->pending_versions > 0)<span class="d-block small text-body-secondary">{{ __('department_files.states.pending_scan') }}</span>@endif</td>
                    <td data-label="{{ __('department_files.columns.updated') }}"><time dir="ltr" datetime="{{ str_replace(' ', 'T', $time($row->updated_at)) }}Z">{{ $time($row->updated_at) }}</time></td>
                    <td data-label="{{ __('department_files.columns.details') }}"><a class="btn btn-sm btn-outline-primary" href="{{ route($showRoute, ['id' => $row->id, 'lang' => $locale]) }}"><i class="ti tabler-eye" aria-hidden="true"></i> {{ __('department_files.view') }}</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
@if($paginate ?? true)@include('visa.requests._pagination', ['paginator' => $files])@endif
