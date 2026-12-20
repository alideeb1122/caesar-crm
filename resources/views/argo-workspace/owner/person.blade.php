@extends('owner.layout')
@section('content')
{{--
    ARGO-SPACE-1: one account's Argo grants. Each grant is listed with its own scope and effective permissions; they never
    merge. "Preview" posts intent=preview and shows the grant's effective permissions; only then a "Save" of exactly that
    grant is offered (AccessGrants::save checks the token and the version).
--}}
@php
    $name = fn (?string $ar, ?string $en): string => (string) ($locale === 'ar' ? $ar : $en);
    $place = fn (object $grant): string => $grant->branch_id === null ? __('argo_workspace.grants.company_wide')
        : $name($grant->branch_ar, $grant->branch_en).' / '.($grant->team_id === null ? __('argo_workspace.grants.whole_branch') : $name($grant->team_ar, $grant->team_en));
    $active = array_values(array_filter($grants, fn (object $grant): bool => $grant->status === 'active'));
    $revoked = array_values(array_filter($grants, fn (object $grant): bool => $grant->status !== 'active'));
    $action = route('owner.argo-access.grants.save', ['user' => $person->id, 'lang' => $locale]);
    $draft = $preview['state'] ?? ($editing === null ? ['role_id' => old('role_id'), 'branch_id' => old('branch_id'), 'team_id' => old('team_id'), 'allow' => (array) old('allow', []), 'deny' => (array) old('deny', [])]
        : ['role_id' => $editing->role_id, 'branch_id' => $editing->branch_id, 'team_id' => $editing->team_id, 'allow' => old('allow', $editing->allow), 'deny' => old('deny', $editing->deny)]);
    $badges = fn (array $keys, string $tone): string => collect($keys)->map(fn (string $key): string => '<li class="badge bg-label-'.$tone.'">'.e(__('argo_workspace.permissions.'.$key)).'</li>')->implode('');
@endphp
<div class="page-heading"><div><h1>{{ __('argo_workspace.grants.title') }}</h1>
    <p><bdi>{{ \App\Identity\AccountName::display($person->display_name_ar, $person->display_name_en, $locale) }}</bdi> · <span dir="ltr">{{ $person->account_code }}</span></p>
    <p class="text-body-secondary mb-0">{{ __('argo_workspace.grants.help') }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ route('owner.argo-access.index', ['lang' => $locale]) }}">{{ __('argo_workspace.back') }}</a></div>
@if(! $person->active_staff)<div class="alert alert-warning" role="alert" data-argo-not-staff>{{ __('argo_workspace.grants.not_active_staff') }}</div>@endif

<section class="mb-6" aria-label="{{ __('argo_workspace.staff.grants') }}" data-argo-grants="{{ count($active) }}">
    @forelse($active as $grant)
        <article class="card mb-4" data-argo-grant="{{ $grant->id }}">
            <div class="card-header d-flex flex-wrap justify-content-between gap-2">
                <div><h2 class="h5 mb-1"><bdi>{{ $name($grant->role_ar, $grant->role_en) }}</bdi>
                    @if($grant->role_status !== 'active')<span class="badge bg-label-secondary ms-1">{{ __('argo_workspace.archived') }}</span>@endif</h2>
                    <p class="mb-0 text-body-secondary"><bdi>{{ $place($grant) }}</bdi></p></div>
                @if($person->active_staff && $grant->role_status === 'active')
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('owner.argo-access.staff', ['user' => $person->id, 'grant' => $grant->id, 'lang' => $locale]) }}#argo-grant-form"><i class="ti tabler-adjustments-horizontal" aria-hidden="true"></i>{{ __('argo_workspace.grants.edit') }}</a>
                @endif
            </div>
            <div class="card-body">
                <h3 class="h6">{{ __('argo_workspace.grants.effective') }}</h3>
                <ul class="d-flex flex-wrap gap-2 list-unstyled" data-argo-grant-effective>{!! $badges($grant->effective, 'primary') !!}</ul>
                @if($grant->allow !== [])<h3 class="h6">{{ __('argo_workspace.grants.allow') }}</h3><ul class="d-flex flex-wrap gap-2 list-unstyled">{!! $badges($grant->allow, 'success') !!}</ul>@endif
                @if($grant->deny !== [])<h3 class="h6">{{ __('argo_workspace.grants.deny') }}</h3><ul class="d-flex flex-wrap gap-2 list-unstyled">{!! $badges($grant->deny, 'danger') !!}</ul>@endif
                <form method="post" action="{{ route('owner.argo-access.grants.revoke', ['user' => $person->id, 'grant' => $grant->id, 'lang' => $locale]) }}" class="row g-3 align-items-end mt-2" data-busy-form data-argo-revoke="{{ $grant->id }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $grant->version }}">
                    <div class="col-md-8"><label class="form-label" for="revoke-reason-{{ $grant->id }}">{{ __('argo_workspace.grants.revoke_reason') }}</label>
                        <input class="form-control" id="revoke-reason-{{ $grant->id }}" name="reason" maxlength="500" required></div>
                    <div class="col-md-4"><button class="btn btn-outline-danger" type="submit"><i class="ti tabler-ban" aria-hidden="true"></i>{{ __('argo_workspace.grants.revoke') }}</button></div>
                </form>
            </div>
        </article>
    @empty
        <p class="text-body-secondary" data-argo-no-grants>{{ __('argo_workspace.grants.none') }}</p>
    @endforelse
</section>

@if($preview !== null)
    <section class="card mb-6 border border-primary" aria-labelledby="argo-grant-preview-title" data-argo-grant-preview>
        <div class="card-header"><h2 id="argo-grant-preview-title" class="h5 mb-1">{{ __('argo_workspace.preview') }}: {{ __('argo_workspace.grants.effective') }}</h2>
            <p class="mb-0 text-body-secondary">{{ __('argo_workspace.grants.effective_help') }}</p></div>
        <div class="card-body">
            @php
                $previewBranch = collect($branches)->firstWhere('id', (int) $preview['state']['branch_id']);
                $previewTeam = $previewBranch === null ? null : collect($previewBranch->teams)->firstWhere('id', (int) $preview['state']['team_id']);
                $previewScope = $editing !== null ? $place($editing) : ($previewBranch === null ? __('argo_workspace.grants.company_wide')
                    : $name($previewBranch->name_ar, $previewBranch->name_en).' / '.($previewTeam === null ? __('argo_workspace.grants.whole_branch') : $name($previewTeam->name_ar, $previewTeam->name_en)));
            @endphp
            <dl class="argo-facts" data-argo-preview-summary>
                <dt>{{ __('argo_workspace.grants.employee') }}</dt><dd><bdi>{{ \App\Identity\AccountName::display($person->display_name_ar, $person->display_name_en, $locale) }}</bdi> · <span dir="ltr">{{ $person->account_code }}</span></dd>
                @if($preview['role'] !== null)<dt>{{ __('argo_workspace.grants.role') }}</dt><dd><bdi>{{ $name($preview['role']->name_ar, $preview['role']->name_en) }}</bdi></dd>@endif
                <dt>{{ __('argo_workspace.grants.scope') }}</dt><dd><bdi>{{ $previewScope }}</bdi></dd>
            </dl>
            <ul class="d-flex flex-wrap gap-2 list-unstyled" data-argo-preview-effective>{!! $badges($preview['effective'], 'primary') !!}</ul>
            @if($preview['problems'] !== [])
                <div class="alert alert-danger" role="alert" data-argo-preview-problems><ul class="mb-0">@foreach($preview['problems'] as $problem)<li>{{ $problem }}</li>@endforeach</ul></div>
            @else
                @if(count($active) > ($editing === null ? 0 : 1))<p class="text-body-secondary">{{ __('argo_workspace.grants.other_grants') }}</p>@endif
                <form method="post" action="{{ $action }}" data-busy-form data-argo-grant-save>
                    @csrf
                    <input type="hidden" name="intent" value="save">
                    <input type="hidden" name="preview_token" value="{{ $preview['token'] }}">
                    @if($editing !== null)<input type="hidden" name="grant_id" value="{{ $editing->id }}"><input type="hidden" name="version" value="{{ $preview['version'] }}">@endif
                    @foreach(['role_id', 'branch_id', 'team_id'] as $field)
                        @if($preview['state'][$field] !== null)<input type="hidden" name="{{ $field }}" value="{{ $preview['state'][$field] }}">@endif
                    @endforeach
                    @foreach(['allow', 'deny'] as $list)
                        @foreach($preview['state'][$list] as $key)<input type="hidden" name="{{ $list }}[]" value="{{ $key }}">@endforeach
                    @endforeach
                    <div class="mb-3"><label class="form-label" for="grant-reason">{{ __('argo_workspace.reason') }}</label>
                        <input class="form-control" id="grant-reason" name="reason" maxlength="500" required value="{{ $preview['reason'] }}"></div>
                    <x-vuexy-submit :label="__('argo_workspace.save')" :busy-label="__('argo_workspace.saving')" icon="device-floppy" />
                </form>
            @endif
        </div>
    </section>
@endif

@if($person->active_staff)
    <form method="post" action="{{ $action }}" class="card mb-6" id="argo-grant-form" data-busy-form data-argo-grant-form>
        @csrf
        <input type="hidden" name="intent" value="preview">
        @if($editing !== null)<input type="hidden" name="grant_id" value="{{ $editing->id }}">@endif
        <div class="card-header"><h2 class="h5 mb-0">{{ $editing === null ? __('argo_workspace.grants.add') : __('argo_workspace.grants.edit') }}</h2></div>
        <div class="card-body">
            @if($editing === null)
                <div class="row g-4 mb-5">
                    <div class="col-md-4"><label class="form-label" for="grant-role">{{ __('argo_workspace.grants.role') }}</label>
                        <select class="form-select" id="grant-role" name="role_id" required>
                            <option value="">—</option>
                            @foreach($roles as $role)<option value="{{ $role->id }}" @selected((string) $draft['role_id'] === (string) $role->id)>{{ $name($role->name_ar, $role->name_en) }} · {{ __('argo_workspace.scopes.'.$role->scope) }}</option>@endforeach
                        </select></div>
                    <div class="col-md-4"><label class="form-label" for="grant-branch">{{ __('argo_workspace.grants.branch') }}</label>
                        <select class="form-select" id="grant-branch" name="branch_id" data-argo-branch>
                            <option value="" data-whole="1">{{ __('argo_workspace.grants.company_wide') }}</option>
                            @foreach($branches as $branch)<option value="{{ $branch->id }}" data-whole="1" @selected((string) $draft['branch_id'] === (string) $branch->id)>{{ $name($branch->name_ar, $branch->name_en) }}</option>@endforeach
                        </select></div>
                    {{-- ARGO-CLOSE-20: the teams follow the chosen branch (argo-space.js); the role's scope is still checked on preview. --}}
                    <div class="col-md-4"><label class="form-label" for="grant-team">{{ __('argo_workspace.grants.team') }}</label>
                        <select class="form-select" id="grant-team" name="team_id" data-argo-team data-whole-label="{{ __('argo_workspace.grants.whole_branch') }}" data-choose-label="{{ __('argo_workspace.grants.whole_branch') }}">
                            <option value="">{{ __('argo_workspace.grants.whole_branch') }}</option>
                            @foreach($branches as $branch)
                                @foreach($branch->teams as $team)@if($team->status === 'active')<option value="{{ $team->id }}" data-branch="{{ $branch->id }}" @selected((string) $draft['team_id'] === (string) $team->id)>{{ $name($team->name_ar, $team->name_en) }} · {{ $name($branch->name_ar, $branch->name_en) }}</option>@endif @endforeach
                            @endforeach
                        </select></div>
                </div>
            @else
                <p class="mb-4"><bdi>{{ $name($editing->role_ar, $editing->role_en) }}</bdi> · <bdi>{{ $place($editing) }}</bdi></p>
                <h3 class="h6">{{ __('argo_workspace.grants.role_permissions') }}</h3>
                <ul class="d-flex flex-wrap gap-2 list-unstyled mb-5">{!! $badges(\App\ArgoWorkspace\AccessRows::decode($editing->role_permissions), 'secondary') !!}</ul>
            @endif
            <h3 class="h6">{{ __('argo_workspace.grants.allow') }}</h3>
            <p class="form-text">{{ __('argo_workspace.grants.allow_help') }}</p>
            @include('argo-workspace.owner._permissions', ['name' => 'allow', 'checked' => $draft['allow']])
            <h3 class="h6 mt-5">{{ __('argo_workspace.grants.deny') }}</h3>
            <p class="form-text">{{ __('argo_workspace.grants.deny_help') }}</p>
            @include('argo-workspace.owner._permissions', ['name' => 'deny', 'checked' => $draft['deny'], 'only' => $editing === null ? null : \App\ArgoWorkspace\AccessRows::decode($editing->role_permissions)])
            <p class="form-text mt-3">{{ __('argo_workspace.rules.owner_only') }}</p>
            <x-vuexy-submit class="mt-3" :label="__('argo_workspace.preview')" :busy-label="__('argo_workspace.preview')" icon="eye" />
            @if($editing !== null)<a class="btn btn-outline-secondary mt-3" href="{{ route('owner.argo-access.staff', ['user' => $person->id, 'lang' => $locale]) }}">{{ __('argo_workspace.cancel') }}</a>@endif
        </div>
    </form>
@endif

@if($revoked !== [])
    <section class="card mb-6" aria-labelledby="argo-revoked-title" data-argo-revoked="{{ count($revoked) }}">
        <div class="card-header"><h2 id="argo-revoked-title" class="h5 mb-0">{{ __('argo_workspace.grants.revoked_label') }}</h2></div>
        <ul class="list-group list-group-flush">
            @foreach($revoked as $grant)<li class="list-group-item"><bdi>{{ $name($grant->role_ar, $grant->role_en) }}</bdi> · <bdi>{{ $place($grant) }}</bdi></li>@endforeach
        </ul>
    </section>
@endif
@endsection
@push('workspace_scripts')
    <script src="{{ asset('js/argo-space.js').'?v='.substr(hash_file('sha256', public_path('js/argo-space.js')), 0, 12) }}" defer></script>
@endpush
