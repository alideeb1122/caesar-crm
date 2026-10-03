@php
    $welcomeName = isset($owner)
        ? (($locale === 'ar' ? $owner->display_name_ar : $owner->display_name_en) ?: ($locale === 'ar' ? $owner->display_name_en : $owner->display_name_ar))
        : __('owner_ui.account');
@endphp
<div class="page-heading welcome-heading">
    <div>
        <p class="eyebrow">{{ __('owner_preview.executive') }}</p>
        <h1>{{ __('owner_ui.welcome', ['name' => $welcomeName]) }}</h1>
        @isset($owner->account_code)<p><span dir="ltr">{{ $owner->account_code }}</span></p>@endisset
        <p>{{ __('owner_ui.welcome_hint') }}</p>
    </div>
    @include('owner.partials.period')
</div>
