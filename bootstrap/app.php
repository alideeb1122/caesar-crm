<?php

use App\Http\Middleware\EnsureLocalOnboarding;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            require base_path('routes/health.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Reject disabled/non-local onboarding before session/CSRF middleware can touch storage.
        $middleware->append(EnsureLocalOnboarding::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['temporary_password', 'password', 'password_confirmation', 'current_password', 'code', 'recovery_code', 'token', 'secret', 'codes', 'mailbox_password']);
        $exceptions->respond(function (Response $response) {
            if (request()->is('onboarding', 'onboarding/*', 'login', 'login/*', 'owner', 'owner/*', 'staff', 'staff/*', 'password', 'password/*')) {
                $response->headers->set('Cache-Control', 'no-store');
                $response->headers->set('Referrer-Policy', 'no-referrer');
            }

            return $response;
        });
    })
    ->create();
