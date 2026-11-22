<?php

use App\Http\Controllers\CalendarController;
use App\Http\Controllers\GoogleMeetController;
use App\Http\Middleware\EnsureOwnerSession;
use App\Http\Middleware\EnsureStaffSession;
use Illuminate\Support\Facades\Route;

/*
 * S-12-CAL3 calendar screens. Required by routes/web.php inside its local/testing/staging gate (web middleware group);
 * staff and Owner routes share CalendarController, which picks the session kind from the route name only.
 */
// CAL-GOOGLE-MEET: the Owner alone connects the dedicated organizer; the callback path is the exact registered redirect URI.
Route::prefix('owner/calendar/google-meet')->name('owner.calendar.google-meet.')->middleware(EnsureOwnerSession::class)->group(function (): void {
    Route::get('/', [GoogleMeetController::class, 'show'])->name('show');
    Route::post('connect', [GoogleMeetController::class, 'start'])->middleware('throttle:visa-options')->name('connect');
    Route::get('callback', [GoogleMeetController::class, 'callback'])->middleware('throttle:visa-options')->name('callback');
    Route::post('disconnect', [GoogleMeetController::class, 'disconnect'])->name('disconnect');
});

foreach (['staff' => EnsureStaffSession::class, 'owner' => EnsureOwnerSession::class] as $area => $guard) {
    Route::prefix($area.'/calendar')->name($area.'.calendar.')->middleware($guard)->group(function (): void {
        Route::get('/', [CalendarController::class, 'index'])->name('index');
        Route::get('feed', [CalendarController::class, 'feed'])->name('feed');
        Route::get('options', [CalendarController::class, 'options'])->middleware('throttle:visa-options')->name('options');
        Route::get('create', [CalendarController::class, 'create'])->name('create');
        Route::post('/', [CalendarController::class, 'store'])->name('store');
        Route::get('{id}', [CalendarController::class, 'show'])->where('id', CalendarController::ID)->name('show');
        Route::get('{id}/edit', [CalendarController::class, 'edit'])->where('id', CalendarController::ID)->name('edit');
        Route::post('{id}', [CalendarController::class, 'update'])->where('id', CalendarController::ID)->name('update');
        Route::post('{id}/cancel', [CalendarController::class, 'cancel'])->where('id', CalendarController::ID)->name('cancel');
    });
}
