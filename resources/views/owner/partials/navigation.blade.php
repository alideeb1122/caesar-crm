<nav aria-label="{{ __('owner_preview.navigation') }}">
    <a class="nav-item selected" href="{{ route('preview.owner', ['lang' => $locale, 'state' => $state]) }}" aria-current="page">{{ __('owner_preview.overview') }}</a>
    <p class="nav-heading">{{ __('owner_preview.operations') }}</p>
    @foreach (['visa', 'reservations', 'transport', 'hr'] as $item)
        <span class="nav-item unavailable" aria-disabled="true">{{ __('owner_preview.'.$item) }}<small>{{ __('owner_preview.not_connected') }}</small></span>
    @endforeach
    <p class="nav-heading">{{ __('owner_preview.management') }}</p>
    @foreach (['reports', 'employees', 'announcements', 'assignments', 'files', 'audit', 'conversations', 'notifications', 'settings'] as $item)
        <span class="nav-item unavailable" aria-disabled="true">{{ __('owner_preview.'.$item) }}</span>
    @endforeach
</nav>
