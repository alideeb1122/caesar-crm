<?php

use App\Http\Controllers\FirstOwnerOnboardingController;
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
    Route::prefix('onboarding')->name('onboarding.')->group(function (): void {
        Route::get('login', [FirstOwnerOnboardingController::class, 'login'])->name('login');
        Route::post('login', [FirstOwnerOnboardingController::class, 'start']);
        Route::post('logout', [FirstOwnerOnboardingController::class, 'logout'])->name('logout');
        Route::get('/', [FirstOwnerOnboardingController::class, 'step'])->name('step');
        Route::post('password', [FirstOwnerOnboardingController::class, 'changePassword'])->name('password');
        Route::post('email/request', [FirstOwnerOnboardingController::class, 'requestEmail'])->name('email.request');
        Route::get('email/verify', [FirstOwnerOnboardingController::class, 'emailForm'])->name('email.verify');
        Route::post('email/verify', [FirstOwnerOnboardingController::class, 'verifyEmail']);
        Route::post('totp/begin', [FirstOwnerOnboardingController::class, 'beginTotp'])->name('totp.begin');
        Route::post('totp/confirm', [FirstOwnerOnboardingController::class, 'confirmTotp'])->name('totp.confirm');
        Route::post('totp/recovery-codes', [FirstOwnerOnboardingController::class, 'reissueCodes'])->name('totp.reissue');
        Route::post('totp/acknowledge', [FirstOwnerOnboardingController::class, 'acknowledgeCodes'])->name('totp.acknowledge');
    });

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
