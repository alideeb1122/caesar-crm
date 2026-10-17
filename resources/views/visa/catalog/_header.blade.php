{{-- The shared shell has no stylesheet seam, so the hashed catalog sheet is linked from the catalog content only. --}}
<link rel="stylesheet" href="{{ asset('css/visa-catalog.css').'?v='.substr(hash_file('sha256', public_path('css/visa-catalog.css')), 0, 12) }}">
<div class="page-heading"><div><h1>{{ $heading }}</h1><p>{{ $help }}</p></div></div>
{{-- Plain links, so the four sections work without Bootstrap JS; the current one is marked with aria-current. --}}
<nav class="visa-catalog-tabs" aria-label="{{ __('visa_catalog.sections') }}">
    <ul class="nav nav-pills flex-wrap gap-2 mb-6">
        @foreach(['country' => 'plane', 'supplier' => 'users', 'type' => 'e-passport', 'service' => 'list-check'] as $tab => $icon)
            <li class="nav-item"><a class="nav-link {{ $tab === $kind ? 'active' : '' }}" href="{{ route('staff.visa-catalog.index', ['kind' => $tab, 'lang' => $locale]) }}" @if($tab === $kind) aria-current="page" @endif><i class="ti tabler-{{ $icon }}" aria-hidden="true"></i>{{ __('visa_catalog.kinds.'.$tab) }}</a></li>
        @endforeach
    </ul>
</nav>
