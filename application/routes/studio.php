<?php

use App\Http\AccessController;
use App\Http\OwnerOnly;
use App\Http\StudioRequest;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Middleware;

Route::middleware([StudioRequest::class, Middleware::class])->group(function (): void {
    Route::get('/sign-in', fn () => Inertia::render('Session', ['authenticated' => false]));
    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('/assertion/options', [AccessController::class, 'options']);
        Route::post('/assertion', [AccessController::class, 'login']);
    });
    Route::middleware(OwnerOnly::class)->group(function (): void {
        Route::get('/session', fn () => Inertia::render('Session', ['authenticated' => true]));
        Route::post('/logout', [AccessController::class, 'logout']);
    });
    Route::middleware([OwnerOnly::class.':fresh', 'throttle:6,1'])->group(function (): void {
        Route::post('/backup/options', [AccessController::class, 'backupOptions']);
        Route::post('/backup', [AccessController::class, 'backup']);
        Route::post('/revoke-others', [AccessController::class, 'recover']);
    });
});
