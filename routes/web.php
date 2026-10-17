<?php

use App\Http\Controllers\FirstOwnerOnboardingController;
use App\Http\Controllers\OwnerController;
use App\Http\Controllers\OwnerLoginController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StaffFirstLoginController;
use App\Http\Controllers\StaffLoginController;
use App\Http\Middleware\EnsureOwnerSession;
use App\Http\Middleware\EnsureStaffSession;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function (Request $request) {
    $locale = $request->query('lang') === 'en' ? 'en' : 'ar';

    if (app()->environment(['local', 'testing', 'staging'])) {
        return redirect()->route('login', ['lang' => $locale])->header('Cache-Control', 'no-store');
    }

    return view('welcome', [
        'locale' => $locale,
        'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
    ]);
})->name('home');

if (app()->environment(['local', 'testing', 'staging'])) {
    Route::prefix('staff/first-login')->name('staff-first-login.')->group(function (): void {
        Route::get('/', [StaffFirstLoginController::class, 'login'])->name('login');
        Route::post('/', [StaffFirstLoginController::class, 'start']);
        Route::get('step', [StaffFirstLoginController::class, 'step'])->name('step');
        Route::post('password', [StaffFirstLoginController::class, 'changePassword'])->name('password');
        Route::post('email/request', [StaffFirstLoginController::class, 'requestEmail'])->name('email.request');
        Route::get('email/verify', [StaffFirstLoginController::class, 'emailForm'])->name('email.verify');
        Route::post('email/verify', [StaffFirstLoginController::class, 'verifyEmail']);
        Route::post('logout', [StaffFirstLoginController::class, 'logout'])->name('logout');
        Route::post('activate', [StaffFirstLoginController::class, 'activate'])->name('activate');
    });
    Route::get('staff/login', [StaffLoginController::class, 'form'])->name('staff.login');
    Route::post('staff/login', [StaffLoginController::class, 'start']);
    Route::get('staff/login/sessions', [StaffLoginController::class, 'choice'])->name('staff.login.sessions');
    Route::post('staff/login/sessions/{id}/revoke', [StaffLoginController::class, 'revokeChoice'])->whereNumber('id')->name('staff.login.sessions.revoke');
    Route::post('staff/logout', [StaffController::class, 'logout'])->name('staff.logout');
    Route::prefix('staff')->name('staff.')->middleware(EnsureStaffSession::class)->group(function (): void {
        Route::get('/', [StaffController::class, 'home'])->name('home');
        Route::get('sessions', [StaffController::class, 'sessions'])->name('sessions');
        Route::post('sessions/revoke-all', [StaffController::class, 'revokeAll'])->name('sessions.revoke-all');
        Route::post('sessions/{id}/revoke', [StaffController::class, 'revoke'])->whereNumber('id')->name('sessions.revoke');
        Route::get('session-status', [StaffController::class, 'status'])->name('session-status');
        Route::post('activity', [StaffController::class, 'activity'])->name('activity');
    });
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
        Route::post('activate', [FirstOwnerOnboardingController::class, 'activate'])->name('activate');
    });

    Route::get('login', [OwnerLoginController::class, 'form'])->name('login');
    Route::post('login', [OwnerLoginController::class, 'start']);
    Route::get('login/verify', [OwnerLoginController::class, 'secondFactor'])->name('login.verify');
    Route::post('login/verify', [OwnerLoginController::class, 'complete']);
    Route::post('login/recovery', [OwnerLoginController::class, 'recover'])->name('login.recovery');
    Route::get('login/sessions', [OwnerLoginController::class, 'choice'])->name('login.sessions');
    Route::post('login/sessions/{id}/revoke', [OwnerLoginController::class, 'revokeChoice'])->whereNumber('id')->name('login.sessions.revoke');
    Route::post('owner/logout', [OwnerController::class, 'logout'])->name('owner.logout');
    Route::prefix('owner')->name('owner.')->middleware(EnsureOwnerSession::class)->group(function (): void {
        Route::get('/', [OwnerController::class, 'home'])->name('home');
        Route::get('sessions', [OwnerController::class, 'sessions'])->name('sessions');
        Route::get('departments', [OwnerController::class, 'departments'])->name('departments');
        Route::post('departments', [OwnerController::class, 'createDepartment'])->name('departments.create');
        Route::post('departments/{id}/activate', [OwnerController::class, 'activateDepartment'])->whereNumber('id')->name('departments.activate');
        Route::get('accounts', [OwnerController::class, 'accounts'])->name('accounts');
        Route::post('accounts', [OwnerController::class, 'createAccount'])->name('accounts.create');
        Route::post('sessions/revoke-all', [OwnerController::class, 'revokeAll'])->name('sessions.revoke-all');
        Route::post('sessions/{id}/revoke', [OwnerController::class, 'revoke'])->whereNumber('id')->name('sessions.revoke');
        Route::get('session-status', [OwnerController::class, 'status'])->name('session-status');
        Route::post('activity', [OwnerController::class, 'activity'])->name('activity');
        Route::get('workspace/{page}', [OwnerController::class, 'workspace'])
            ->whereIn('page', array_merge(...array_values(config('owner_workspace'))))->name('page');
    });
}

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
        $current = $request->query('page', 'overview');
        abort_unless(is_string($current) && in_array($current, ['overview', ...array_merge(...array_values(config('owner_workspace')))], true), 404);
        app()->setLocale($locale);

        return response()->view('owner.preview', [
            'locale' => $locale,
            'direction' => $locale === 'ar' ? 'rtl' : 'ltr',
            'state' => $state,
            'current' => $current,
        ])->header('Cache-Control', 'no-store');
    })->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])->name('preview.owner');
}
