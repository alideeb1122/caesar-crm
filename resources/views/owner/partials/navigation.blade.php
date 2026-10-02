<nav aria-label="{{ __('owner_preview.navigation') }}">
    <a class="nav-item {{ request()->routeIs('owner.sessions') ? '' : 'selected' }}" href="{{ $overviewUrl }}" @unless(request()->routeIs('owner.sessions')) aria-current="page" @endunless>{{ __('owner_preview.overview') }}</a>
    @if(isset($sessionsUrl))
        <a class="nav-item {{ request()->routeIs('owner.sessions') ? 'selected' : '' }}" href="{{ $sessionsUrl }}" @if(request()->routeIs('owner.sessions')) aria-current="page" @endif>{{ __('owner.sessions') }}</a>
    @endif
    <p class="nav-heading">{{ __('owner_preview.operations') }}</p>
    @foreach (['visa', 'reservations', 'transport', 'hr'] as $item)
        <span class="nav-item unavailable" aria-disabled="true">{{ __('owner_preview.'.$item) }}<small>{{ __('owner_preview.not_connected') }}</small></span>
    @endforeach
    <p class="nav-heading">{{ __('owner_preview.management') }}</p>
    @foreach (['reports', 'employees', 'announcements', 'assignments', 'files', 'audit', 'conversations', 'notifications', 'settings'] as $item)
        <span class="nav-item unavailable" aria-disabled="true">{{ __('owner_preview.'.$item) }}</span>
    @endforeach
</nav>
