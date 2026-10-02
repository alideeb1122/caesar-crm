<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureLocalOnboarding
{
    public function handle(Request $request, Closure $next): Response
    {
        return app(EnsureIdentityHttp::class)->handle($request, $next);
    }
}
