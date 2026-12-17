<?php

// Explicit CLI fixture only. No application routes or production seeders. Prints each piece
// name, then exactly "edition ready 12 pieces". Any exception, from bootstrap and the database
// connection onward, exits 1: Laravel's console handler would otherwise report it and exit 0,
// and it is installed before a handler of ours could be.
use App\Catalogue\Catalogue;
use App\Catalogue\Photograph;
use App\Catalogue\Piece;
use App\Integrity\Operation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\StockFixture;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}
require __DIR__.'/../vendor/autoload.php';
$failed = function (Throwable $e): never {
    fwrite(STDERR, $e::class.' '.$e->getMessage().PHP_EOL);
    exit(1);
};
try {
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    set_exception_handler($failed);
    if (config('database.connections.mariadb.host') !== 'sql' || DB::connection()->getDatabaseName() !== 'inverno_testing') {
        exit(2);
    }
    DB::connection()->getPdo();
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
    $commerce = in_array('--commerce', $argv, true);
    if ($commerce) {
        DB::table('order_policy')->insert(['id' => 1, 'version' => 1, 'terms' => 'Payment on delivery.']);
    }
    DB::table('users')->insertOrIgnore(['id' => 1]);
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
            $asset = $photo->staged(fn () => DB::transaction(fn () => $photo->persist('edition-ii:'.$ref.' · isolated visual fixture only')));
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
        $id = (int) (new Operation)->run('fixture', 'seed', hash('sha256', 'sample-'.$n, true), json_encode($input, JSON_THROW_ON_ERROR),
            fn ($op) => (string) $service->save(Piece::validate($input), $op));
        foreach (DB::table('skus')->where('product_id', $id)->orderBy('id')->get() as $i => $row) {
            StockFixture::initialize($id, $row->id, $i === 1 ? 0 : ($commerce && $i === 0 ? 4 : 1));
        }
        (new Operation)->run('fixture', 'publish', hash('sha256', 'publish-'.$id, true), (string) $id,
            fn ($op) => (string) $service->change(['id' => $id, 'action' => 'publish', 'revision' => 1], $op)['id']);
        echo $name.PHP_EOL;
    }
    echo 'edition ready '.count($pieces).' pieces'.PHP_EOL;
} catch (Throwable $e) {
    $failed($e);
}
