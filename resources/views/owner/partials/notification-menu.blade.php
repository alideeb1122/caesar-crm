<div class="owner-notification-control" data-owner-notification-menu
    data-menu-url="{{ route('owner.notifications.menu', ['lang' => $locale]) }}"
    data-read-all-url="{{ route('owner.notifications.read-all', ['lang' => $locale]) }}"
    data-menu-loading="{{ __('owner_notification_menu.loading') }}" data-menu-empty="{{ __('owner_notification_menu.empty') }}"
    data-menu-unavailable="{{ __('owner_notification_menu.unavailable') }}" data-menu-read-failed="{{ __('owner_notification_menu.read_failed') }}"
    data-menu-read-done="{{ __('owner_notification_menu.read_done') }}" data-menu-unread="{{ __('owner_notification_menu.unread') }}">
    <a class="btn btn-icon btn-text-secondary rounded-pill calendar-notification-bell position-relative" href="{{ route('owner.notifications.index', ['lang' => $locale]) }}"
        aria-label="{{ __('notifications.bell') }}" title="{{ __('owner_preview.notifications') }}"
        @if($current === 'notifications') aria-current="page" @endif
        data-calendar-unread-url="{{ route('owner.notifications.summary', ['lang' => $locale]) }}"
        data-calendar-unread-label="{{ __('calendar_inbox.unread_help', ['count' => ':count']) }}"
        data-calendar-unread-error="{{ __('calendar_inbox.unread_unavailable') }}" data-owner-menu-toggle>
        <i class="ti tabler-bell" aria-hidden="true"></i><span class="badge bg-danger" data-calendar-unread hidden></span>
    </a>
    <section class="owner-notification-panel" id="owner-notifications-panel" aria-labelledby="owner-notifications-title" hidden data-owner-menu-panel>
        <header class="owner-notification-heading"><h2 id="owner-notifications-title">{{ __('owner_notification_menu.title') }}</h2>
            <button type="button" class="btn btn-icon btn-text-secondary" aria-label="{{ __('owner_notification_menu.read_all') }}" title="{{ __('owner_notification_menu.read_all') }}" data-owner-read-all disabled><i class="ti tabler-circle-check" aria-hidden="true"></i></button>
        </header>
        <p class="owner-notification-status" role="status" data-owner-menu-status></p>
        <div class="owner-notification-items" data-owner-menu-items></div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-owner-menu-retry hidden>{{ __('owner_notification_menu.retry') }}</button>
        <footer><a class="btn btn-primary w-100" href="{{ route('owner.notifications.index', ['lang' => $locale]) }}">{{ __('owner_notification_menu.view_all') }}</a><small>{{ __('owner_notification_menu.calendar_only') }}</small></footer>
    </section>
</div>
