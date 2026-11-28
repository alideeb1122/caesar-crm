<?php

namespace App\Http\Middleware;

use App\Attendance\LeaveRequests;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** D-110: while employee leave is off, its routes do not exist for anyone; hiding the links alone is not enough. */
final class EnsureEmployeeLeaveEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(LeaveRequests::enabled(), 404, '', ['Cache-Control' => 'no-store, private']);

        return $next($request);
    }
}
