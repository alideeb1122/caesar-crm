<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureIdentityHttp
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('onboarding', 'onboarding/*', 'login', 'login/*', 'owner', 'owner/*', 'staff', 'staff/*', 'password', 'password/*')) {
            return $next($request);
        }
        $rawHost = strtolower((string) $request->headers->get('host'));
        $localHost = (string) parse_url('http://'.$rawHost, PHP_URL_HOST);
        $safe = ! config('app.debug') && config('session.http_only') === true;
        $local = app()->environment(['local', 'testing']) && config('onboarding.http_enabled') === true
            && config('session.driver') !== 'cookie'
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($localHost, ['127.0.0.1', 'localhost', '[::1]'], true);
        $host = config('onboarding.staging_host');
        $url = parse_url((string) config('app.url'));
        $staging = app()->environment('staging') && config('onboarding.staging_http_enabled') === true
            && is_string($host) && $host !== '' && $rawHost === $host
            && is_array($url) && ($url['scheme'] ?? null) === 'https' && ($url['host'] ?? null) === $host
            && (! isset($url['port']) || $url['port'] === 443)
            && in_array($request->server('HTTPS'), ['on', '1'], true) && $request->isSecure()
            && config('session.driver') === 'file' && config('session.secure') === true
            && config('session.domain') === null && in_array(config('session.same_site'), ['lax', 'strict'], true);
        if (! $safe || (! $local && ! $staging)) {
            return new Response('Not Found', 404, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
