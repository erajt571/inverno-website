<?php

use App\Finance\Settlement;
use App\Inventory\Inventory;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\Lifecycle;
use App\Orders\PendingOrders;
use App\Orders\Zone;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (PHP_SAPI !== 'cli' || ! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'inverno_testing'
    || config('database.connections.mariadb.host') !== 'sql') {
    exit(2);
}
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (($input['advanced'] ?? false) === true) {
    config(['commerce.advanced_promotions' => true]);
}
unset($input['advanced']);
$owner = User::query()->findOrFail(1);
$epoch = is_int($input['epoch'] ?? null) ? $input['epoch'] : (int) DB::table('users')->where('id', 1)->value('epoch');
unset($input['epoch']);
$channel = Channel::instagram($owner, $epoch);
echo DB::scalar('SELECT CONNECTION_ID()').':';
try {
    match ($input['action']) {
        'settle' => Settlement::record($channel, random_bytes(32), $input['data']),
        'direct' => (new PendingOrders(random_bytes(32)))->createConfirmed($channel, random_bytes(32), $input['body'], Zone::from($input['zone'] ?? 'inside')),
        'restock', 'correct' => (new Inventory)->record($owner, $epoch, random_bytes(32), $input),
        default => (new Lifecycle)->perform($channel, random_bytes(32), $input),
    };
    echo 'committed';
} catch (HttpException $e) {
    echo $e->getStatusCode();
}
