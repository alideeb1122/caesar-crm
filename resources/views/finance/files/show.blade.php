@extends('staff.layout')
{{-- One file: versions for every reader in scope; new version and editor only for its creator ($canChange from DepartmentFileAccess). --}}
@php
    $catalogTitle = $file->title;
@endphp
@section('content')
@include('finance.delivery._assets')
<div class="page-heading"><div>
    <h1><bdi>{{ $file->title }}</bdi></h1>
    <p><i class="ti tabler-folder" aria-hidden="true"></i> <bdi>{{ $file->folder_name }}</bdi> — {{ \App\Identity\AccountName::display($file->owner_name_ar, $file->owner_name_en, $locale) }}</p>
</div></div>
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('staff.department-files.index', ['lang' => $locale, 'folder' => $file->folder_id]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('department_files.back') }}</a>
@if(session('status'))
    <div class="alert alert-success" role="status"><i class="ti tabler-circle-check" aria-hidden="true"></i> {{ session('status') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
@if(! $canChange)
    <div class="alert alert-info" role="note"><i class="ti tabler-lock" aria-hidden="true"></i> {{ __('department_files.read_only') }}</div>
@endif
@if(in_array($file->state, ['available', 'unscanned'], true) && (int) $file->pending_versions > 0)
    <div class="alert alert-warning" role="status">{{ __('department_files.pending_note') }}</div>
@endif
@if($lastEditFailure ?? null)
    <div class="alert alert-danger" role="status"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('department_files.editor_failures.'.$lastEditFailure->safe_error_code) }}</div>
@endif
@if($canEdit)
    <p><a class="btn btn-primary" href="{{ route('staff.department-files.edit', ['id' => $file->id, 'lang' => $locale]) }}"><i class="ti tabler-settings" aria-hidden="true"></i> {{ __('department_files.open_editor') }}</a></p>
@elseif($editorWaiting ?? false)
    <p class="text-body-secondary">{{ __('department_files.editor_waiting') }}</p>
@endif
@include('finance.files._versions', ['downloadRoute' => 'staff.department-files.download'])
@if($canChange)
    <section class="card mb-6" aria-labelledby="department-version-title">
        <div class="card-header"><h2 id="department-version-title" class="h5 mb-0"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('department_files.new_version') }}</h2></div>
        <div class="card-body">
            <form data-busy-form method="post" action="{{ route('staff.department-files.versions.store', ['id' => $file->id]) }}" enctype="multipart/form-data" class="d-grid gap-3">
                @csrf
                <input type="hidden" name="lang" value="{{ $locale }}">
                <div><label class="form-label" for="version-file">{{ __('department_files.file') }}</label><input class="form-control" id="version-file" name="file" type="file" required accept=".docx,.xlsx,.pptx,.pdf,.jpg,.jpeg,.png,.webp" aria-describedby="version-file-help"><p id="version-file-help" class="form-text mb-0">{{ __('department_files.file_help') }}</p></div>
                <button class="btn btn-outline-primary" type="submit"><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('department_files.new_version') }}</button>
            </form>
        </div>
    </section>
@endif
@endsection
