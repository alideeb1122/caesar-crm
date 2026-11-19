@extends('owner.layout')
@section('content')
{{-- Read-only: the Owner sees every department's administrative files; no upload, edit or editor exists here. --}}
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('department_files.owner_title') }}</h1><p>{{ __('department_files.owner_help') }}</p></div></div>
@php($groups = $files->getCollection()->groupBy('department_id'))
@if($files->isEmpty())
    <section class="card"><div class="card-body"><p class="mb-0" role="status">{{ __('department_files.empty') }}</p></div></section>
@endif
@foreach($groups as $departmentFiles)
    @php($first = $departmentFiles->first())
    <section class="card mb-6">
        <div class="card-header"><h2 class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ ($locale === 'ar' ? $first->department_name_ar : $first->department_name_en) ?: $first->department_name_ar }}</h2></div>
        <div class="card-body">@include('finance.files._table', ['files' => $departmentFiles, 'paginate' => false, 'showRoute' => 'owner.department-files.show', 'withDepartment' => false])</div>
    </section>
@endforeach
@include('visa.requests._pagination', ['paginator' => $files])
@endsection
