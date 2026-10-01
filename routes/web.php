<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    $locale = $request->query('lang') === 'en' ? 'en' : 'ar';

    return view('welcome', [
        'locale' => $locale,
        'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
    ]);
})->name('home');

if (app()->environment(['local', 'testing'])) {
    Route::get('/preview/login', function (Request $request) {
        // Keep this non-functional preview off public hostnames even if APP_ENV is misconfigured.
        abort_unless(
            in_array($request->ip(), ['127.0.0.1', '::1'], true)
                && in_array($request->getHost(), ['127.0.0.1', 'localhost', '[::1]'], true),
            404
        );

        $locale = $request->query('lang') === 'en' ? 'en' : 'ar';

        return view('identity.login-preview', [
            'locale' => $locale,
            'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
        ]);
    })->name('preview.login');
}
