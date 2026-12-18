<?php

use App\Http\Controllers\ArgoClientsController;
use App\Http\Controllers\ArgoDailyController;
use App\Http\Controllers\ArgoFollowUpsController;
use App\Http\Controllers\ArgoSpaceController;
use App\Http\Middleware\EnsureOwnerSession;
use App\Http\Middleware\EnsureStaffSession;
use Illuminate\Support\Facades\Route;

// ARGO-SPACE-2: the same screens for the Owner and staff; the "area" default names the guard and every service rechecks
// the reader's grants. Writes are POST with CSRF.
foreach (['owner' => EnsureOwnerSession::class, 'staff' => EnsureStaffSession::class] as $area => $guard) {
    Route::get($area.'/argo-space', [ArgoSpaceController::class, 'home'])->middleware($guard)->defaults('area', $area)->name($area.'.argo-space');
    Route::prefix($area.'/argo-space')->name($area.'.argo-space.')->middleware($guard)->group(function () use ($area): void {
        $id = '[1-9][0-9]{0,18}';
        Route::get('access', [ArgoSpaceController::class, 'access'])->defaults('area', $area)->name('access');
        Route::get('sales', [ArgoSpaceController::class, 'sales'])->defaults('area', $area)->name('sales');
        Route::get('clients', [ArgoClientsController::class, 'index'])->defaults('area', $area)->name('clients');
        Route::get('clients/pipeline', [ArgoClientsController::class, 'pipeline'])->defaults('area', $area)->name('clients.pipeline');
        Route::get('clients/create', [ArgoClientsController::class, 'create'])->defaults('area', $area)->name('clients.create');
        Route::post('clients', [ArgoClientsController::class, 'store'])->defaults('area', $area)->name('clients.store');
        Route::get('clients/{client}', [ArgoClientsController::class, 'show'])->where('client', $id)->defaults('area', $area)->name('clients.show');
        Route::get('clients/{client}/edit', [ArgoClientsController::class, 'edit'])->where('client', $id)->defaults('area', $area)->name('clients.edit');
        Route::post('clients/{client}', [ArgoClientsController::class, 'update'])->where('client', $id)->defaults('area', $area)->name('clients.update');
        Route::post('clients/{client}/change', [ArgoClientsController::class, 'change'])->where('client', $id)->defaults('area', $area)->name('clients.change');
        Route::post('clients/{client}/notes', [ArgoClientsController::class, 'note'])->where('client', $id)->defaults('area', $area)->name('clients.note');
        Route::post('clients/{client}/metrics', [ArgoClientsController::class, 'metric'])->where('client', $id)->defaults('area', $area)->name('clients.metric');
        Route::get('clients/{client}/followups/create', [ArgoFollowUpsController::class, 'create'])->where('client', $id)->defaults('area', $area)->name('followups.create');
        Route::post('clients/{client}/followups', [ArgoFollowUpsController::class, 'store'])->where('client', $id)->defaults('area', $area)->name('followups.store');
        Route::get('followups', [ArgoFollowUpsController::class, 'index'])->defaults('area', $area)->name('followups');
        Route::get('followups/{followup}/edit', [ArgoFollowUpsController::class, 'edit'])->where('followup', $id)->defaults('area', $area)->name('followups.edit');
        Route::post('followups/{followup}', [ArgoFollowUpsController::class, 'update'])->where('followup', $id)->defaults('area', $area)->name('followups.update');
        Route::post('followups/{followup}/done', [ArgoFollowUpsController::class, 'done'])->where('followup', $id)->defaults('area', $area)->name('followups.done');
        Route::get('daily', [ArgoDailyController::class, 'index'])->defaults('area', $area)->name('daily');
        Route::post('daily', [ArgoDailyController::class, 'store'])->defaults('area', $area)->name('daily.store');
        Route::post('daily/{task}/outcome', [ArgoDailyController::class, 'outcome'])->where('task', $id)->defaults('area', $area)->name('daily.outcome');
    });
}
