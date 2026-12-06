@php
    // OWNER-OVERVIEW quick access. The Owner's final choice is still open: these are the discussed defaults, and this list
    // is the one place to change them. Each entry is [label, icon, an existing read-only Owner page].
    $quickLinks = [
        [__('owner_overview.quick.finance'), 'chart-donut', route('owner.finance-reports.index', ['lang' => $locale])],
        [__('owner_overview.quick.summaries'), 'mail', route('owner.hr.summaries.index', ['lang' => $locale])],
        [__('owner_overview.quick.complaints'), 'messages', route('owner.hr.complaints.index', ['lang' => $locale, 'status' => 'submitted'])],
    ];
@endphp
<nav class="owner-quick-access" aria-labelledby="owner-quick-access-title" data-owner-quick-access>
    <h2 id="owner-quick-access-title">{{ __('owner_ui.shortcuts') }}</h2>
    <ul class="list-unstyled">
        @foreach($quickLinks as [$label, $icon, $url])
            <li><a class="btn btn-label-primary" href="{{ $url }}"><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i>{{ $label }}</a></li>
        @endforeach
    </ul>
</nav>
