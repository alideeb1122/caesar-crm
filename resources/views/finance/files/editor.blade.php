@extends('staff.layout')
{{-- ONLYOFFICE editor for the creator's own newest usable version. The configuration is signed server-side (JWT); the page adds nothing to it. --}}
@php
    $catalogTitle = __('department_files.editor_title', ['title' => $file->title]);
@endphp
@section('content')
<div class="page-heading"><div><h1>{{ $catalogTitle }}</h1><p>{{ $unscanned ? __('department_files.editor_note_unscanned') : __('department_files.editor_note') }}</p></div></div>
@if($unscanned)
    <div class="alert alert-warning" role="note"><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('department_files.editor_unscanned') }} {{ __('department_files.version_number', ['number' => $version->version_number]) }}</div>
@endif
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('staff.department-files.show', ['id' => $file->id, 'lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('department_files.back') }}</a>
<div style="height: 75vh"><div id="department-file-editor"></div></div>
<script src="{{ $api }}"></script>
<script>
    new DocsAPI.DocEditor('department-file-editor', @json($config));
</script>
@endsection
