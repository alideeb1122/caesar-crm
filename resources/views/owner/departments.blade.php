@extends('owner.layout')
@section('content')
<div class="page-heading"><div><h1 class="icon-heading"><x-workspace-icon name="departments" />{{ __('owner_departments.title') }}</h1><p>{{ __('owner_departments.help') }}</p></div></div>
<div class="department-management">
    <section class="card department-list" aria-labelledby="department-list-title">
        <header class="card-header"><h2 id="department-list-title" class="icon-heading"><x-workspace-icon name="departments" />{{ __('owner_departments.list') }}</h2></header>
        @forelse($departments as $department)
            <article class="department-row">
                <div><h3>{{ $locale === 'ar' ? $department->name_ar : $department->name_en }}</h3><span dir="ltr">{{ $department->code }}</span></div>
                <span class="record-status"><x-workspace-icon :name="$department->status === 'active' ? 'success' : 'pending'" />{{ __('owner_departments.'.$department->status) }}</span>
            </article>
            @if($department->status === 'inactive')
                <details class="department-activation" @if((int) old('activation_department_id') === (int) $department->id) open @endif>
                    <summary>{{ __('owner_departments.activate') }}</summary>
                    <p class="form-text">{{ __('owner_departments.leader_required') }}</p>
                    <form method="post" data-busy-form action="{{ route('owner.departments.activate', ['id' => $department->id, 'lang' => $locale]) }}">
                        @csrf
                        <label class="form-label" for="activation-reason-{{ $department->id }}">{{ __('owner_departments.reason') }}</label>
                        <input class="form-control" id="activation-reason-{{ $department->id }}" name="reason" maxlength="1000" required value="{{ (int) old('activation_department_id') === (int) $department->id ? old('activation_reason') : '' }}">
                        <x-vuexy-submit :label="__('owner_departments.activate')" :busy-label="__('owner_departments.activating')" icon="circle-check" />
                    </form>
                </details>
            @endif
        @empty
            <x-motion-scene />
            <p class="department-empty">{{ __($departments->total() === 0 ? 'owner_departments.empty' : 'owner_departments.empty_page') }}</p>
        @endforelse
        <nav class="department-pagination" aria-label="{{ __('owner_departments.pages') }}">
            @if($departments->previousPageUrl())<a href="{{ $departments->previousPageUrl() }}">{{ __('owner_departments.previous') }}</a>@endif
            @if($departments->nextPageUrl())<a href="{{ $departments->nextPageUrl() }}">{{ __('owner_departments.next') }}</a>@endif
        </nav>
    </section>
    <section class="card department-create" aria-labelledby="department-create-title">
        <header class="card-header"><h2 id="department-create-title" class="icon-heading"><x-workspace-icon name="add" />{{ __('owner_departments.add') }}</h2></header>
        <form method="post" data-busy-form action="{{ route('owner.departments.create', ['lang' => $locale]) }}">
            @csrf
            <div class="mb-5">
            <label class="form-label" for="department-code">{{ __('owner_departments.code') }}</label>
            <input class="form-control" id="department-code" name="code" value="{{ old('code') }}" dir="ltr" required maxlength="40" pattern="[A-Z0-9_]+" aria-describedby="{{ $errors->has('code') ? 'department-code-help department-code-error' : 'department-code-help' }}" aria-invalid="{{ $errors->has('code') ? 'true' : 'false' }}">
            @error('code')<p id="department-code-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
            <p id="department-code-help" class="form-text">{{ __('owner_departments.code_help') }}</p>
            </div>
            @foreach(['name_ar' => 'rtl', 'name_en' => 'ltr'] as $field => $fieldDirection)
                <div class="mb-5">
                <label class="form-label" for="department-{{ $field }}">{{ __('owner_departments.'.$field) }}</label>
                <input class="form-control" id="department-{{ $field }}" name="{{ $field }}" value="{{ old($field) }}" dir="{{ $fieldDirection }}" required maxlength="120" @if($errors->has($field)) aria-invalid="true" aria-describedby="department-{{ $field }}-error" @endif>
                @error($field)<p id="department-{{ $field }}-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
                </div>
            @endforeach
            <div class="mb-5">
            <label class="form-label" for="department-order">{{ __('owner_departments.display_order') }}</label>
            <input class="form-control" id="department-order" name="display_order" type="number" value="{{ old('display_order', 0) }}" min="0" max="65535" required @if($errors->has('display_order')) aria-invalid="true" aria-describedby="department-order-error" @endif>
            @error('display_order')<p id="department-order-error" class="invalid-feedback d-block">{{ $message }}</p>@enderror
            </div>
            <x-vuexy-submit :label="__('owner_departments.save')" :busy-label="__('owner_departments.saving')" icon="device-floppy" />
        </form>
    </section>
</div>
@endsection
