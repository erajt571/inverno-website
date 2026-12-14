<?php

// Add synthetic dimension combinations to an existing isolated edition.php fixture.
use App\Catalogue\Catalogue;
use App\Integrity\Operation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\StockFixture;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.connections.mariadb.host') !== 'sql' || DB::connection()->getDatabaseName() !== 'inverno_testing') {
    exit(2);
}
$service = new Catalogue;
foreach (['Plain' => [null, null], 'Colour' => [null, 'Wine'], 'Recorded' => ['One size', null]] as $name => [$size, $colour]) {
    $data = json_decode(DB::table('products')->orderBy('id')->value('draft'), true, flags: JSON_THROW_ON_ERROR);
    $data['name'] = 'Sample '.$name;
    $data['variants'] = [compact('size', 'colour')];
    $data['chart'] = [['size' => $size, 'label' => 'Length', 'value' => '25']];
    $id = (int) (new Operation)->run('fixture', 'seed', random_bytes(32), $name,
        fn ($op) => (string) $service->save($data, $op));
    StockFixture::initialize($id, DB::table('skus')->where('product_id', $id)->sole()->id, 4);
    (new Operation)->run('fixture', 'publish', random_bytes(32), (string) $id,
        fn ($op) => (string) $service->change(['id' => $id, 'action' => 'publish', 'revision' => 1], $op)['id']);
}
