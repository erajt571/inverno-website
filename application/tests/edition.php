<?php

// Explicit CLI fixture only. No application routes or production seeders.
use App\Catalogue\Catalogue;
use App\Catalogue\Photograph;
use App\Catalogue\Piece;
use App\Integrity\Operation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.connections.mariadb.host') !== 'sql' || DB::connection()->getDatabaseName() !== 'inverno_testing') {
    exit(2);
}
$pieces = [
    ['Pointelle cardigan', [148, 151, 152, 153]], ['Argyle cardigan', [58, 57, 55, 56]],
    ['Crochet sweater', [201, 301, 302, 303, 204, 304, 305, 306]], ['Multicolour Crewneck', [310, 311, 312, 314, 313, 202]],
    ['Drop shoulder pullover', [117, 118]], ['Co-ords', [320, 87, 82, 83, 79, 80]],
    ['Cable-knit co-ords', [73, 74, 75, 76]], ['Bolero set', [321, 68, 323, 322, 66, 324, 62, 69]],
    ['Mesh shirt', [129, 124, 125]], ['Sleeveless polo', [154, 155, 156]], ['Square-neck top', [160, 158, 159]], ['Inverno halter top', [121, 119, 120]],
];
$dir = storage_path('app/prepared/');
$manifest = json_decode(file_get_contents($dir.'sources.json'), true, flags: JSON_THROW_ON_ERROR);
$service = new Catalogue;
foreach ($pieces as $n => [$name,$refs]) {
    $photos = [];
    $variants = [];
    $chart = [];
    foreach ($refs as $i => $ref) {
        $bytes = file_get_contents($dir.$ref);
        if (hash('sha256', $bytes) !== $manifest[$ref]['prepared']) {
            exit(3);
        }
        $photo = Photograph::prepare($bytes, $ref === 202 ? 'image/webp' : 'image/jpeg');
        $asset = DB::transaction(function () use ($photo, $ref) {
            $id = $photo->persist();
            DB::table('media')->where('id', $id)->update(['provenance' => 'edition-ii:'.$ref.' · isolated visual fixture only']);

            return $id;
        });
        $colour = match ($n) {
            1 => $i < 2 ? 'Black' : 'White',2 => $i < 4 ? 'Ivory' : 'Black',5 => ['Green', 'Green', 'Beige', 'Beige', 'Red', 'Red'][$i],
            7 => ['Black', 'Black', 'Wine', 'Wine', 'Wine', 'Beige', 'Beige', 'Green'][$i],default => null
        };
        $photos[] = ['asset' => $asset, 'colour' => $colour, 'alt' => $name.' · '.($colour ?? 'Studio').' · '.($i + 1)];
    }
    $set = in_array($n, [5, 6, 7], true);
    foreach (array_unique(array_column($photos, 'colour')) as $colour) {
        foreach (['S', 'M'] as $size) {
            $variants[] = ['size' => $size, 'colour' => $colour];
        }
    }
    foreach (['S', 'M'] as $i => $size) {
        foreach (['Chest', 'Length'] as $label) {
            $chart[] = ['part' => $set ? 'Top' : null, 'size' => $size, 'label' => $label, 'value' => (string) (($label === 'Chest' ? 34 : 24) + 2 * $i)];
        }
    }
    if ($set) {
        foreach (['S', 'M'] as $size) {
            $chart[] = ['part' => 'Base', 'size' => $size, 'label' => 'Length', 'value' => '28'];
        }
    }
    $input = ['name' => $name, 'price' => (string) (1000 + 100 * $n), 'gallery' => $photos, 'variants' => $variants, 'chart' => $chart, 'category' => $set ? 'Coordinated' : 'Knitwear', 'kind' => $set ? 'set' : 'single', 'collection' => 'Line of sight', 'description' => 'Isolated visual fixture. Measurements, combinations and prices are test data.', 'basis' => 'garment', 'verified' => true];
    (new Operation)->run('fixture', 'seed', hash('sha256', 'sample-'.$n, true), json_encode($input, JSON_THROW_ON_ERROR), function ($op) use ($service, $input) {
        $id = $service->save(Piece::validate($input), $op);
        foreach (DB::table('skus')->where('product_id', $id)->get() as $i => $row) {
            DB::table('verified_stock')->insert(['sku_id' => $row->id, 'available' => $i === 1 ? 0 : 1, 'independent' => true]);
        }
        $service->change(['id' => $id, 'action' => 'publish', 'revision' => 1], $op);

        return (string) $id;
    });
    echo $name.PHP_EOL;
}
