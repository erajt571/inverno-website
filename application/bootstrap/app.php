<?php

use App\Http\Surface;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Passkeys;

Passkeys::ignoreRoutes();

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: function (): void {
        Route::domain(config('app.shop'))->get('/health', fn () => view('health'));
        Route::domain(config('app.studio'))->middleware('web')->group(base_path('routes/studio.php'));
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(Surface::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(fn ($response) => Surface::protect(response()->json(
            ['message' => $response->getStatusCode() >= 500 ? 'Service unavailable.' : 'Request declined.'],
            $response->getStatusCode()
        )));
    })->create();
