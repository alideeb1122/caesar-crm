@props(['name'])
@php
    $paths = [
        'overview' => 'M3 10 12 3l9 7M5 9v12h14V9M9 21v-8h6v8',
        'sessions' => 'M3 4h18v12H3zM8 21h8M12 16v5',
        'visa' => 'M6 3h13v18H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2ZM8 3v18M11 8h5M11 12h5M11 16h3',
        'reservations' => 'M12 3v7l9 5v2l-9-2v5l3 2H9l3-2v-5l-9 2v-2l9-5V3Z',
        'transport' => 'M5 17h14V6a3 3 0 0 0-3-3H8a3 3 0 0 0-3 3v11ZM5 10h14M8 14h1M15 14h1M7 17v4M17 17v4',
        'hr' => 'M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM3 21v-2a6 6 0 0 1 10-4M17 13a4 4 0 1 0 0 8 4 4 0 0 0 0-8ZM17 15v2l1 1',
        'reports' => 'M4 3v18h17M8 16v-5M13 16V7M18 16V4',
        'employees' => 'M3 5h18v15H3zM8 12a2 2 0 1 0 0-4 2 2 0 0 0 0 4ZM5 17a3 3 0 0 1 6 0M14 10h4M14 14h4',
        'announcements' => 'M3 10v4h4l11 5V5L7 10H3ZM7 14l2 7h3M21 9v6',
        'assignments' => 'M9 4H5v17h14V4h-4M9 3h6v4H9zM8 13l2 2 5-5',
        'files' => 'M3 7h7l2 2h9v11H3V7ZM3 7V4h7l2 3',
        'audit' => 'M8 3h8l4 4v14H4V3h4ZM15 3v5h5M8 12h8M8 16h6',
        'conversations' => 'M3 4h18v13H9l-6 4V4ZM7 9h10M7 13h6',
        'notifications' => 'M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9ZM10 21h4',
        'mail' => 'M3 5h18v14H3zM3 5l9 7 9-7',
        'settings' => 'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8ZM12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M5 19l2-2M17 7l2-2',
        'language' => 'M3 5h12M9 3v2M5 5c0 6 5 10 10 11M13 5c0 6-5 10-10 11M14 21l4-10 4 10M16 17h4',
        'logout' => 'M9 3H3v18h6M9 12h12M17 8l4 4-4 4',
        'arrow' => 'M5 12h14M14 7l5 5-5 5',
        'menu' => 'M4 6h16M4 12h16M4 18h16',
        'departments' => 'M9 3h6v5H9zM3 16h6v5H3zM15 16h6v5h-6zM12 8v4M6 16v-4h12v4',
        'add' => 'M12 5v14M5 12h14',
        'save' => 'M4 3h13l3 3v15H4V3ZM8 3v6h8V3M8 21v-7h8v7',
        'success' => 'M20 11a8 8 0 1 1-5-7M8 11l4 4L21 5',
        'error' => 'M12 3 2 21h20L12 3ZM12 9v5M12 17h.01',
        'pending' => 'M9 5v14M15 5v14',
    ];
@endphp
<svg {{ $attributes->class(['owner-icon']) }} width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="{{ $paths[$name] ?? $paths['overview'] }}"/></svg>
