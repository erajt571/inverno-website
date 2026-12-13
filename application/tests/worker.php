<?php

use App\Integrity\Operation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'inverno_testing'
    || config('database.connections.mariadb.host') !== 'sql') {
    exit(2);
}
DB::connection()->getPdo();
echo 'ready:';
echo (new Operation)->run('browser-proof', 'probe', hex2bin($argv[1]), 'same', fn () => 'duplicate');
