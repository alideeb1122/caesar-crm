{{-- FIN-V5-29: the workspace sheet, then the built editor bundle when it is installed. --}}
<link rel="stylesheet" href="{{ asset('css/finance-workspace.css').'?v='.substr(hash_file('sha256', public_path('css/finance-workspace.css')), 0, 12) }}">
@if($assets !== null)
    <link rel="stylesheet" href="{{ $assets['style'] }}">
    <script defer src="{{ $assets['script'] }}"></script>
@endif
