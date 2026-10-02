<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('owner_preview.title') }} | Caesar CRM</title>
    <link rel="stylesheet" href="{{ asset('css/owner-preview.css') }}">
    <script src="{{ asset('js/owner-navigation.js') }}" defer></script>
</head>
<body>
    @php($overviewUrl = route('preview.owner', ['lang' => $locale, 'state' => $state]))
    <a class="skip" href="#content">{{ __('owner_preview.skip') }}</a>
    <header class="topbar">
        <div class="brand">{{ __('owner_preview.brand') }} <span dir="ltr">CRM</span></div>
        <div class="header-tools">
            <span class="preview-label">{{ __('owner_preview.preview') }}</span>
            <nav class="languages" aria-label="{{ $locale === 'ar' ? 'اللغة' : 'Language' }}">
                <a href="{{ route('preview.owner', ['lang' => 'ar', 'state' => $state]) }}" lang="ar" @if($locale === 'ar') aria-current="page" @endif>العربية</a>
                <a href="{{ route('preview.owner', ['lang' => 'en', 'state' => $state]) }}" lang="en" @if($locale === 'en') aria-current="page" @endif>English</a>
            </nav>
        </div>
    </header>
    <details class="mobile-navigation">
        <summary><span class="burger" aria-hidden="true"></span>{{ __('owner_preview.menu') }}<span class="mobile-current">{{ __('owner_preview.overview') }}</span></summary>
        <div class="mobile-navigation-panel">
            @include('owner.partials.navigation')
            <p class="sidebar-note">{{ __('owner_preview.not_available') }}</p>
        </div>
    </details>
    <div class="shell">
        <aside class="sidebar">
            <p class="workspace">{{ __('owner_preview.workspace') }}</p>
            <p class="owner-role">{{ __('owner_preview.role') }}</p>
            <div class="desktop-navigation">@include('owner.partials.navigation')</div>
            <p class="sidebar-note">{{ __('owner_preview.not_available') }}</p>
        </aside>
        <main id="content" tabindex="-1">
            <div class="notice" role="note">{{ __('owner_preview.notice') }}</div>
            <nav class="state-tools" aria-label="{{ __('owner_preview.states') }}">
                <span>{{ __('owner_preview.states') }}</span>
                <div class="state-links">
                    @foreach (['empty', 'loading', 'failure', 'denied'] as $example)
                        <a href="{{ route('preview.owner', ['lang' => $locale, 'state' => $example]) }}" @if($state === $example) aria-current="page" @endif>{{ __('owner_preview.'.$example) }}</a>
                    @endforeach
                </div>
            </nav>
            <p class="state-note">{{ __('owner_preview.state_note') }}</p>
            <div class="page-heading">
                <div><h1>{{ __('owner_preview.executive') }}</h1><p>{{ __('owner_preview.intro') }}</p></div>
                <div class="period"><span>{{ __('owner_preview.period') }}</span><strong>{{ __('owner_preview.today') }}</strong><small>{{ __('owner_preview.comparison') }}</small></div>
            </div>
            @if ($state === 'denied')
                <section class="panel denied" aria-labelledby="denied-title">
                    <h2 id="denied-title">{{ __('owner_preview.denied_title') }}</h2>
                    <p>{{ __('owner_preview.denied_hint') }}</p>
                </section>
            @else
                <section class="panel summary" aria-labelledby="summary-title">
                    <div class="panel-heading"><h2 id="summary-title">{{ __('owner_preview.company_activity') }}</h2><span>{{ __('owner_preview.trend') }}</span></div>
                    @include('owner.partials.state', ['emptyTitle' => 'company_empty', 'emptyHint' => 'company_hint'])
                </section>
                <section class="department-section" aria-labelledby="departments-title">
                    <div class="section-heading"><h2 id="departments-title">{{ __('owner_preview.departments') }}</h2><p>{{ __('owner_preview.department_hint') }}</p></div>
                    <div class="department-grid">
                        @foreach (['visa', 'reservations', 'transport', 'hr'] as $department)
                            <article class="panel department">
                                <div class="panel-heading"><h3>{{ __('owner_preview.'.$department) }}</h3><span class="status">{{ __('owner_preview.not_connected') }}</span></div>
                                <p class="department-hint">{{ __('owner_preview.'.$department.'_hint') }}</p>
                                @if ($department !== 'hr')
                                    <div class="finance-labels"><span>{{ __('owner_preview.sale') }}</span><span>{{ __('owner_preview.cost') }}</span><span>{{ __('owner_preview.result') }}</span></div>
                                @endif
                                @include('owner.partials.state', ['emptyTitle' => $department === 'hr' ? 'hr_empty' : 'finance_empty', 'emptyHint' => null])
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
                    </section>
                    <section class="panel" aria-labelledby="reports-title">
                        <div class="panel-heading"><h2 id="reports-title">{{ __('owner_preview.ready_reports') }}</h2></div>
                        @include('owner.partials.state', ['emptyTitle' => 'reports_empty', 'emptyHint' => 'reports_hint'])
                    </section>
                </div>
            @endif
            <footer>{{ __('owner_preview.footer') }}</footer>
        </main>
    </div>
</body>
</html>
