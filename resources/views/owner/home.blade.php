@extends('owner.layout')
@section('content')
<div class="page-heading"><div>
    <h1>{{ __('owner_preview.executive') }}</h1>
    <p>{{ $locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en }} <span dir="ltr">{{ $owner->account_code }}</span></p>
</div></div>
<section class="panel summary" aria-labelledby="summary-title">
    <div class="panel-heading"><h2 id="summary-title">{{ __('owner_preview.company_activity') }}</h2></div>
    <div class="state"><p>{{ __('owner.no_data') }}</p></div>
</section>
<section class="department-section" aria-labelledby="departments-title">
    <div class="section-heading"><h2 id="departments-title">{{ __('owner_preview.departments') }}</h2><p>{{ __('owner.not_connected') }}</p></div>
    <div class="department-grid">
        @foreach(['visa', 'reservations', 'transport', 'hr'] as $department)
            <article class="panel department">
                <div class="panel-heading"><h3>{{ __('owner_preview.'.$department) }}</h3><span class="status">{{ __('owner_preview.not_connected') }}</span></div>
                <p class="department-hint">{{ __('owner_preview.'.$department.'_hint') }}</p>
            </article>
        @endforeach
    </div>
</section>
<section class="panel alerts" aria-labelledby="alerts-title">
    <div class="panel-heading"><h2 id="alerts-title">{{ __('owner_preview.alerts') }}</h2></div>
    <div class="state"><p>{{ __('owner.no_alerts') }}</p></div>
</section>
@endsection
