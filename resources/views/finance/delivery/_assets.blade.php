{{-- The shared shell has no stylesheet seam, so the hashed sheets are linked from the content. --}}
@foreach(['css/visa-request.css', 'css/finance-delivery.css'] as $sheet)
<link rel="stylesheet" href="{{ asset($sheet).'?v='.substr(hash_file('sha256', public_path($sheet)), 0, 12) }}">
@endforeach
