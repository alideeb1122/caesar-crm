<?php

use App\Http\Controllers\AttendanceController;
use App\Http\Middleware\EnsureOwnerSession;
use App\Http\Middleware\EnsureStaffSession;
use Illuminate\Support\Facades\Route;

/*
 * S12-ATT1c attendance screens. Required by routes/web.php inside its local/testing/staging gate (web middleware group).
 * Staff record and read; the Owner only reads, so the Owner area has no command routes at all.
 */
foreach (['staff' => EnsureStaffSession::class, 'owner' => EnsureOwnerSession::class] as $area => $guard) {
    Route::prefix($area.'/attendance')->name($area.'.attendance.')->middleware($guard)->group(function () use ($area): void {
        Route::get('/', [AttendanceController::class, 'index'])->name('index');
        Route::get('day', [AttendanceController::class, 'day'])->name('day');
        Route::get('month', [AttendanceController::class, 'month'])->name('month');
        Route::get('report', [AttendanceController::class, 'report'])->name('report');
        Route::get('options', [AttendanceController::class, 'options'])->middleware('throttle:visa-options')->name('options');
        if ($area === 'staff') {
            Route::post('clock-in', [AttendanceController::class, 'clockIn'])->name('clock-in');
            Route::post('clock-out', [AttendanceController::class, 'clockOut'])->name('clock-out');
            Route::get('attempt', [AttendanceController::class, 'attempt'])->middleware('throttle:visa-options')->name('attempt');
        }
    });
}
