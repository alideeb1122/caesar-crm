@php
    $menuScope = $menuScope ?? 'owner';
    $menuCopy = $menuScope === 'staff' ? 'staff_notification_menu' : 'owner_notification_menu';
@endphp
<div class="owner-notification-control" data-owner-notification-menu
    @if($menuScope === 'staff') data-menu-scope="staff" data-state-unread="{{ __('owner_notification_menu.unread') }}" data-state-read="{{ __('staff_notification_menu.read') }}" data-state-attention="{{ __('staff_notification_menu.attention') }}" data-state-reminder="{{ __('staff_notification_menu.reminder') }}" data-state-done="{{ __('staff_notification_menu.done') }}" @endif
    data-menu-url="{{ route($menuScope.'.notifications.menu', ['lang' => $locale]) }}"
    data-read-all-url="{{ route($menuScope.'.notifications.read-all', ['lang' => $locale]) }}"
    data-menu-loading="{{ __('owner_notification_menu.loading') }}" data-menu-empty="{{ __($menuCopy.'.empty') }}"
    data-menu-unavailable="{{ __('owner_notification_menu.unavailable') }}" data-menu-read-failed="{{ __('owner_notification_menu.read_failed') }}"
    data-menu-read-done="{{ __($menuCopy.'.read_done') }}" data-menu-unread="{{ __('owner_notification_menu.unread') }}"
    data-menu-marking="{{ __('owner_notification_menu.marking') }}" data-menu-quick-failed="{{ __('owner_notification_menu.quick_failed') }}">
    {{-- Reading happens only on this explicit POST; opening the bell or the center never marks anything. --}}
    <button type="button" class="btn btn-text-secondary rounded-pill owner-notification-quick-read" aria-label="{{ __($menuCopy.'.read_all') }}" title="{{ __($menuCopy.'.read_all') }}"
        aria-describedby="{{ $menuScope }}-notifications-quick-status" data-owner-quick-read-all>
        <i class="ti tabler-circle-check" aria-hidden="true"></i><span class="d-none d-xl-inline">{{ __($menuCopy.'.read_all') }}</span>
    </button>
    <p class="owner-notification-quick-status" id="{{ $menuScope }}-notifications-quick-status" role="status" data-owner-quick-status></p>
    <a class="btn btn-icon btn-text-secondary rounded-pill calendar-notification-bell position-relative" href="{{ route($menuScope.'.notifications.index', ['lang' => $locale]) }}"
        aria-label="{{ __('notifications.bell') }}" title="{{ __('owner_preview.notifications') }}"
        @if(($current ?? null) === 'notifications' || ($menuScope === 'staff' && request()->routeIs('staff.notifications.*'))) aria-current="page" @endif
        data-calendar-unread-url="{{ route($menuScope.'.notifications.summary', ['lang' => $locale]) }}"
        data-calendar-unread-label="{{ __($menuScope === 'staff' ? 'notifications.unread_help' : 'calendar_inbox.unread_help', ['count' => ':count']) }}"
        data-calendar-unread-error="{{ __($menuScope === 'staff' ? 'notifications.unread_unavailable' : 'calendar_inbox.unread_unavailable') }}" data-owner-menu-toggle>
        <i class="ti tabler-bell" aria-hidden="true"></i><span class="badge bg-danger" data-calendar-unread hidden></span>
    </a>
    <section class="owner-notification-panel" id="{{ $menuScope }}-notifications-panel" aria-labelledby="{{ $menuScope }}-notifications-title" hidden data-owner-menu-panel>
        <header class="owner-notification-heading"><h2 id="{{ $menuScope }}-notifications-title">{{ __('owner_notification_menu.title') }}</h2>
            <button type="button" class="btn btn-icon btn-text-secondary" aria-label="{{ __($menuCopy.'.read_all') }}" title="{{ __($menuCopy.'.read_all') }}" data-owner-read-all disabled><i class="ti tabler-circle-check" aria-hidden="true"></i></button>
        </header>
        <p class="owner-notification-status" role="status" data-owner-menu-status></p>
        <div class="owner-notification-items" data-owner-menu-items></div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-owner-menu-retry hidden>{{ __('owner_notification_menu.retry') }}</button>
        <footer><a class="btn btn-primary w-100" href="{{ route($menuScope.'.notifications.index', ['lang' => $locale]) }}">{{ __('owner_notification_menu.view_all') }}</a><small>{{ __($menuScope === 'staff' ? 'staff_notification_menu.action_help' : 'owner_notification_menu.calendar_only') }}</small></footer>
    </section>
</div>
