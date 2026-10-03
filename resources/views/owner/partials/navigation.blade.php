<nav aria-label="{{ __('owner_preview.navigation') }}">
    <a class="nav-item {{ $current === 'overview' ? 'selected' : '' }}" href="{{ $overviewUrl }}" @if($current === 'overview') aria-current="page" @endif>{{ __('owner_preview.overview') }}</a>
    @if(isset($sessionsUrl))
        <a class="nav-item {{ $current === 'sessions' ? 'selected' : '' }}" href="{{ $sessionsUrl }}" @if($current === 'sessions') aria-current="page" @endif>{{ __('owner.sessions') }}</a>
    @endif
    @foreach (config('owner_workspace') as $group => $pages)
        <p class="nav-heading">{{ __('owner_preview.'.$group) }}</p>
        @foreach ($pages as $pageKey)
            <a class="nav-item {{ $current === $pageKey ? 'selected' : '' }}" href="{{ $workspaceUrls[$pageKey] }}" @if($current === $pageKey) aria-current="page" @endif>{{ __('owner_preview.'.$pageKey) }}</a>
        @endforeach
    @endforeach
</nav>
