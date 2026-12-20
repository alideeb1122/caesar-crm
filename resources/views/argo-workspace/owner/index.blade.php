@extends('owner.layout')
@section('content')
{{-- ARGO-SPACE-1: the Owner's Argo access overview: staff, roles, branches and teams, and the latest changes.
     ARGO-CLOSE-20: the four sections are tabs (argo-space.js; all visible without scripts), new branches and teams open on
     demand, and the layout alone shows the saved status and refusals. --}}
@php
    $name = fn (object $row): string => (string) ($locale === 'ar' ? $row->name_ar : $row->name_en);
@endphp
<div class="page-heading"><div><h1>{{ __('argo_workspace.title') }}</h1><p class="mb-0">{{ __('argo_workspace.help') }}</p></div></div>

<div data-argo-tabs>
<div class="argo-tabs mb-4" data-argo-tablist aria-label="{{ __('argo_workspace.title') }}" hidden>
    @foreach(['staff', 'roles', 'places', 'history'] as $section)<button type="button" aria-controls="argo-{{ $section }}">{{ __('argo_workspace.sections.'.$section) }}</button>@endforeach
</div>
<section class="card mb-6" id="argo-staff" aria-labelledby="argo-staff-title" data-argo-access-staff>
    <div class="card-header"><h2 id="argo-staff-title" class="h5 mb-1">{{ __('argo_workspace.sections.staff') }}</h2><p class="mb-0 text-body-secondary">{{ __('argo_workspace.staff.help') }}</p></div>
    <div class="card-body">
        @if($staff === [])
            <p class="mb-0 text-body-secondary">{{ __('argo_workspace.staff.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('argo_workspace.staff.name') }}</th><th scope="col">{{ __('argo_workspace.staff.code') }}</th>
                        <th scope="col">{{ __('argo_workspace.staff.department') }}</th><th scope="col">{{ __('argo_workspace.staff.grants') }}</th><th scope="col"><span class="visually-hidden">{{ __('argo_workspace.staff.open') }}</span></th></tr></thead>
                    <tbody>
                    @foreach($staff as $person)
                        <tr data-argo-staff="{{ $person->account_code }}">
                            <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.staff.name') }}</span><bdi>{{ \App\Identity\AccountName::display($person->display_name_ar, $person->display_name_en, $locale) }}</bdi></td>
                            <td dir="ltr"><span class="space-field" aria-hidden="true">{{ __('argo_workspace.staff.code') }}</span>{{ $person->account_code }}</td>
                            <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.staff.department') }}</span>{{ $locale === 'ar' ? $person->department_ar : $person->department_en }}</td>
                            <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.staff.grants') }}</span>@if($person->status !== 'active')<span class="badge bg-label-warning">{{ __('argo_space.inactive') }}</span>@elseif($person->grant_count > 0)<span class="badge bg-label-success">{{ $person->grant_count }}</span>@else<span class="badge bg-label-secondary">{{ __('argo_workspace.staff.no_access') }}</span>@endif</td>
                            <td><a class="btn btn-sm btn-outline-primary" href="{{ route('owner.argo-access.staff', ['user' => $person->id, 'lang' => $locale]) }}"><i class="ti tabler-users" aria-hidden="true"></i>{{ __('argo_workspace.staff.open') }}</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>

<section class="card mb-6" id="argo-roles" aria-labelledby="argo-roles-title" data-argo-access-roles>
    <div class="card-header d-flex flex-wrap justify-content-between gap-3">
        <div><h2 id="argo-roles-title" class="h5 mb-1">{{ __('argo_workspace.sections.roles') }}</h2><p class="mb-0 text-body-secondary">{{ __('argo_workspace.roles.help') }}</p></div>
        <form method="get" action="{{ route('owner.argo-access.roles.create') }}" class="d-flex flex-wrap gap-2 align-items-end">
            <input type="hidden" name="lang" value="{{ $locale }}">
            <div><label class="form-label" for="argo-template">{{ __('argo_workspace.roles.from_template') }}</label>
                <select class="form-select" id="argo-template" name="template">
                    <option value="">{{ __('argo_workspace.roles.blank') }}</option>
                    @foreach($templates as $template)<option value="{{ $template }}">{{ __('argo_workspace.templates.'.$template) }}</option>@endforeach
                </select></div>
            <button class="btn btn-primary" type="submit"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('argo_workspace.roles.new') }}</button>
        </form>
    </div>
    <div class="card-body">
        @if($roles === [])
            <p class="mb-0 text-body-secondary">{{ __('argo_workspace.roles.empty') }}</p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">{{ __('argo_workspace.grants.role') }}</th><th scope="col">{{ __('argo_workspace.roles.scope') }}</th>
                        <th scope="col">{{ __('argo_workspace.roles.permissions') }}</th><th scope="col">{{ __('argo_workspace.staff.grants') }}</th><th scope="col"><span class="visually-hidden">{{ __('argo_workspace.history.action') }}</span></th></tr></thead>
                    <tbody>
                    @foreach($roles as $role)
                        <tr data-argo-role="{{ $role->id }}" data-argo-role-status="{{ $role->status }}">
                            <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.grants.role') }}</span><a href="{{ route('owner.argo-access.roles.edit', ['id' => $role->id, 'lang' => $locale]) }}"><bdi>{{ $name($role) }}</bdi></a>
                                @if($role->status === 'archived')<span class="badge bg-label-secondary ms-1">{{ __('argo_workspace.archived') }}</span>@endif</td>
                            <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.roles.scope') }}</span>{{ __('argo_workspace.scopes.'.$role->scope) }}</td>
                            <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.roles.permissions') }}</span>{{ __('argo_workspace.roles.count', ['count' => count($role->permission_list)]) }}</td>
                            <td><span class="space-field" aria-hidden="true">{{ __('argo_workspace.staff.grants') }}</span>{{ $role->grant_count }}</td>
                            <td class="d-flex flex-wrap gap-2">
                                <form method="post" action="{{ route('owner.argo-access.roles.copy', ['id' => $role->id, 'lang' => $locale]) }}" data-busy-form>@csrf
                                    <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('argo_workspace.roles.copy') }}</button></form>
                                @if($role->status === 'archived' || $role->grant_count === 0)
                                    <form method="post" action="{{ route('owner.argo-access.roles.status', ['id' => $role->id, 'lang' => $locale]) }}" data-busy-form>@csrf
                                        <input type="hidden" name="version" value="{{ $role->version }}"><input type="hidden" name="active" value="{{ $role->status === 'archived' ? '1' : '0' }}">
                                        <button class="btn btn-sm btn-outline-{{ $role->status === 'archived' ? 'success' : 'danger' }}" type="submit"><i class="ti tabler-{{ $role->status === 'archived' ? 'refresh' : 'ban' }}" aria-hidden="true"></i>{{ __('argo_workspace.'.($role->status === 'archived' ? 'restore' : 'archive')) }}</button></form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>

<section class="card mb-6" id="argo-places" aria-labelledby="argo-places-title" data-argo-access-places>
    <div class="card-header"><h2 id="argo-places-title" class="h5 mb-1">{{ __('argo_workspace.sections.places') }}</h2><p class="mb-0 text-body-secondary">{{ __('argo_workspace.places.help') }}</p></div>
    <div class="card-body">
        @if($branches === [])
            <p class="text-body-secondary">{{ __('argo_workspace.places.empty') }}</p>
        @else
            <ul class="list-unstyled mb-5">
                @foreach($branches as $branch)
                    <li class="mb-4" data-argo-branch="{{ $branch->id }}" data-argo-branch-status="{{ $branch->status }}">
                        @include('argo-workspace.owner._place', ['kind' => 'branch', 'place' => $branch])
                        <ul class="mt-2">
                            @forelse($branch->teams as $team)
                                <li data-argo-team="{{ $team->id }}" data-argo-team-status="{{ $team->status }}">@include('argo-workspace.owner._place', ['kind' => 'team', 'place' => $team])</li>
                            @empty
                                <li class="text-body-secondary">{{ __('argo_workspace.places.no_teams') }}</li>
                            @endforelse
                        </ul>
                    </li>
                @endforeach
            </ul>
        @endif
        <div class="row g-6">
            <details class="col-lg-6 argo-add" @if($errors->hasAny(['name_ar', 'name_en']) && old('branch_id') === null) open @endif>
            <summary class="btn btn-outline-primary"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('argo_workspace.places.add_branch') }}</summary>
            <form class="mt-3" method="post" action="{{ route('owner.argo-access.branches.store', ['lang' => $locale]) }}" data-busy-form>
                @csrf
                <div class="row g-3">
                    <div class="col-sm-6"><label class="form-label" for="branch-name-ar">{{ __('argo_workspace.roles.name_ar') }}</label><input class="form-control" id="branch-name-ar" name="name_ar" maxlength="120" required dir="rtl"></div>
                    <div class="col-sm-6"><label class="form-label" for="branch-name-en">{{ __('argo_workspace.roles.name_en') }}</label><input class="form-control" id="branch-name-en" name="name_en" maxlength="120" required dir="ltr"></div>
                </div>
                <x-vuexy-submit class="mt-3" :label="__('argo_workspace.places.add_branch')" :busy-label="__('argo_workspace.saving')" icon="plus" />
            </form>
            </details>
            @if(collect($branches)->contains('status', 'active'))
                <details class="col-lg-6 argo-add" @if($errors->hasAny(['name_ar', 'name_en', 'branch_id']) && old('branch_id') !== null) open @endif>
                <summary class="btn btn-outline-primary"><i class="ti tabler-plus" aria-hidden="true"></i>{{ __('argo_workspace.places.add_team') }}</summary>
                <form class="mt-3" method="post" action="{{ route('owner.argo-access.teams.store', ['lang' => $locale]) }}" data-busy-form>
                    @csrf
                    <div class="row g-3">
                        <div class="col-12"><label class="form-label" for="team-branch">{{ __('argo_workspace.places.branch') }}</label>
                            <select class="form-select" id="team-branch" name="branch_id" required>
                                @foreach($branches as $branch)@if($branch->status === 'active')<option value="{{ $branch->id }}">{{ $name($branch) }}</option>@endif @endforeach
                            </select></div>
                        <div class="col-sm-6"><label class="form-label" for="team-name-ar">{{ __('argo_workspace.roles.name_ar') }}</label><input class="form-control" id="team-name-ar" name="name_ar" maxlength="120" required dir="rtl"></div>
                        <div class="col-sm-6"><label class="form-label" for="team-name-en">{{ __('argo_workspace.roles.name_en') }}</label><input class="form-control" id="team-name-en" name="name_en" maxlength="120" required dir="ltr"></div>
                    </div>
                    <x-vuexy-submit class="mt-3" :label="__('argo_workspace.places.add_team')" :busy-label="__('argo_workspace.saving')" icon="plus" />
                </form>
                </details>
            @endif
        </div>
    </div>
</section>

<section class="card mb-6" id="argo-history" aria-labelledby="argo-history-title">
    <div class="card-header d-flex flex-wrap justify-content-between gap-2">
        <h2 id="argo-history-title" class="h5 mb-0">{{ __('argo_workspace.sections.history') }}</h2>
        <a class="btn btn-sm btn-outline-secondary" href="{{ route('owner.argo-access.history', ['lang' => $locale]) }}"><i class="ti tabler-history" aria-hidden="true"></i>{{ __('argo_workspace.history.all') }}</a>
    </div>
    <div class="card-body">@include('argo-workspace.owner._changes')</div>
</section>
</div>
@endsection
@push('workspace_scripts')
    <script src="{{ asset('js/argo-space.js').'?v='.substr(hash_file('sha256', public_path('js/argo-space.js')), 0, 12) }}" defer></script>
@endpush
