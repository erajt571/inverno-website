<?php

namespace App\Providers;

use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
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
