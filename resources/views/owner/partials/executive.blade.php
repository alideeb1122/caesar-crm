<section class="department-section" aria-labelledby="departments-title">
    <div class="section-heading"><h2 id="departments-title">{{ __('owner_preview.departments') }}</h2><p>{{ __('owner_ui.sources_hint') }}</p></div>
    <div class="operation-grid">
        @foreach (config('owner_workspace.operations') as $department)
            <a class="operation-tile" href="{{ $workspaceUrls[$department] }}">
                <span class="operation-top"><span class="department-icon"><x-owner-icon :name="$department" /></span><x-owner-icon name="arrow" class="tile-arrow" /></span>
                <h3>{{ __('owner_preview.'.$department) }}</h3>
                <span class="operation-count">{{ $state === 'loading' ? __('owner_preview.loading') : ($state === 'failure' ? __('owner_preview.failure_title') : __('owner_ui.unavailable')) }}</span>
                <span class="operation-label">{{ __('owner_ui.operations') }}</span>
                <span class="operation-link">{{ __('owner_ui.open') }}</span>
            </a>
        @endforeach
    </div>
</section>
<section class="quick-access" aria-labelledby="quick-title">
    <h2 id="quick-title">{{ __('owner_ui.shortcuts') }}</h2>
    <div class="quick-links">
        @foreach(['employees', 'reports', 'assignments'] as $shortcut)
            <a href="{{ $workspaceUrls[$shortcut] }}"><x-owner-icon :name="$shortcut" /><span>{{ __('owner_preview.'.$shortcut) }}</span><x-owner-icon name="arrow" class="tile-arrow" /></a>
        @endforeach
    </div>
</section>
<details class="follow-up-details">
    <summary>{{ __('owner_ui.details') }}</summary>
    <section class="panel summary" aria-labelledby="summary-title">
        <div class="panel-heading"><h2 id="summary-title">{{ __('owner_preview.company_activity') }}</h2><span>{{ __('owner_preview.trend') }}</span></div>
        @include('owner.partials.state', ['emptyTitle' => 'company_empty', 'emptyHint' => 'company_hint'])
    </section>
    <p class="connection-note">{{ __('owner_preview.department_hint') }}</p>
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
</details>
