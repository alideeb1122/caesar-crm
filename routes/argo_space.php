<?php

use App\Http\Controllers\ArgoSpaceController;
use App\Http\Middleware\EnsureOwnerSession;
use App\Http\Middleware\EnsureStaffSession;
use Illuminate\Support\Facades\Route;

Route::get('owner/argo-space', [ArgoSpaceController::class, 'owner'])
    ->middleware(EnsureOwnerSession::class)->name('owner.argo-space');
Route::get('staff/argo-space', [ArgoSpaceController::class, 'staff'])
    ->middleware(EnsureStaffSession::class)->name('staff.argo-space');
