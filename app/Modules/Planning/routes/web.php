<?php

use App\Modules\Planning\Http\Controllers\CalendarController;
use App\Modules\Planning\Http\Controllers\NotificationController;
use Illuminate\Support\Facades\Route;

Route::middleware('household')->group(function () {
    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');
    Route::get('/calendar/events/create', [CalendarController::class, 'create'])->name('calendar.events.create');
    Route::post('/calendar/events', [CalendarController::class, 'store'])->name('calendar.events.store');
    Route::get('/calendar/events/{event}', [CalendarController::class, 'show'])->whereUuid('event')->name('calendar.events.show');
    Route::get('/calendar/events/{event}/edit', [CalendarController::class, 'edit'])->whereUuid('event')->name('calendar.events.edit');
    Route::put('/calendar/events/{event}', [CalendarController::class, 'update'])->whereUuid('event')->name('calendar.events.update');
    Route::delete('/calendar/events/{event}', [CalendarController::class, 'destroy'])->whereUuid('event')->name('calendar.events.destroy');
    Route::post('/calendar/events/{event}/rsvp', [CalendarController::class, 'rsvp'])->whereUuid('event')->name('calendar.events.rsvp');
    Route::post('/calendar/events/{event}/complete', [CalendarController::class, 'complete'])->whereUuid('event')->name('calendar.events.complete');
    Route::post('/calendar/events/{event}/exceptions', [CalendarController::class, 'exception'])->whereUuid('event')->name('calendar.events.exception');
    Route::post('/calendar/events/{event}/reminders', [CalendarController::class, 'storeReminder'])->whereUuid('event')->name('calendar.events.reminders.store');
    Route::post('/calendar/events/{event}/google', [CalendarController::class, 'googlePush'])->whereUuid('event')->name('calendar.events.google');

    Route::post('/calendar/reminders', [CalendarController::class, 'storeStandaloneReminder'])->name('calendar.reminders.store');
    Route::delete('/calendar/reminders/{reminder}', [CalendarController::class, 'destroyReminder'])->whereUuid('reminder')->name('calendar.reminders.destroy');

    Route::post('/calendar/calendars', [CalendarController::class, 'storeCalendar'])->name('calendar.calendars.store');
    Route::delete('/calendar/calendars/{calendar}', [CalendarController::class, 'destroyCalendar'])->whereUuid('calendar')->name('calendar.calendars.destroy');

    Route::post('/calendar/google/pull', [CalendarController::class, 'googlePull'])->middleware('throttle:10,1')->name('calendar.google.pull');
    Route::put('/calendar/google/settings', [CalendarController::class, 'googleSettings'])->name('calendar.google.settings');
});

// Notifikasi pribadi: cukup login; semua query dibatasi pada user_id pengguna sendiri.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::put('/notifications/preferences', [NotificationController::class, 'preferences'])->name('notifications.preferences');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->whereUuid('notification')->name('notifications.read');
});
