{{-- Caesar attendance layer over the purchased Vuexy shell; no new framework or icon set. --}}
<link rel="stylesheet" href="{{ asset('css/attendance.css').'?v='.substr(hash_file('sha256', public_path('css/attendance.css')), 0, 12) }}">
@if($withScript ?? false)
    <script src="{{ asset('js/attendance.js').'?v='.substr(hash_file('sha256', public_path('js/attendance.js')), 0, 12) }}" defer></script>
@endif
