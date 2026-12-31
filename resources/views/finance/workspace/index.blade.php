@extends('staff.layout')
{{-- FIN-V5-29 Finance workspace: the member's own files on the left, the open files and the active file's grid on the right.
     The editor bundle (FinanceWorkspaceAssets) fills the marked regions; the settings are data, never executed script.
     FinanceWorkbooks re-authorizes every request the bundle makes. --}}
@php
    $catalogTitle = __('finance_workspace.title');
@endphp
@push('workspace_styles')
    @include('finance.workspace._assets')
@endpush
@section('content')
<div class="page-heading"><div><h1>{{ __('finance_workspace.title') }}</h1><p>{{ __('finance_workspace.help') }}</p></div></div>
@if($assets === null)
    <div class="alert alert-warning" role="alert" data-fw-not-built><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('finance_workspace.not_built') }}</div>
@endif
<noscript><div class="alert alert-warning" role="alert">{{ __('finance_workspace.no_script') }}</div></noscript>
<div class="fw" id="finance-workspace" data-finance-workspace="edit">
    <aside class="card fw-files" aria-labelledby="fw-files-title">
        <div class="card-header"><h2 id="fw-files-title" class="h6 mb-0">{{ __('finance_workspace.files_title') }}</h2></div>
        <div class="card-body">
            <div class="fw-actions">
                <button class="btn btn-sm btn-primary" type="button" data-fw-new disabled><i class="ti tabler-plus" aria-hidden="true"></i> {{ __('finance_workspace.new') }}</button>
                <button class="btn btn-sm btn-outline-primary" type="button" data-fw-import disabled><i class="ti tabler-folder" aria-hidden="true"></i> {{ __('finance_workspace.import') }}</button>
                <input type="file" multiple hidden data-fw-input accept=".xlsx,.xlsm,.xls,.xlsb,.ods,.csv,.tsv" aria-label="{{ __('finance_workspace.import') }}">
            </div>
            <p class="fw-macro-hint" data-fw-macro-hint><i class="ti tabler-alert-triangle" aria-hidden="true"></i> {{ __('finance_workspace.macro_hint') }}</p>
            <details class="fw-limits" data-fw-limits>
                <summary>{{ __('finance_workspace.limits_title') }}</summary>
                <ul class="small mb-0">@foreach(__('finance_workspace.limits') as $line)<li>{{ $line }}</li>@endforeach</ul>
            </details>
            <label class="visually-hidden" for="fw-search">{{ __('finance_workspace.search') }}</label>
            <div class="input-group input-group-sm mb-2"><span class="input-group-text"><i class="ti tabler-search" aria-hidden="true"></i></span>
                <input class="form-control" type="search" id="fw-search" placeholder="{{ __('finance_workspace.search') }}" data-fw-search autocomplete="off"></div>
            <p class="small text-body-secondary mb-2">{{ __('finance_workspace.recent_note') }}</p>
            <ul class="fw-list" data-fw-list aria-labelledby="fw-files-title"></ul>
        </div>
    </aside>
    <section class="card fw-main" aria-labelledby="fw-active-title" data-fw-main>
        <div class="fw-open" role="tablist" aria-label="{{ __('finance_workspace.open_files') }}" data-fw-open></div>
        <div class="fw-bar">
            <div class="fw-heading">
                <h2 id="fw-active-title" class="h6 mb-0" data-fw-active>{{ __('finance_workspace.no_file') }}</h2>
                <p class="small text-body-secondary mb-0" data-fw-scope></p>
            </div>
            <div class="fw-tools">
                <span class="fw-state" role="status" aria-live="polite" data-fw-state></span>
                <button class="btn btn-sm btn-primary" type="button" data-fw-save disabled><i class="ti tabler-device-floppy" aria-hidden="true"></i> {{ __('finance_workspace.save') }}</button>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-fw-rename disabled>{{ __('finance_workspace.rename') }}</button>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-fw-export disabled><i class="ti tabler-table" aria-hidden="true"></i> {{ __('finance_workspace.export') }}</button>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-fw-fullscreen aria-pressed="false">{{ __('finance_workspace.fullscreen') }}</button>
            </div>
        </div>
        <div class="fw-alert" role="alert" data-fw-alert hidden></div>
        <details class="fw-notes" data-fw-notes hidden><summary></summary><ul class="small mb-0"></ul></details>
        <div class="fw-grid" data-fw-grid><p class="fw-empty" data-fw-empty>{{ __('finance_workspace.client.empty_grid') }}</p></div>
        <details class="fw-keys">
            <summary>{{ __('finance_workspace.keys_title') }}</summary>
            <ul class="small mb-0">@foreach(__('finance_workspace.keys') as $line)<li><bdi>{{ $line }}</bdi></li>@endforeach</ul>
        </details>
    </section>
</div>
<script type="application/json" id="finance-workspace-config">@json($clientConfig)</script>
@endsection
