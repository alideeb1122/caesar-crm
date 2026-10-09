<?php

namespace App\Http\Middleware;

use App\Identity\StaffSessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class EnsureStaffSession
{
    public function __construct(private readonly StaffSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            if (! $request->session()->has('staff_session')) {
                throw ValidationException::withMessages(['login' => __('login.reauthenticate')]);
            }
            $request->attributes->set('staff', $this->sessions->current($request->session()));
        } catch (ValidationException) {
            return $request->expectsJson()
                ? response()->json(['message' => __('login.reauthenticate')], 401)
                : redirect()->route('staff.login', ['lang' => $request->query('lang') === 'en' ? 'en' : 'ar']);
        }

        return $next($request);
    }
}
