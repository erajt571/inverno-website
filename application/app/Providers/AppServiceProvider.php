<?php

namespace App\Providers;

use App\Http\Proxies;
use App\Integrity\Keys;
use App\Operations\FailFastConnector;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use LogicException;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('db.connector.mariadb', FailFastConnector::class);
    }

    public function boot(): void
    {
        if (config('cache.default') !== 'database' || config('cache.limiter') !== 'database'
            || config('cache.stores.database.driver') !== 'database'
            || config('cache.stores.database.connection') !== 'mariadb'
            || config('cache.stores.database.lock_connection') !== 'mariadb'
            || config('session.block_store') !== 'database' || config('session.block') !== true) {
            throw new LogicException('Studio requires the shared database cache, limiter and session locks.');
        }
        Proxies::allowlist();
        Keys::check();

        // Keep encrypted session payload, last activity and owner association only.
        Session::extend('private-database', fn () => new class(DB::connection(), 'sessions', config('session.lifetime'), app()) extends DatabaseSessionHandler
        {
            /** @param array<string, mixed> $payload */
            protected function addRequestInformation(&$payload): static
            {
                return $this;
            }
        });
    }
}
