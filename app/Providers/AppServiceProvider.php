<?php

namespace App\Providers;

use App\ArgoWorkspace\WorkspaceAccess;
use App\DepartmentFiles\DepartmentFileScanner;
use App\DepartmentFiles\UnavailableDepartmentFileScanner;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // FIN-WORKSPACE: no malware scanner is selected yet, so administrative files get no verdict and stay unusable (D-210).
        $this->app->bindIf(DepartmentFileScanner::class, UnavailableDepartmentFileScanner::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('layouts.workspace', function ($view): void {
            $area = $view->getData()['workspaceRole'] ?? '';
            $actor = request()->attributes->get($area);
            $visible = $actor && $area === 'owner';
            if ($actor && $area === 'staff') {
                // Optional navigation must not break a form redraw during a database outage.
                try {
                    $visible = app(WorkspaceAccess::class)->canEnter((int) $actor->id);
                } catch (\RuntimeException $exception) {
                    report($exception);
                }
            }
            $view->with('canSwitchSpace', $visible);
        });

        // Staff sessions do not populate Laravel's auth guard; an IP quota would be shared by the whole office.
        RateLimiter::for('visa-options', fn (Request $request) => Limit::perMinute(120)
            ->by(hash('sha256', $request->session()->getId())));
        // TKT-PDF-INTAKE: reading a ticket PDF is CPU work on up to 10 MiB, so each session gets a small quota.
        RateLimiter::for('ticket-pdf-read', fn (Request $request) => Limit::perMinute(20)
            ->by(hash('sha256', $request->session()->getId())));
    }
}
