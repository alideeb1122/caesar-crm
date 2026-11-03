<?php

use App\Http\Controllers\AttendanceHrController;
use App\Http\Middleware\EnsureStaffSession;
use Illuminate\Support\Facades\Route;

/*
 * ATT2-HR correction screens. To be required by routes/web.php inside its local/testing/staging gate (web middleware group),
 * next to routes/attendance.php. Staff area only: the HR role is rechecked by every read and command; the Owner has no route.
 */
Route::prefix('staff/attendance/hr')->name('staff.attendance-hr.')->middleware(EnsureStaffSession::class)->group(function (): void {
    Route::get('/', [AttendanceHrController::class, 'index'])->name('index');
    Route::get('session', [AttendanceHrController::class, 'show'])->name('session');
    Route::get('add', [AttendanceHrController::class, 'add'])->name('add');
    Route::get('exceptions', [AttendanceHrController::class, 'exceptions'])->name('exceptions');
    Route::post('exceptions/create', [AttendanceHrController::class, 'createException'])->name('exceptions.create');
    Route::post('exceptions/cancel', [AttendanceHrController::class, 'cancelException'])->name('exceptions.cancel');
    Route::get('reminders', [AttendanceHrController::class, 'reminders'])->name('reminders');
    Route::post('reminders/set', [AttendanceHrController::class, 'setReminder'])->name('reminders.set');
    Route::get('options', [AttendanceHrController::class, 'options'])->middleware('throttle:visa-options')->name('options');
    Route::post('correct-time', [AttendanceHrController::class, 'correctTime'])->name('correct-time');
    Route::post('add-exit', [AttendanceHrController::class, 'addExit'])->name('add-exit');
    Route::post('approve-auto-close', [AttendanceHrController::class, 'approveAutoClose'])->name('approve-auto-close');
    Route::post('void', [AttendanceHrController::class, 'voidSession'])->name('void');
    Route::post('add-session', [AttendanceHrController::class, 'addSession'])->name('add-session');
    Route::post('pending', [AttendanceHrController::class, 'pending'])->name('pending');
});
