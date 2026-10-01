<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function (Request $request) {
    $locale = $request->query('lang') === 'en' ? 'en' : 'ar';

    return view('welcome', [
        'locale' => $locale,
        'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
    ]);
})->name('home');

if (app()->environment(['local', 'testing'])) {
    $ensureLocalPreview = function (Request $request): void {
        // Keep this non-functional preview off public hostnames even if APP_ENV is misconfigured.
        abort_unless(
            in_array($request->ip(), ['127.0.0.1', '::1'], true)
                && in_array($request->getHost(), ['127.0.0.1', 'localhost', '[::1]'], true),
            404
        );
    };

    Route::get('/preview/login', function (Request $request) use ($ensureLocalPreview) {
        $ensureLocalPreview($request);

        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';

        return view('identity.login-preview', [
            'locale' => $locale,
            'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
        ]);
    })->name('preview.login');

    Route::get('/preview/owner', function (Request $request) use ($ensureLocalPreview) {
        $ensureLocalPreview($request);
        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';
        $state = $request->query('state');
        $state = in_array($state, ['empty', 'loading', 'failure', 'denied'], true) ? $state : 'empty';
        app()->setLocale($locale);

        return response()->view('owner.preview', [
            'locale' => $locale,
            'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'state' => $state,
        ])->header('Cache-Control', 'no-store');
    })->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])->name('preview.owner');
}
