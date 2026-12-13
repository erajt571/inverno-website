<?php

use App\Orders\Channel;
use App\Orders\PendingOrders;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (PHP_SAPI !== 'cli' || ! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'inverno_testing'
    || config('database.connections.mariadb.host') !== 'sql') {
    exit(2);
}
[$copy, $proof, $key, $body] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$orders = new PendingOrders(hex2bin($copy));
echo 'ready:';
$receipt = $orders->submit(Channel::website(hex2bin($proof)), hex2bin($key), $body);
echo hash('sha256', $receipt->reference.$receipt->privateToken());
