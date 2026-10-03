<section class="panel summary" aria-labelledby="summary-title">
    <div class="panel-heading"><h2 id="summary-title">{{ __('owner_preview.company_activity') }}</h2><span>{{ __('owner_preview.trend') }}</span></div>
    @include('owner.partials.state', ['emptyTitle' => 'company_empty', 'emptyHint' => 'company_hint'])
</section>
<section class="department-section" aria-labelledby="departments-title">
    <div class="section-heading"><h2 id="departments-title">{{ __('owner_preview.departments') }}</h2><p>{{ __('owner_preview.department_hint') }}</p></div>
    <div class="department-grid">
        @foreach (config('owner_workspace.operations') as $department)
            <article class="panel department">
                <div class="panel-heading"><h3>{{ __('owner_preview.'.$department) }}</h3><span class="status">{{ __('owner_preview.not_connected') }}</span></div>
                <p class="department-hint">{{ __('owner_preview.'.$department.'_hint') }}</p>
                @if ($department !== 'hr')
                    <div class="finance-labels"><span>{{ __('owner_preview.sale') }}</span><span>{{ __('owner_preview.cost') }}</span><span>{{ __('owner_preview.result') }}</span></div>
                @endif
                @include('owner.partials.state', ['emptyTitle' => $department === 'hr' ? 'hr_empty' : 'finance_empty', 'emptyHint' => null])
                <a class="section-link" href="{{ $workspaceUrls[$department] }}">{{ __('owner_workspace.open_section') }}: {{ __('owner_preview.'.$department) }}</a>
            </article>
        @endforeach
    </div>
</section>
<section class="panel alerts" aria-labelledby="alerts-title">
    <div class="panel-heading"><h2 id="alerts-title">{{ __('owner_preview.alerts') }}</h2></div>
    @include('owner.partials.state', ['emptyTitle' => 'alerts_empty', 'emptyHint' => 'alerts_hint'])
</section>
<div class="detail-grid">
    <section class="panel" aria-labelledby="activity-title">
        <div class="panel-heading"><h2 id="activity-title">{{ __('owner_preview.activity') }}</h2></div>
        @include('owner.partials.state', ['emptyTitle' => 'activity_empty', 'emptyHint' => 'activity_hint'])
        <a class="section-link" href="{{ $workspaceUrls['audit'] }}">{{ __('owner_preview.audit') }}</a>
    </section>
    <section class="panel" aria-labelledby="reports-title">
        <div class="panel-heading"><h2 id="reports-title">{{ __('owner_preview.ready_reports') }}</h2></div>
        @include('owner.partials.state', ['emptyTitle' => 'reports_empty', 'emptyHint' => 'reports_hint'])
        <a class="section-link" href="{{ $workspaceUrls['reports'] }}">{{ __('owner_preview.reports') }}</a>
    </section>
</div>
