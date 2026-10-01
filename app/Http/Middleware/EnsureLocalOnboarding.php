<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureLocalOnboarding
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('onboarding', 'onboarding/*')) {
            return $next($request);
        }
        $rawHost = strtolower((string) parse_url('http://'.$request->headers->get('host'), PHP_URL_HOST));
        $allowed = config('onboarding.http_enabled') === true && ! config('app.debug')
            && app()->environment(['local', 'testing'])
            && config('session.driver') !== 'cookie' && config('session.http_only') === true
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($rawHost, ['127.0.0.1', 'localhost', '[::1]'], true);
        if (! $allowed) {
            // Do not throw into a debug error renderer that could display submitted credentials.
            return new Response('Not Found', 404, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
