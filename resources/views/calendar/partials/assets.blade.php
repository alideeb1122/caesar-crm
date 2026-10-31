{{-- Locally imported purchased Vuexy 10.12.1 calendar assets (no CDN), then the Caesar calendar layer. --}}
@foreach(['ui/vuexy/calendar/fullcalendar.css', 'ui/vuexy/calendar/app-calendar.css', 'css/calendar.css'] as $sheet)
    <link rel="stylesheet" href="{{ asset($sheet).'?v='.substr(hash_file('sha256', public_path($sheet)), 0, 12) }}">
@endforeach
@if($withCalendar ?? false)
    <script src="{{ asset('ui/vuexy/calendar/fullcalendar.js').'?v='.substr(hash_file('sha256', public_path('ui/vuexy/calendar/fullcalendar.js')), 0, 12) }}" defer></script>
@endif
<script src="{{ asset('js/calendar.js').'?v='.substr(hash_file('sha256', public_path('js/calendar.js')), 0, 12) }}" defer></script>
