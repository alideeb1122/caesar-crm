@extends('staff.layout')
{{-- Administrative files of the viewer's department. DepartmentFiles scopes every list and command; forms only ever name the viewer's own folders. --}}
@php
    $departmentName = (string) (($locale === 'ar' ? $department->name_ar : $department->name_en) ?: $department->name_ar);
    $catalogTitle = __('department_files.title', ['department' => $departmentName]);
    $own = $folders->where('owner_user_id', $viewer->id);
    $roots = $own->whereNull('parent_id');
    $label = fn (object $folder): string => $folder->parent_id === null ? $folder->name : (($folders->firstWhere('id', $folder->parent_id)->name ?? '').' / '.$folder->name);
    $ownerName = fn (object $folder): string => \App\Identity\AccountName::display($folder->owner_name_ar, $folder->owner_name_en, $locale);
    $parentDefault = old('parent_id', $current !== null && $current->parent_id === null && (int) $current->owner_user_id === $viewer->id ? $current->id : '');
    $folderId = old('folder_id', $current !== null && (int) $current->owner_user_id === $viewer->id ? $current->id : null);
@endphp
@section('content')
@include('finance.delivery._assets')
@php($readsTeam = \App\DepartmentFiles\DepartmentFileAccess::readsTeam($viewer->role))
<div class="page-heading"><div><h1>{{ $catalogTitle }}</h1><p>{{ __($readsTeam ? 'department_files.help_head' : 'department_files.help', ['department' => $departmentName]) }}</p></div></div>
@if(session('status'))
    <div class="alert alert-success" role="status"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ session('status') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
@if($unscannedMode ?? false)
    <div class="alert alert-warning" role="note"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('department_files.unscanned_note') }}</div>
@else
    <p class="small text-body-secondary">{{ __('department_files.scan_note') }}</p>
@endif
<div class="row g-6">
    <div class="col-lg-4">
        <section class="card mb-6" aria-labelledby="department-folders-title">
            <div class="card-header"><h2 id="department-folders-title" class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('department_files.folders') }}</h2></div>
            <div class="card-body">
                <ul class="list-unstyled mb-4">
                    <li><a href="{{ route('staff.department-files.index', ['lang' => $locale]) }}" @if($current === null) aria-current="page" class="fw-semibold" @endif>{{ __('department_files.all_files') }}</a></li>
                    @forelse($folders as $folder)
                        <li @class(['ms-4' => $folder->parent_id !== null])>
                            <a href="{{ route('staff.department-files.index', ['lang' => $locale, 'folder' => $folder->id]) }}" @if($current?->id === $folder->id) aria-current="page" class="fw-semibold" @endif><i class="ti tabler-folder" aria-hidden="true"></i> <bdi>{{ $folder->name }}</bdi></a>
                            @if($readsTeam && (int) $folder->owner_user_id !== $viewer->id)<span class="small text-body-secondary">— {{ $ownerName($folder) }}</span>@endif
                        </li>
                    @empty
                        <li class="text-body-secondary">{{ __('department_files.no_folders') }}</li>
                    @endforelse
                </ul>
                <form data-busy-form method="post" action="{{ route('staff.department-files.folders.store') }}" class="d-grid gap-3">
                    @csrf
                    <input type="hidden" name="lang" value="{{ $locale }}">
                    <h3 class="h6 mb-0">{{ __('department_files.new_folder') }}</h3>
                    <div><label class="form-label" for="folder-name">{{ __('department_files.folder_name') }}</label><input class="form-control" id="folder-name" name="name" maxlength="120" required value="{{ old('name') }}"></div>
                    <div><label class="form-label" for="folder-parent">{{ __('department_files.parent') }}</label>
                        <select class="form-select" id="folder-parent" name="parent_id"><option value="">{{ __('department_files.parent_none') }}</option>@foreach($roots as $root)<option value="{{ $root->id }}" @selected((string) $parentDefault === (string) $root->id)>{{ $root->name }}</option>@endforeach</select></div>
                    <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('department_files.create_folder') }}</button>
                </form>
            </div>
        </section>
    </div>
    <div class="col-lg-8">
        <section class="card mb-6" aria-labelledby="department-files-title">
            <div class="card-header"><h2 id="department-files-title" class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ $current === null ? __('department_files.all_files') : $current->name }}</h2></div>
            <div class="card-body">@include('finance.files._table', ['showRoute' => 'staff.department-files.show', 'withDepartment' => false])</div>
        </section>
        @if($own->isNotEmpty())
            <section class="card mb-6" aria-labelledby="department-upload-title">
                <div class="card-header"><h2 id="department-upload-title" class="h5 mb-0"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('department_files.upload_title') }}</h2></div>
                <div class="card-body">
                    <form data-busy-form method="post" action="{{ route('staff.department-files.store') }}" enctype="multipart/form-data" class="d-grid gap-3">
                        @csrf
                        <input type="hidden" name="lang" value="{{ $locale }}">
                        <div><label class="form-label" for="upload-folder">{{ __('department_files.folder') }}</label>
                            <select class="form-select" id="upload-folder" name="folder_id" required>@foreach($own as $folder)<option value="{{ $folder->id }}" @selected((string) $folderId === (string) $folder->id)>{{ $label($folder) }}</option>@endforeach</select></div>
                        <div><label class="form-label" for="upload-title">{{ __('department_files.title_field') }}</label><input class="form-control" id="upload-title" name="title" maxlength="190" value="{{ old('title') }}" aria-describedby="upload-title-help"><p id="upload-title-help" class="form-text mb-0">{{ __('department_files.title_help') }}</p></div>
                        <div><label class="form-label" for="upload-file">{{ __('department_files.file') }}</label><input class="form-control" id="upload-file" name="file" type="file" required accept=".docx,.xlsx,.pptx,.pdf,.jpg,.jpeg,.png,.webp" aria-describedby="upload-file-help"><p id="upload-file-help" class="form-text mb-0">{{ __('department_files.file_help') }}</p></div>
                        <button class="btn btn-primary" type="submit"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('department_files.upload') }}</button>
                    </form>
                </div>
            </section>
            @if($editorEnabled)
                <section class="card mb-6" aria-labelledby="department-blank-title">
                    <div class="card-header"><h2 id="department-blank-title" class="h5 mb-0"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('department_files.blank_title') }}</h2></div>
                    <div class="card-body">
                        <form data-busy-form method="post" action="{{ route('staff.department-files.blank') }}" class="d-grid gap-3">
                            @csrf
                            <input type="hidden" name="lang" value="{{ $locale }}">
                            <div><label class="form-label" for="blank-folder">{{ __('department_files.folder') }}</label>
                                <select class="form-select" id="blank-folder" name="folder_id" required>@foreach($own as $folder)<option value="{{ $folder->id }}" @selected((string) $folderId === (string) $folder->id)>{{ $label($folder) }}</option>@endforeach</select></div>
                            <div><label class="form-label" for="blank-title">{{ __('department_files.title_field') }}</label><input class="form-control" id="blank-title" name="title" maxlength="190" required></div>
                            <div><label class="form-label" for="blank-kind">{{ __('department_files.kind') }}</label>
                                <select class="form-select" id="blank-kind" name="kind">@foreach(array_keys(\App\DepartmentFiles\DepartmentFiles::BLANK) as $kind)<option value="{{ $kind }}">{{ __('department_files.kinds.'.$kind) }}</option>@endforeach</select></div>
                            <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('department_files.create_blank') }}</button>
                        </form>
                    </div>
                </section>
            @endif
        @endif
    </div>
</div>
@endsection
