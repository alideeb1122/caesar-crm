{{-- Static page for a read that failed (usually the database): it needs no user, shell or query and shows no detail. --}}
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $direction }}" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('reservation_report.unavailable_title') }} | {{ __('caesar_ui.brand') }}</title>
    @foreach(['ui/vuexy/core.css', 'ui/vuexy/icons.css', 'css/vuexy-workspace.css', 'css/workspace-icons.css', 'css/motion-scenes.css'] as $sheet)
        <link rel="stylesheet" href="{{ asset($sheet).'?v='.substr(hash_file('sha256', public_path($sheet)), 0, 12) }}">
    @endforeach
    <script src="{{ asset('js/motion-scenes.js').'?v='.substr(hash_file('sha256', public_path('js/motion-scenes.js')), 0, 12) }}" defer></script>
</head>
<body>
<main class="container-xxl py-6">
    <section class="card" aria-labelledby="reservation-report-unavailable-title">
        <div class="card-body">
            <x-motion-scene name="503" />
            <div class="alert alert-warning" role="alert">
                <h1 id="reservation-report-unavailable-title" class="h4"><i class="ti tabler-alert-circle" aria-hidden="true"></i> {{ __('reservation_report.unavailable_title') }}</h1>
                <p class="mb-0">{{ __('reservation_report.unavailable') }}</p>
            </div>
            <a class="btn btn-primary" href="{{ $back }}">{{ __('reservation_report.go_home') }}</a>
        </div>
    </section>
</main>
</body>
</html>
