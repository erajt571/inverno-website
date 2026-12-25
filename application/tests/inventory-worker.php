<?php

use App\Identity\OwnerAccess;
use App\Inventory\Inventory;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (PHP_SAPI !== 'cli' || ! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'inverno_testing'
    || config('database.connections.mariadb.host') !== 'sql') {
    exit(2);
}

if ($argv[1] === 'revoke') {
    (new OwnerAccess)->revokeOthers(1, DB::table('passkeys')->value('id'));
} else {
    (new Inventory)->record(User::query()->findOrFail(1), 1, random_bytes(32), json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR));
}
echo 'committed';
