@php($ownerName = ($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar))
<div class="agreed-owner" data-tab="overview">
    <section class="owner-top">
        <div>
            <div class="eyebrow">{{ __('owner_preview.executive') }}</div>
            <h1 class="owner-greeting">{{ __(now('Asia/Damascus')->hour < 12 ? 'ui_reference.morning' : 'ui_reference.evening', ['name' => $ownerName]) }}</h1>
            <p class="owner-sub muted">{{ __('ui_reference.subtitle') }}</p>
        </div>
        <div class="period-controls"><div class="owner-seg">
            @foreach(['owner_preview.today', 'ui_reference.week', 'ui_reference.month', 'ui_reference.custom'] as $periodLabel)
                <button class="owner-seg__btn" type="button" disabled aria-pressed="{{ $loop->first ? 'true' : 'false' }}" title="{{ __('ui_reference.pending') }}">{{ __($periodLabel) }}</button>
            @endforeach
        </div></div>
    </section>
    <div class="scenario-note"><x-reference-icon name="plug" />{{ __('ui_reference.source_note') }}</div>
    <div class="agreed-metrics">
        @foreach(['company_activity' => 'chart-line', 'visa' => 'passport', 'reservations' => 'plane', 'transport' => 'bus'] as $metric => $icon)
            <section class="card agreed-metric">
                <span class="metric-label"><x-reference-icon :name="$icon" />{{ __('owner_preview.'.$metric) }}</span>
                <x-reference-value />
                <span class="metric-foot">{{ __('ui_reference.pending') }}</span>
            </section>
        @endforeach
    </div>
    <div class="mobile-owner-tabs" role="group" aria-label="{{ __('ui_reference.summary_sections') }}">
        @foreach(['overview' => 'owner_preview.overview', 'departments' => 'owner_departments.list', 'followup' => 'ui_reference.followup'] as $tab => $label)
            <button type="button" data-owner-tab="{{ $tab }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ __($label) }}</button>
        @endforeach
    </div>
    <div class="owner-pane pane-overview">
        <div class="agreed-visuals">
            <section class="card company-chart">
                <header class="section-heading"><div><h3>{{ __('ui_reference.trend') }}</h3><p class="muted">{{ __('ui_reference.trend_help') }}</p></div></header>
                <div class="movement-chart reference-chart">
                    <svg viewBox="0 0 650 215" aria-hidden="true" dir="ltr">
                        @foreach([25, 75, 125, 175] as $y)<line x1="30" x2="620" y1="{{ $y }}" y2="{{ $y }}" class="chart-grid" />@endforeach
                    </svg>
                    @include('owner.partials.reference-empty')
                </div>
                <div class="chart-legend"><span>{{ __('ui_reference.unavailable') }}</span><span>{{ __('ui_reference.pending') }}</span></div>
            </section>
            <section class="card popular-visas"><header class="section-heading"><div><h3>{{ __('ui_reference.popular') }}</h3><p class="muted">{{ __('ui_reference.popular_help') }}</p></div></header>@include('owner.partials.reference-empty')</section>
        </div>
    </div>
    <div class="owner-pane pane-departments">
        <header class="departments-heading"><div><h2>{{ __('owner_preview.departments') }}</h2><p class="muted">{{ __('ui_reference.financial_help') }}</p></div></header>
        <div class="agreed-departments">
            @foreach(['visa' => ['passport', 'ui_reference.visa_department'], 'reservations' => ['plane', 'ui_reference.bookings_ground']] as $module => [$icon, $title])
                <section class="card dept-card">
                    <header><span class="section-icon"><x-reference-icon :name="$icon" /></span><div><h3>{{ __($title) }}</h3><span class="muted">{{ __('ui_reference.pending') }}</span></div><a class="icon-button" href="{{ $workspaceUrls[$module] }}" aria-label="{{ __('owner_preview.'.$module) }}"><x-reference-icon name="arrow-left" /></a></header>
                    <div class="department-finance">
                        @foreach(['sale', 'cost', 'result'] as $figure)<div class="financial-number"><span>{{ __('owner_preview.'.$figure) }}</span><x-reference-value /></div>@endforeach
                    </div>
                    <details class="department-more"><summary>{{ __('ui_reference.department_details') }}<x-reference-icon name="angle-down" /></summary><div class="detail-content">@include('owner.partials.reference-empty')</div></details>
                </section>
            @endforeach
        </div>
        <section class="card attendance-summary">
            <header class="section-heading"><div><h3><x-reference-icon name="user-clock" />{{ __('owner_preview.hr') }}</h3><p class="muted">{{ __('ui_reference.pending') }}</p></div><a class="button" href="{{ $workspaceUrls['hr'] }}">{{ __('ui_reference.department_details') }}</a></header>
            <div class="hr-strip">@foreach(['present', 'missing', 'open_sessions', 'hr_review'] as $figure)<div><x-reference-value /><span>{{ __('ui_reference.'.$figure) }}</span></div>@endforeach</div>
            <details class="department-more attendance-more"><summary>{{ __('ui_reference.hours') }}<x-reference-icon name="angle-down" /></summary><div class="detail-content">@include('owner.partials.reference-empty')</div></details>
        </section>
    </div>
    <div class="owner-pane pane-followup">
        <section class="card followup-card">
            <header class="section-heading"><div><h3>{{ __('ui_reference.executive_followup') }}</h3><p class="muted">{{ __('ui_reference.followup_help') }}</p></div></header>
            <div class="critical-row"><a class="critical-link" href="{{ $workspaceUrls['reports'] }}"><x-reference-icon name="envelope-open-text" /><span>{{ __('ui_reference.finance_delivery') }}</span><x-reference-value /><x-reference-icon name="angle-left" /></a><a class="critical-link" href="{{ $workspaceUrls['hr'] }}"><x-reference-icon name="user-clock" /><span>{{ __('ui_reference.hr_review') }}</span><x-reference-value /></a></div>
            <div class="followup-columns"><section><h4>{{ __('ui_reference.activity') }}</h4>@include('owner.partials.reference-empty')</section><section><h4>{{ __('ui_reference.reports_export') }}</h4><a class="activity-link" href="{{ $workspaceUrls['reports'] }}"><x-reference-icon name="file-excel" />{{ __('owner_preview.reports') }}</a><a class="activity-link" href="{{ $workspaceUrls['audit'] }}"><x-reference-icon name="history" />{{ __('owner_preview.audit') }}</a><p class="fine-note">{{ __('ui_reference.pending') }}</p></section></div>
        </section>
        <section class="owner-admin-access"><h3>{{ __('ui_reference.administration') }}</h3><div>
            <a class="admin-link" href="{{ $departmentsUrl }}"><x-reference-icon name="sitemap" />{{ __('owner_departments.list') }}</a>
            @foreach(['employees' => 'users', 'assignments' => 'tasks', 'announcements' => 'bullhorn', 'files' => 'folder-open', 'conversations' => 'comments', 'settings' => 'cog'] as $module => $icon)<a class="admin-link" href="{{ $workspaceUrls[$module] }}"><x-reference-icon :name="$icon" />{{ __('owner_preview.'.$module) }}</a>@endforeach
            <a class="admin-link" href="{{ $sessionsUrl }}"><x-reference-icon name="laptop" />{{ __('owner.sessions') }}</a>
        </div></section>
    </div>
</div>
