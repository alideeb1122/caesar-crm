{{-- FIN-V5-29: one Finance workbook copy sent with a daily report, read-only, in the staff or Owner shell. --}}
<div class="page-heading"><div><h1 dir="auto">{{ $copy['title'] }}</h1>
    <p>{{ __('finance_workspace.copy_note', ['revision' => $copy['revision'], 'saved' => \App\Finance\FinanceDailyReports::local(str_replace(['T', 'Z'], [' ', ''], $copy['saved_at']))]) }}</p></div>
    <a class="btn btn-outline-secondary" href="{{ $backUrl }}"><i class="ti tabler-arrow-{{ $direction === 'rtl' ? 'right' : 'left' }}" aria-hidden="true"></i> {{ __('finance_workspace.copy_back') }}</a></div>
@if($assets === null)
    <div class="alert alert-warning" role="alert" data-fw-not-built>{{ __('finance_workspace.not_built') }}</div>
@endif
<div class="fw fw-view" id="finance-workspace" data-finance-workspace="view">
    <section class="card fw-main" aria-labelledby="fw-active-title" data-fw-main>
        <div class="fw-bar">
            <div class="fw-heading"><h2 id="fw-active-title" class="h6 mb-0" data-fw-active>{{ __('finance_workspace.copy_title') }}</h2><p class="small text-body-secondary mb-0" data-fw-scope></p></div>
            <div class="fw-tools">
                <span class="fw-state" role="status" aria-live="polite" data-fw-state></span>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-fw-export disabled><i class="ti tabler-table" aria-hidden="true"></i> {{ __('finance_workspace.export') }}</button>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-fw-fullscreen aria-pressed="false">{{ __('finance_workspace.fullscreen') }}</button>
            </div>
        </div>
        <div class="fw-alert" role="alert" data-fw-alert hidden></div>
        <div class="fw-grid" data-fw-grid></div>
    </section>
</div>
<script type="application/json" id="finance-workspace-config">@json($clientConfig)</script>
