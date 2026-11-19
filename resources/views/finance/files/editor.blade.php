@extends('staff.layout')
{{-- ONLYOFFICE editor for the creator's own clean current version. The configuration is signed server-side (JWT); the page adds nothing to it. --}}
@php
    $catalogTitle = __('department_files.editor_title', ['title' => $file->title]);
@endphp
@section('content')
<div class="page-heading"><div><h1>{{ $catalogTitle }}</h1><p>{{ __('department_files.editor_note') }}</p></div></div>
<a class="btn btn-sm btn-label-secondary mb-4" href="{{ route('staff.finance-files.show', ['id' => $file->id, 'lang' => $locale]) }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('department_files.back') }}</a>
<div style="height: 75vh"><div id="department-file-editor"></div></div>
<script src="{{ $api }}"></script>
<script>
    new DocsAPI.DocEditor('department-file-editor', @json($config));
</script>
@endsection
