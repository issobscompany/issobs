<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Supervisor kiosk offline outbox upload (Bearer token from attendance/kiosk-token). See docs/offline-sync.md.
Route::post('/attendance/kiosk-sync', [\App\Http\Controllers\AttendanceSyncController::class, 'kiosk'])
    ->middleware(['auth:sanctum', 'throttle:60,1'])->name('api.attendance.kioskSync');
