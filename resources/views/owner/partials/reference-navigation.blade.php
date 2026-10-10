@php
    $referenceNavigation = [
        ['overview', 'home', $overviewUrl, __('owner_preview.overview')],
        ['visa', 'passport', $workspaceUrls['visa'], __('owner_preview.visa')],
        ['reservations', 'plane', $workspaceUrls['reservations'], __('owner_preview.reservations')],
        ['transport', 'bus', $workspaceUrls['transport'], __('owner_preview.transport')],
        ['hr', 'user-clock', $workspaceUrls['hr'], __('owner_preview.hr')],
        ['departments', 'sitemap', $departmentsUrl, __('owner_departments.title')],
        ['employees', 'users', $workspaceUrls['employees'], __('owner_accounts.title')],
        ['reports', 'file-excel', $workspaceUrls['reports'], __('owner_preview.reports')],
        ['assignments', 'tasks', $workspaceUrls['assignments'], __('owner_preview.assignments')],
        ['announcements', 'bullhorn', $workspaceUrls['announcements'], __('owner_preview.announcements')],
        ['files', 'folder-open', $workspaceUrls['files'], __('owner_preview.files')],
        ['conversations', 'comments', $workspaceUrls['conversations'], __('owner_preview.conversations')],
        ['audit', 'history', $workspaceUrls['audit'], __('owner_preview.audit')],
        ['sessions', 'laptop', $sessionsUrl, __('owner.sessions')],
        ['settings', 'cog', $workspaceUrls['settings'], __('owner_preview.settings')],
    ];
@endphp
@foreach($referenceNavigation as [$key, $icon, $url, $label])
    <a class="icon-button {{ $current === $key ? 'active' : '' }}" data-nav="{{ $key }}" href="{{ $url }}" aria-label="{{ $label }}" title="{{ $label }}" @if($current === $key) aria-current="page" @endif><x-reference-icon :name="$icon" /><span class="nav-label">{{ $label }}</span></a>
@endforeach
