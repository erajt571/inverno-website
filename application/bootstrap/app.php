<?php

use App\Http\GuestRequest;
use App\Http\Proxies;
use App\Http\StudioEntry;
use App\Http\Surface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Passkeys;
use Symfony\Component\HttpFoundation\Response;

Passkeys::ignoreRoutes();

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: function (): void {
        Route::domain(config('app.shop'))->name('shop.')->group(base_path('routes/shop.php'));
        Route::domain(config('app.shop'))->name('guest.')->middleware([EncryptCookies::class, GuestRequest::class])->group(base_path('routes/guest.php'));
        Route::domain(config('app.shop'))->get('/health', function () {
            try {
                DB::select('SELECT 1');
            } catch (Throwable) {
                return response()->view('health', ['ok' => false], 503);
            }

            return response()->view('health', ['ok' => true]);
        });
        Route::domain(config('app.studio'))->middleware('web')->group(base_path('routes/studio.php'));
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('ops:prune --apply')->everyFifteenMinutes()->withoutOverlapping(30);
        if (config('operations.backup.enabled') === true) {
            // Six-hourly copies aim well inside the 24-hour maximum; Status alerts when one is missed.
            $schedule->command('ops:backup')->cron('17 */6 * * *')->withoutOverlapping(360);
        }
        if (config('app.film_worker')) {
            $schedule->command('catalogue:film')->everyMinute()->withoutOverlapping(12);
        }
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->replace(TrustProxies::class, Proxies::class);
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
