<?php

namespace App\Http\Middleware;

use App\Identity\OwnerSessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class EnsureOwnerSession
{
    public function __construct(private readonly OwnerSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $request->attributes->set('owner', $this->sessions->current($request->session()));
        } catch (ValidationException) {
            return $request->expectsJson()
                ? response()->json(['message' => __('login.reauthenticate')], 401)
                : redirect()->route('login', ['lang' => $request->query('lang') === 'en' ? 'en' : 'ar']);
        }

        return $next($request);
    }
}
