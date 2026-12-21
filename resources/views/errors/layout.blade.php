@php
    // CRM-MOTION-21: every HTTP error page, after the approved Flight Atlas V5 states. It is built from the request path and
    // query alone (no database, session, account or exception detail), so it renders while those are unavailable, and
    // Laravel keeps the response status. Actions only lead to safe GET pages; nothing is submitted again.
    $status = (string) ($status ?? (isset($exception) && method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 500));
    $key = in_array($status, ['401', '403', '404', '419', '429', '500', '502', '503', '504'], true) ? $status : ((int) $status >= 500 ? '5xx' : '4xx');
    $scene = ['4xx' => '404', '5xx' => '500'][$key] ?? $key;
    // The scene's V5 layout is set here as well as by motion-scenes.js, so drawing it never moves the text.
    $layout = ['401' => 'ticket', '403' => 'ticket', '419' => 'ticket', '500' => 'split', '503' => 'split', '502' => 'skyview'][$scene] ?? '';
    $locale = request()->query('lang') === 'en' ? 'en' : 'ar';
    $other = $locale === 'ar' ? 'en' : 'ar';
    $brand = request()->is('*/argo-space', '*/argo-space/*', 'owner/argo-access', 'owner/argo-access/*', 'staff/argo', 'staff/argo/*') ? 'argo' : 'caesar';
    $area = request()->is('owner', 'owner/*') ? 'owner' : (request()->is('staff', 'staff/*') ? 'staff' : null);
    $homeRoute = $area === null ? null : $area.(request()->is($area.'/argo-space', $area.'/argo-space/*', 'owner/argo-access', 'owner/argo-access/*') ? '.argo-space' : '.home');
    $home = $homeRoute && \Illuminate\Support\Facades\Route::has($homeRoute) ? route($homeRoute, ['lang' => $locale]) : url('/').'?lang='.$locale;
    $get = request()->isMethod('GET');
    $action = match ($key) {
        '401', '419' => \Illuminate\Support\Facades\Route::has('login') ? route('login', ['lang' => $locale]) : $home,
        '429', '502', '503' => $get ? request()->fullUrl() : $home,
        default => $home,
    };
    $actionLabel = in_array($key, ['429', '502', '503'], true) && ! $get ? __('motion.home', [], $locale) : __('motion.errors.'.$key.'.action', [], $locale);
    $sheet = 'css/motion-scenes.css';
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $status }} | {{ __('motion.errors.'.$key.'.title', [], $locale) }}</title>
    <link rel="stylesheet" href="{{ asset($sheet).'?v='.substr(hash_file('sha256', public_path($sheet)), 0, 12) }}">
    <script src="{{ asset('js/motion-scenes.js').'?v='.substr(hash_file('sha256', public_path('js/motion-scenes.js')), 0, 12) }}" defer></script>
</head>
<body class="motion-page" data-motion-brand="{{ $brand }}">
<header class="motion-page-head">
    <a class="motion-page-brand" href="{{ $home }}">
        <img src="{{ asset($brand === 'argo' ? 'ui/vuexy/brand/argo.png' : 'ui/vuexy/brand/emblem.webp') }}" alt="" width="52" height="52">
        <span>{{ __('motion.brands.'.$brand, [], $locale) }}</span>
    </a>
    @if($get)
        <a class="motion-page-language" href="{{ request()->fullUrlWithQuery(['lang' => $other]) }}" lang="{{ $other }}" hreflang="{{ $other }}">{{ $other === 'en' ? 'English' : 'العربية' }}</a>
    @endif
</header>
<main id="content" @class(['motion-state', 'is-'.$layout => in_array($layout, ['split', 'skyview'], true)])>
    <div @class(['motion-scene', 'is-'.$layout => $layout !== '']) data-motion-scene="{{ $scene }}" aria-hidden="true"></div>
    <div class="motion-copy">
        <span class="motion-code" dir="ltr">{{ __(in_array($status, ['500', '502'], true) ? 'motion.code_server' : 'motion.code', ['code' => $status], $locale) }}</span>
        <h1>{{ __('motion.errors.'.$key.'.title', [], $locale) }}</h1>
        <p>{{ __('motion.errors.'.$key.'.text', [], $locale) }}</p>
        <div class="motion-actions">
            <a class="motion-action" href="{{ $action }}">{{ $actionLabel }}</a>
            <button type="button" class="motion-back" data-motion-back hidden>{{ __('motion.back', [], $locale) }}</button>
        </div>
    </div>
</main>
</body>
</html>
