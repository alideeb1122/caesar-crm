@foreach(['assets/icons.css', 'style.css', 'owner.css', 'refinements.css', 'owner-agreed.css', 'owner-clean.css'] as $sheet)
    <link rel="stylesheet" href="{{ asset('ui-reference/'.$sheet).'?v='.substr(hash_file('sha256', public_path('ui-reference/'.$sheet)), 0, 12) }}">
@endforeach
<link rel="stylesheet" href="{{ asset('css/caesar-runtime.css').'?v='.substr(hash_file('sha256', public_path('css/caesar-runtime.css')), 0, 12) }}">
