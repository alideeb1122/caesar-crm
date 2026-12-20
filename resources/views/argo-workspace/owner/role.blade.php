@extends('owner.layout')
@section('content')
{{--
    ARGO-SPACE-1: create or edit one Argo role. "Preview" posts intent=preview and shows the result and the grants it
    affects; only then a "Save" of exactly the previewed state is offered (AccessRoles::save checks the token).
--}}
@php
    $template = $state['template_key'] !== null ? \App\ArgoWorkspace\ArgoPermissions::TEMPLATES[$state['template_key']] : null;
    $action = $role === null ? route('owner.argo-access.roles.store', ['lang' => $locale]) : route('owner.argo-access.roles.update', ['id' => $role->id, 'lang' => $locale]);
    $values = $preview === null && old('name_ar') !== null ? ['name_ar' => old('name_ar'), 'name_en' => old('name_en'), 'scope' => old('scope', $state['scope']), 'permissions' => (array) old('permissions', [])] : $state;
@endphp
<div class="page-heading"><div><h1>{{ $role === null ? __('argo_workspace.roles.new') : __('argo_workspace.roles.edit') }}</h1><p>{{ __('argo_workspace.roles.help') }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ route('owner.argo-access.index', ['lang' => $locale]) }}#argo-roles">{{ __('argo_workspace.back') }}</a></div>

@if($preview !== null)
    <section class="card mb-6 border border-primary" aria-labelledby="argo-role-preview-title" data-argo-role-preview>
        <div class="card-header"><h2 id="argo-role-preview-title" class="h5 mb-0">{{ __('argo_workspace.preview') }}: <bdi>{{ $locale === 'ar' ? $preview['state']['name_ar'] : $preview['state']['name_en'] }}</bdi></h2></div>
        <div class="card-body">
            <p>{{ __('argo_workspace.roles.scope') }}: {{ __('argo_workspace.scopes.'.$preview['state']['scope']) }}</p>
            <ul class="d-flex flex-wrap gap-2 list-unstyled" data-argo-preview-permissions>
                @foreach($preview['state']['permissions'] as $key)<li class="badge bg-label-primary">{{ __('argo_workspace.permissions.'.$key) }}</li>@endforeach
            </ul>
            @if($preview['problems'] !== [])
                <div class="alert alert-danger" role="alert" data-argo-preview-problems><ul class="mb-0">@foreach($preview['problems'] as $problem)<li>{{ $problem }}</li>@endforeach</ul></div>
            @endif
            @if($role !== null)
                <h3 class="h6">{{ __('argo_workspace.roles.affected') }}</h3>
                @if($preview['affected'] === [])
                    <p class="text-body-secondary">{{ __('argo_workspace.roles.no_affected') }}</p>
                @else
                    <ul data-argo-preview-affected>
                        @foreach($preview['affected'] as $grant)
                            <li><span dir="ltr">{{ $grant->account_code }}</span>
                                — <bdi>{{ \App\Identity\AccountName::display($grant->display_name_ar, $grant->display_name_en, $locale) }}</bdi>:
                                {{ __('argo_workspace.roles.count', ['count' => count($grant->before)]) }} → {{ __('argo_workspace.roles.count', ['count' => count($grant->after)]) }}</li>
                        @endforeach
                    </ul>
                @endif
            @endif
            @if($preview['problems'] === [])
                <form method="post" action="{{ $action }}" data-busy-form data-argo-role-save>
                    @csrf
                    <input type="hidden" name="intent" value="save">
                    <input type="hidden" name="preview_token" value="{{ $preview['token'] }}">
                    @if($preview['version'] !== null)<input type="hidden" name="version" value="{{ $preview['version'] }}">@endif
                    @if($preview['state']['template_key'] !== null)<input type="hidden" name="template_key" value="{{ $preview['state']['template_key'] }}">@endif
                    <input type="hidden" name="name_ar" value="{{ $preview['state']['name_ar'] }}">
                    <input type="hidden" name="name_en" value="{{ $preview['state']['name_en'] }}">
                    <input type="hidden" name="scope" value="{{ $preview['state']['scope'] }}">
                    @foreach($preview['state']['permissions'] as $key)<input type="hidden" name="permissions[]" value="{{ $key }}">@endforeach
                    <div class="mb-3"><label class="form-label" for="role-reason">{{ __('argo_workspace.reason_optional') }}</label>
                        <input class="form-control" id="role-reason" name="reason" maxlength="500" value="{{ $preview['reason'] }}"></div>
                    <x-vuexy-submit :label="__('argo_workspace.save')" :busy-label="__('argo_workspace.saving')" icon="device-floppy" />
                </form>
            @endif
        </div>
    </section>
@endif

<form method="post" action="{{ $action }}" class="card mb-6" data-busy-form data-argo-role-form>
    @csrf
    <input type="hidden" name="intent" value="preview">
    @if($state['template_key'] !== null)<input type="hidden" name="template_key" value="{{ $state['template_key'] }}">@endif
    <div class="card-body">
        <div class="row g-4 mb-5">
            <div class="col-md-4"><label class="form-label" for="role-name-ar">{{ __('argo_workspace.roles.name_ar') }}</label>
                <input class="form-control" id="role-name-ar" name="name_ar" maxlength="120" required dir="rtl" value="{{ $values['name_ar'] }}"></div>
            <div class="col-md-4"><label class="form-label" for="role-name-en">{{ __('argo_workspace.roles.name_en') }}</label>
                <input class="form-control" id="role-name-en" name="name_en" maxlength="120" required dir="ltr" value="{{ $values['name_en'] }}"></div>
            <div class="col-md-4"><label class="form-label" for="role-scope">{{ __('argo_workspace.roles.scope') }}</label>
                @if($role === null)
                    <select class="form-select" id="role-scope" name="scope">
                        @foreach(\App\ArgoWorkspace\ArgoPermissions::SCOPES as $scope)<option value="{{ $scope }}" @selected($values['scope'] === $scope)>{{ __('argo_workspace.scopes.'.$scope) }}</option>@endforeach
                    </select>
                @else
                    <input class="form-control" id="role-scope" value="{{ __('argo_workspace.scopes.'.$role->scope) }}" readonly aria-describedby="role-scope-help">
                    <p id="role-scope-help" class="form-text">{{ __('argo_workspace.roles.scope_fixed') }}</p>
                @endif
            </div>
        </div>
        <h2 class="h6">{{ __('argo_workspace.roles.permissions') }}</h2>
        @include('argo-workspace.owner._permissions', ['name' => 'permissions', 'checked' => $values['permissions'], 'hint' => $template['optional'] ?? []])
        <p class="form-text mt-3">{{ __('argo_workspace.rules.owner_only') }}</p>
        <x-vuexy-submit class="mt-3" :label="__('argo_workspace.preview')" :busy-label="__('argo_workspace.preview')" icon="eye" />
    </div>
</form>

@if($role !== null)
    <section class="card mb-6" aria-labelledby="argo-role-status-title" data-argo-role-status="{{ $role->status }}">
        <div class="card-header"><h2 id="argo-role-status-title" class="h5 mb-0">{{ __('argo_workspace.'.($role->status === 'archived' ? 'restore' : 'archive')) }}</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('owner.argo-access.roles.status', ['id' => $role->id, 'lang' => $locale]) }}" class="row g-3 align-items-end mb-4" data-busy-form>
                @csrf
                <input type="hidden" name="version" value="{{ $role->version }}"><input type="hidden" name="active" value="{{ $role->status === 'archived' ? '1' : '0' }}">
                <div class="col-md-8"><label class="form-label" for="role-status-reason">{{ __('argo_workspace.reason_optional') }}</label><input class="form-control" id="role-status-reason" name="reason" maxlength="500"></div>
                <div class="col-md-4"><button class="btn btn-outline-{{ $role->status === 'archived' ? 'success' : 'danger' }}" type="submit">{{ __('argo_workspace.'.($role->status === 'archived' ? 'restore' : 'archive')) }}</button></div>
            </form>
        </div>
    </section>
@endif
@endsection
@push('workspace_scripts')
    <script src="{{ asset('js/argo-space.js').'?v='.substr(hash_file('sha256', public_path('js/argo-space.js')), 0, 12) }}" defer></script>
@endpush
