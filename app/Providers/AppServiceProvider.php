<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Staff sessions do not populate Laravel's auth guard; an IP quota would be shared by the whole office.
        RateLimiter::for('visa-options', fn (Request $request) => Limit::perMinute(120)
            ->by(hash('sha256', $request->session()->getId())));
        // TKT-PDF-INTAKE: reading a ticket PDF is CPU work on up to 10 MiB, so each session gets a small quota.
        RateLimiter::for('ticket-pdf-read', fn (Request $request) => Limit::perMinute(20)
            ->by(hash('sha256', $request->session()->getId())));
    }
}
