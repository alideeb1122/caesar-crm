{{-- The shared shell has no stylesheet seam, so the hashed request sheet is linked from the request content only. --}}
<link rel="stylesheet" href="{{ asset('css/visa-request.css').'?v='.substr(hash_file('sha256', public_path('css/visa-request.css')), 0, 12) }}">
<div class="page-heading"><div><h1>{{ $heading }}</h1>@isset($help)<p>{{ $help }}</p>@endisset</div></div>