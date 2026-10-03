<a class="header-link notification-bell" href="{{ $workspaceUrls['notifications'] }}"
   aria-label="{{ isset($unreadNotifications) ? ($unreadNotifications > 0 ? __('owner_ui.notification_unread') : __('owner_ui.notification_none')) : __('owner_ui.notification_unavailable') }}"
   title="{{ __('owner_preview.notifications') }}">
    <x-owner-icon name="notifications" />
    @if(isset($unreadNotifications) && $unreadNotifications > 0)
        <span class="notification-dot" aria-hidden="true"></span>
    @endif
</a>
<nav class="languages" aria-label="{{ __('login.language') }}">
    <a href="{{ $languageUrl }}" lang="{{ $locale === 'ar' ? 'en' : 'ar' }}"><x-owner-icon name="language" /><span>{{ $locale === 'ar' ? 'English' : 'العربية' }}</span></a>
</nav>
