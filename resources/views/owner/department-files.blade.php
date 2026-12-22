@extends('owner.layout')
@section('content')
{{-- Read-only: the Owner sees every department's administrative files, narrowed by department and creator; no upload, edit or editor exists here. --}}
@include('finance.delivery._assets')
<div class="page-heading"><div><h1>{{ __('department_files.owner_title') }}</h1><p>{{ __('department_files.owner_help') }}</p></div></div>
@php
    $name = fn (?string $ar, ?string $en): string => (string) (($locale === 'ar' ? $ar : $en) ?: $ar);
    $groups = $files->getCollection()->groupBy('department_id');
@endphp
<section class="card mb-6" aria-labelledby="department-files-filter-title">
    <div class="card-body">
        <h2 id="department-files-filter-title" class="visually-hidden">{{ __('department_files.filter_apply') }}</h2>
        <form method="get" action="{{ route('owner.department-files.index') }}" class="row g-3 align-items-end">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div class="col-sm-5"><label class="form-label" for="filter-department">{{ __('department_files.filter_department') }}</label>
                <select class="form-select" id="filter-department" name="department"><option value="">{{ __('department_files.filter_all') }}</option>@foreach($departments as $department)<option value="{{ $department->id }}" @selected(($filters['department'] ?? null) === (int) $department->id)>{{ $name($department->name_ar, $department->name_en) }}</option>@endforeach</select></div>
            <div class="col-sm-5"><label class="form-label" for="filter-creator">{{ __('department_files.filter_creator') }}</label>
                <select class="form-select" id="filter-creator" name="creator"><option value="">{{ __('department_files.filter_all') }}</option>@foreach($creators as $creator)<option value="{{ $creator->id }}" @selected(($filters['creator'] ?? null) === (int) $creator->id)>{{ $name($creator->display_name_ar, $creator->display_name_en) }}</option>@endforeach</select></div>
            <div class="col-sm-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="ti tabler-adjustments-horizontal" aria-hidden="true"></i> {{ __('department_files.filter_apply') }}</button></div>
        </form>
    </div>
</section>
@if($files->isEmpty())
    <section class="card"><div class="card-body"><x-motion-scene /><p class="mb-0" role="status">{{ __('department_files.empty') }}</p></div></section>
@endif
@foreach($groups as $departmentFiles)
    @php($first = $departmentFiles->first())
    <section class="card mb-6">
        <div class="card-header"><h2 class="h5 mb-0"><i class="ti tabler-folder" aria-hidden="true"></i> {{ $name($first->department_name_ar, $first->department_name_en) }}</h2></div>
        <div class="card-body">@include('finance.files._table', ['files' => $departmentFiles, 'paginate' => false, 'showRoute' => 'owner.department-files.show', 'withDepartment' => false])</div>
    </section>
@endforeach
@include('visa.requests._pagination', ['paginator' => $files])
@endsection
