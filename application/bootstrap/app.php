<?php

use App\Http\GuestRequest;
use App\Http\StudioEntry;
use App\Http\Surface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Passkeys;
use Symfony\Component\HttpFoundation\Response;

Passkeys::ignoreRoutes();

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: function (): void {
        Route::domain(config('app.shop'))->name('shop.')->group(base_path('routes/shop.php'));
        Route::domain(config('app.shop'))->name('guest.')->middleware([EncryptCookies::class, GuestRequest::class])->group(base_path('routes/guest.php'));
        Route::domain(config('app.shop'))->get('/health', fn () => view('health'));
        Route::domain(config('app.studio'))->middleware('web')->group(base_path('routes/studio.php'));
    })
    ->withSchedule(function (Schedule $schedule): void {
        if (config('app.film_worker')) {
            $schedule->command('catalogue:film')->everyMinute()->withoutOverlapping(12);
        }
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(Surface::class);
        $middleware->prependToGroup('web', StudioEntry::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response): Response {
            $status = $response->getStatusCode();
            if (request()->routeIs('guest.place', 'guest.next', 'guest.redeem') && ! request()->isJson()) {
                return Surface::protect(response()->view('guest', ['screen' => 'recovery', 'csrf' => '', 'assets' => []], $status));
            }
            $safe = response()->json([
                'message' => $status >= 500 ? 'Service unavailable.' : 'Request declined.',
            ], $status);
            foreach (['Retry-After', 'Allow', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'] as $name) {
                if ($response->headers->has($name)) {
                    $safe->headers->set($name, $response->headers->all($name));
                }
            }

            return Surface::protect($safe);
        });
    })->create();
