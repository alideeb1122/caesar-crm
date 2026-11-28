<?php

use App\Http\Controllers\AttendanceLeaveController;
use App\Http\Middleware\EnsureEmployeeLeaveEnabled;
use App\Http\Middleware\EnsureOwnerSession;
use App\Http\Middleware\EnsureStaffSession;
use Illuminate\Support\Facades\Route;

/*
 * EMP-LEAVE screens. Required by routes/web.php inside its local/testing/staging gate (web middleware group), next to
 * routes/attendance.php. EnsureEmployeeLeaveEnabled runs first, so while the feature is off (D-110) every route answers 404
 * before any session is read. LeaveRequests rechecks the feature, the account, its role and department on every call; the
 * URL names no role or department. The Owner area reads and decides only; it has no submission route.
 */
foreach (['staff' => EnsureStaffSession::class, 'owner' => EnsureOwnerSession::class] as $area => $guard) {
    Route::prefix($area.'/attendance/leave')->name($area.'.attendance.leave.')->middleware([EnsureEmployeeLeaveEnabled::class, $guard])
        ->group(function () use ($area): void {
            Route::get('/', [AttendanceLeaveController::class, $area === 'owner' ? 'ownerIndex' : 'index'])->name('index');
            if ($area === 'staff') {
                Route::post('/', [AttendanceLeaveController::class, 'store'])->name('store');
            }
            Route::post('{id}/decide', [AttendanceLeaveController::class, $area === 'owner' ? 'ownerDecide' : 'decide'])->where('id', '[1-9][0-9]{0,17}')->name('decide');
        });
}
