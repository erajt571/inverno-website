<?php

// P5B B2 checkout race helper, run inside the bench application container only
// (docs/p5b-performance.md 1.5 and 1.6). Synthetic data, isolated testing database.
//   php /bench/race.php sku <units>           creates and publishes a fresh one-variant SKU, prints its id
//   php /bench/race.php orders <sku>          prints the pending order references holding that SKU, as JSON
//   php /bench/race.php confirm <ref> ...     confirms every reference at the same moment, one forked process
//                                             and one database connection each; prints each outcome as JSON
//   php /bench/race.php retire <sku>          unpublishes the SKU's product so it leaves the browse pages
use App\Catalogue\Catalogue;
use App\Integrity\Operation;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\Lifecycle;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\StockFixture;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || ! is_file('/app/artisan')) {
    exit(2);
}
chdir('/app');
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.connections.mariadb.host') !== 'sql' || DB::connection()->getDatabaseName() !== 'inverno_testing') {
    exit(2);
}
$command = $argv[1] ?? '';
$owner = fn () => User::query()->findOrFail(1);

if ($command === 'sku') {
    $units = (int) ($argv[2] ?? -1);
    if ($units < 0 || $units > 10) {
        exit(2);
    }
    $price = 150000;
    $data = ['name' => 'Bench race piece', 'verified' => true, 'kind' => 'single', 'variants' => [['size' => 'M', 'colour' => 'Wine']],
        'gallery' => [], 'chart' => [], 'price' => $price];
    $id = (int) (new Operation)->run('fixture', 'save', random_bytes(32), 'bench-race', fn ($op) => (string) (new Catalogue)->save($data, $op));
    $sku = (int) DB::table('skus')->where('product_id', $id)->sole()->id;
    StockFixture::initialize($id, $sku, $units);
    // As the order tests publish their minimal pieces: one reviewed edition of the saved draft.
    $product = DB::table('products')->find($id);
    $content = json_decode($product->draft, true, flags: JSON_THROW_ON_ERROR);
    $content['price'] = $price;
    $edition = DB::table('editions')->insertGetId(['product_id' => $id, 'revision' => $product->revision,
        'content' => json_encode($content, JSON_THROW_ON_ERROR), 'price' => $price]);
    DB::table('products')->where('id', $id)->update(['published' => $edition, 'revision' => $product->revision + 1]);
    echo $sku.PHP_EOL;
    exit(0);
}

if ($command === 'orders') {
    $sku = (int) ($argv[2] ?? 0);
    $refs = DB::table('orders as o')->join('order_revisions as r', 'r.order_id', 'o.id')->join('order_lines as l', 'l.revision_id', 'r.id')
        ->where('l.sku_id', $sku)->where('o.status', 'pending')->orderBy('o.id')->distinct()->pluck('o.reference')->all();
    echo json_encode($refs, JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

if ($command === 'retire') {
    $sku = (int) ($argv[2] ?? 0);
    DB::table('products')->where('id', DB::table('skus')->find($sku)->product_id)->update(['published' => null, 'archived' => true]);
    exit(0);
}

if ($command === 'confirm') {
    $refs = array_slice($argv, 2);
    if ($refs === [] || count($refs) > 5) {
        exit(2);
    }
    DB::disconnect();
    $start = microtime(true) + 0.5;
    $pipes = [];
    foreach ($refs as $i => $ref) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = pcntl_fork();
        if ($pid === 0) {
            fclose($pair[0]);
            DB::purge();
            // Every child waits for the same instant, so the confirmations really overlap.
            time_sleep_until($start);
            $t0 = hrtime(true);
            try {
                $result = (new Lifecycle)->perform(Channel::instagram($owner(), 1), random_bytes(32),
                    ['action' => 'confirm', 'version' => 1, 'revision' => 1, 'reference' => $ref, 'finance' => 0]);
                $outcome = ['ref' => $ref, 'status' => 'confirmed', 'version' => $result['version'] ?? null];
            } catch (HttpExceptionInterface $e) {
                $outcome = ['ref' => $ref, 'status' => 'refused', 'code' => $e->getStatusCode(), 'message' => $e->getMessage()];
            } catch (Throwable $e) {
                $outcome = ['ref' => $ref, 'status' => 'error', 'class' => $e::class, 'message' => $e->getMessage()];
            }
            $outcome['ms'] = round((hrtime(true) - $t0) / 1e6, 1);
            fwrite($pair[1], json_encode($outcome, JSON_THROW_ON_ERROR));
            exit(0);
        }
        fclose($pair[1]);
        $pipes[] = $pair[0];
    }
    $out = [];
    foreach ($pipes as $pipe) {
        $out[] = json_decode((string) stream_get_contents($pipe), true, flags: JSON_THROW_ON_ERROR);
    }
    while (pcntl_wait($status) > 0) {
    }
    echo json_encode($out, JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}
exit(2);
