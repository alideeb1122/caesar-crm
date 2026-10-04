<nav aria-label="{{ __('owner_preview.navigation') }}">
    <a class="nav-item {{ $current === 'overview' ? 'selected' : '' }}" href="{{ $overviewUrl }}" title="{{ __('owner_preview.overview') }}" @if($current === 'overview') aria-current="page" @endif><x-owner-icon name="overview" /><span class="nav-label">{{ __('owner_preview.overview') }}</span></a>
    @if(isset($sessionsUrl))
        <a class="nav-item {{ $current === 'sessions' ? 'selected' : '' }}" href="{{ $sessionsUrl }}" title="{{ __('owner.sessions') }}" @if($current === 'sessions') aria-current="page" @endif><x-owner-icon name="sessions" /><span class="nav-label">{{ __('owner.sessions') }}</span></a>
    @endif
    @if(isset($departmentsUrl))
        <a class="nav-item {{ $current === 'departments' ? 'selected' : '' }}" href="{{ $departmentsUrl }}" title="{{ __('owner_departments.title') }}" @if($current === 'departments') aria-current="page" @endif><x-owner-icon name="departments" /><span class="nav-label">{{ __('owner_departments.title') }}</span></a>
    @endif
    @foreach (config('owner_workspace') as $group => $pages)
        <p class="nav-heading">{{ __('owner_preview.'.$group) }}</p>
        @foreach ($pages as $pageKey)
            <a class="nav-item {{ $current === $pageKey ? 'selected' : '' }}" href="{{ $workspaceUrls[$pageKey] }}" title="{{ __('owner_preview.'.$pageKey) }}" @if($current === $pageKey) aria-current="page" @endif><x-owner-icon :name="$pageKey" /><span class="nav-label">{{ __('owner_preview.'.$pageKey) }}</span></a>
        @endforeach
    @endforeach
</nav>
