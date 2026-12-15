<?php

declare(strict_types=1);

// Isolated CLI-only test bridge for P4E2B2 synthetic browser verification.
// Strictly refuses to run outside APP_ENV=testing + inverno_testing + sql.
use App\Catalogue\Catalogue;
use App\Finance\Ledger;
use App\Integrity\Operation;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\Lifecycle;
use App\Orders\PendingOrders;
use App\Orders\Zone;
use App\Pricing\Offers;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\StockFixture;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

$advanced = ($input['advanced'] ?? false) === true;
$guestKey = (string) getenv('GUEST_COPY_KEY');
if ($guestKey === '') {
    exit(2);
}

$applyConfig = static function () use ($advanced, $guestKey): void {
    config([
        'commerce.advanced_promotions' => $advanced,
        'commerce.enabled' => true,
        'commerce.key' => $guestKey,
        'commerce.zones' => ['dhaka' => ['gulshan' => 'inside', 'banani' => 'inside'], 'chattogram' => ['agrabad' => 'outside']],
        'app.index_shop' => true,
    ]);
};

if (isset($input['fixture'])) {
    $app->make(ConsoleKernel::class)->bootstrap();
    if (DB::connection()->getDatabaseName() !== 'inverno_testing' || config('database.connections.mariadb.host') !== 'sql') {
        exit(2);
    }
    $applyConfig();

    $cmd = $input['fixture'];
    if ($cmd === 'reset') {
        $app->make(ConsoleKernel::class)->call('migrate:fresh', ['--force' => true, '--no-interaction' => true], new BufferedOutput);
        DB::table('order_policy')->delete();
        DB::table('order_policy')->insert([
            'id' => 1,
            'version' => 1,
            'terms' => 'Cash on delivery across Bangladesh. Inside Dhaka ৳80, outside Dhaka ৳120.',
        ]);
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($cmd === 'seed_products') {
        $mkPiece = static function (string $name, int $price, int $stock, string $collection, string $colour = 'Ivory', string $size = 'M'): int {
            $data = [
                'name' => $name,
                'collection' => $collection,
                'verified' => true,
                'kind' => 'single',
                'variants' => [['size' => $size, 'colour' => $colour]],
                'gallery' => [],
                'chart' => [],
                'price' => $price,
            ];
            $id = (int) (new Operation)->run('fixture', 'save', random_bytes(32), 'seed-'.$name,
                static fn ($op) => (string) (new Catalogue)->save($data, $op));
            $sku = (int) DB::table('skus')->where('product_id', $id)->sole()->id;
            StockFixture::initialize($id, $sku, $stock);
            $product = DB::table('products')->find($id);
            $edition = DB::table('editions')->insertGetId([
                'product_id' => $id,
                'revision' => $product->revision,
                'content' => $product->draft,
                'price' => $price,
            ]);
            DB::table('products')->where('id', $id)->update(['published' => $edition, 'revision' => $product->revision + 1]);

            return $sku;
        };

        $skuA = $mkPiece('Sora Knit Top', 120000, 30, 'Edition II', 'Ivory', 'M');
        $skuB = $mkPiece('Linen Wrap Scarf', 60000, 30, 'Accessories', 'Olive', 'Free');
        $skuC = $mkPiece('Velvet Drape Jacket', 180000, 30, 'Edition II', 'Wine', 'L');
        $skuSoldOut = $mkPiece('Archive Crochet Vest', 150000, 0, 'Edition II', 'Charcoal', 'S');

        echo json_encode([
            'ok' => true,
            'skus' => ['a' => $skuA, 'b' => $skuB, 'c' => $skuC, 'sold_out' => $skuSoldOut],
        ], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($cmd === 'exhaust_offer') {
        $sku = (int) $input['sku'];
        $copy = base64_decode(substr($guestKey, 7), true);
        if (! is_string($copy)) {
            exit(2);
        }
        $orders = new PendingOrders($copy);
        $owner = Channel::instagram(User::query()->findOrFail(1), (int) DB::table('users')->where('id', 1)->value('epoch'));
        $items = [['sku' => $sku, 'quantity' => (int) ($input['qty'] ?? 1)]];
        $q = $orders->quote($owner, $items, Zone::Inside);
        $body = json_encode([
            'items' => $items,
            'contact' => [
                'name' => 'Exhaustion Fixture',
                'phone' => '01711112222',
                'district' => 'Dhaka',
                'area' => 'Gulshan',
                'address' => 'Road 1',
            ],
            'agreed' => true,
            'fingerprint' => $q->fingerprint,
        ], JSON_THROW_ON_ERROR);
        $ref = $orders->createConfirmed($owner, random_bytes(32), $body, Zone::Inside)->reference;
        echo json_encode(['ok' => true, 'reference' => $ref], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($cmd === 'dispatch_order') {
        $orderId = (int) $input['order_id'];
        $owner = Channel::instagram(User::query()->findOrFail(1), (int) DB::table('users')->where('id', 1)->value('epoch'));
        $flow = new Lifecycle;
        $order = DB::table('orders')->where('id', $orderId)->sole();
        $getFin = static fn (object $o): int => (int) Ledger::read($o)->studio()['version'];
        if ($order->status === 'confirmed') {
            $flow->perform($owner, random_bytes(32), [
                'action' => 'pack',
                'reference' => $order->reference,
                'version' => (int) $order->version,
                'revision' => (int) $order->revision,
                'finance' => $getFin($order),
                'checked' => true,
            ]);
            $order = DB::table('orders')->where('id', $orderId)->sole();
        }
        if ($order->status === 'packed') {
            $flow->perform($owner, random_bytes(32), [
                'action' => 'dispatch',
                'reference' => $order->reference,
                'version' => (int) $order->version,
                'revision' => (int) $order->revision,
                'finance' => $getFin($order),
                'tracking' => 'SYN-REDX-'.$orderId,
                'handed_over' => true,
            ]);
        }
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($cmd === 'deliver_and_request_return') {
        $orderId = (int) $input['order_id'];
        $reason = (string) ($input['reason'] ?? 'mind');
        $qty = (int) ($input['qty'] ?? 1);
        $owner = Channel::instagram(User::query()->findOrFail(1), (int) DB::table('users')->where('id', 1)->value('epoch'));
        $flow = new Lifecycle;
        $order = DB::table('orders')->where('id', $orderId)->sole();
        $ledger = Ledger::read($order);
        $studio = $ledger->studio();
        $delivery = $studio['delivery'];
        $today = now('Asia/Dhaka')->toDateString();
        $nowDhaka = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        if ($delivery['outcome'] === null) {
            $lines = [];
            $revId = DB::table('order_revisions')->where('order_id', $orderId)->where('revision', $order->revision)->value('id');
            foreach (DB::table('order_lines')->where('revision_id', $revId)->orderBy('id')->get() as $l) {
                $lines[] = ['line' => (int) $l->id, 'accepted' => (int) $l->quantity, 'returning' => 0, 'missing' => 0];
            }
            $flow->perform($owner, random_bytes(32), [
                'action' => 'outcome',
                'reference' => $order->reference,
                'version' => (int) $order->version,
                'revision' => (int) $order->revision,
                'finance' => $studio['version'],
                'verified' => true,
                'day' => $today,
                'fee' => (int) $delivery['fee'],
                'lines' => $lines,
                'agreed' => true,
            ]);
            $order = DB::table('orders')->where('id', $orderId)->sole();
            $studio = Ledger::read($order)->studio();
            $delivery = $studio['delivery'];
        }
        $firstLine = (int) $delivery['shipped'][0];
        $flow->perform($owner, random_bytes(32), [
            'action' => 'case',
            'reference' => $order->reference,
            'version' => (int) $order->version,
            'revision' => (int) $order->revision,
            'finance' => $studio['version'],
            'step' => 'request',
            'verified' => true,
            'payload' => [
                'source' => 'accepted',
                'reason' => $reason,
                'received_at' => $nowDhaka,
                'requested_at' => $nowDhaka,
                'items' => [['line' => $firstLine, 'quantity' => $qty]],
            ],
        ]);
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($cmd === 'publish_offer') {
        $owner = Channel::instagram(User::query()->findOrFail(1), (int) DB::table('users')->where('id', 1)->value('epoch'));
        $draft = Offers::changeAdvanced($owner, random_bytes(32), [
            'action' => 'draft',
            'capacity' => $input['capacity'] ?? null,
            'rule' => $input['rule'],
        ]);
        $prev = Offers::preview($owner, [
            'campaign' => $draft['campaign'],
            'version' => $draft['version'],
            'items' => $input['sample_items'],
            'zone' => $input['zone'] ?? 'inside',
        ]);
        $live = Offers::changeAdvanced($owner, random_bytes(32), [
            'action' => 'publish',
            'campaign' => $draft['campaign'],
            'version' => $draft['version'],
            'items' => $input['sample_items'],
            'zone' => $input['zone'] ?? 'inside',
            'fingerprint' => $prev['fingerprint'],
            'reviewed' => true,
        ]);
        echo json_encode(['ok' => true, 'offer' => $live], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($cmd === 'set_compatibility') {
        $owner = Channel::instagram(User::query()->findOrFail(1), (int) DB::table('users')->where('id', 1)->value('epoch'));
        $res = Offers::setCompatibility($owner, random_bytes(32), $input['pairs'] ?? []);
        echo json_encode(['ok' => true, 'compatibility' => $res], JSON_THROW_ON_ERROR);
        exit;
    }

    if ($cmd === 'end_all_offers') {
        $owner = Channel::instagram(User::query()->findOrFail(1), (int) DB::table('users')->where('id', 1)->value('epoch'));
        if (DB::table('offer_compatibilities')->exists()) {
            Offers::setCompatibility($owner, random_bytes(32), []);
        }
        $latest = DB::table('offer_versions')->selectRaw('campaign, MAX(version) AS version')->groupBy('campaign');
        $heads = DB::table('offer_versions as v')->joinSub($latest, 'h', fn ($j) => $j->on('h.campaign', 'v.campaign')->on('h.version', 'v.version'))->get(['v.*']);
        foreach ($heads as $h) {
            if ($h->state !== 'ended') {
                Offers::changeAdvanced($owner, random_bytes(32), [
                    'action' => 'end',
                    'campaign' => (int) $h->campaign,
                    'version' => (int) $h->version,
                ]);
            }
        }
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
        exit;
    }

    exit(2);
}

$kernel = $app->make(Kernel::class);
$app->booted(static function () use ($applyConfig): void {
    $applyConfig();
});

$url = (string) $input['url'];
$host = parse_url($url, PHP_URL_HOST) ?: 'studio.inverno.test';
$request = Request::create($url, (string) $input['method'], [], $input['cookies'] ?? [], [], [], (string) ($input['body'] ?? ''));
$request->headers->replace($input['headers'] ?? []);
$request->headers->set('host', $host);

$response = $kernel->handle($request);
$headers = [];
foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
    $headers[$name] = implode(', ', $values);
}
$setCookies = [];
foreach ($response->headers->getCookies() as $cookie) {
    $setCookies[] = (string) $cookie;
}
if ($setCookies !== []) {
    $headers['Set-Cookie'] = implode("\n", $setCookies);
}
ob_start();
$response->sendContent();
$body = (string) ob_get_clean();
echo json_encode(['status' => $response->getStatusCode(), 'body' => base64_encode($body), 'headers' => $headers], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
