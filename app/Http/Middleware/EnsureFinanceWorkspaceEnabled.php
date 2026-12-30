<?php

namespace App\Http\Middleware;

use App\Finance\FinanceWorkbooks;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** FIN-V5-29: while the Finance workspace is off, its routes do not exist for anyone; hiding the links alone is not enough. */
final class EnsureFinanceWorkspaceEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(FinanceWorkbooks::enabled(), 404, '', ['Cache-Control' => 'no-store, private']);

        return $next($request);
    }
}
