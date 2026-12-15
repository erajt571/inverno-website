<?php

declare(strict_types=1);

// P4E2A representative advanced quote & transaction lock-duration benchmark on pinned local MariaDB 11.4 + PHP 8.4.
// CLI-only isolated benchmark against inverno_testing. Production-host qualification remains a separate later gate.

use App\Catalogue\Catalogue;
use App\Identity\FirstOwner;
use App\Integrity\Operation;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\Lifecycle;
use App\Orders\PendingOrders;
use App\Orders\Zone;
use App\Pricing\Offers;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Support\WebAuthn;
use Tests\Authenticator;
use Tests\StockFixture;
use Webauthn\PublicKeyCredential;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (PHP_SAPI !== 'cli' || ! $app->environment('testing')
    || DB::connection()->getDatabaseName() !== 'inverno_testing'
    || config('database.connections.mariadb.host') !== 'sql') {
    fwrite(STDERR, "Benchmark requires isolated inverno_testing environment.\n");
    exit(2);
}

config(['commerce.advanced_promotions' => true]);

// Ensure owner user id=1 and order policy exist cleanly.
if (! DB::table('users')->where('id', 1)->exists()) {
    DB::table('first_owner')->update(['verifier' => null, 'binding' => null, 'expires' => 0]);
    $device = new Authenticator;
    $first = new FirstOwner;
    $grant = $first->issue();
    $options = $first->claim($grant, 'bench');
    $response = $device->register(WebAuthn::toBrowserArray($options));
    $first->bootstrap('bench', WebAuthn::fromJson($response, PublicKeyCredential::class), $options);
}
DB::table('order_policy')->delete();
DB::table('order_policy')->insert(['id' => 1, 'version' => 1, 'terms' => 'Benchmark policy']);

$owner = User::query()->findOrFail(1);
$manual = Channel::instagram($owner, 1);
$web = Channel::website(random_bytes(32));
$orders = new PendingOrders(random_bytes(32));
$flow = new Lifecycle;

// Create 5 SKUs with generous stock.
$skus = [];
$products = [];
$prices = [120000, 150000, 80000, 210000, 95000];
foreach ($prices as $idx => $price) {
    $data = [
        'name' => 'Bench Piece '.($idx + 1),
        'verified' => true,
        'kind' => 'single',
        'variants' => [['size' => 'M', 'colour' => 'Onyx']],
        'gallery' => [],
        'chart' => [],
        'price' => $price,
    ];
    $pid = (int) (new Operation)->run('bench', 'save', random_bytes(32), 'bench-'.$idx,
        static fn (string $op): string => (string) (new Catalogue)->save($data, $op));
    $products[] = $pid;
    $sku = (int) DB::table('skus')->where('product_id', $pid)->sole()->id;
    StockFixture::initialize($pid, $sku, 500);
    $product = DB::table('products')->find($pid);
    $draft = json_decode($product->draft, true, flags: JSON_THROW_ON_ERROR);
    $draft['price'] = $price;
    $edition = DB::table('editions')->insertGetId([
        'product_id' => $pid,
        'revision' => $product->revision,
        'content' => json_encode($draft, JSON_THROW_ON_ERROR),
        'price' => $price,
    ]);
    DB::table('products')->where('id', $pid)->update(['published' => $edition, 'revision' => $product->revision + 1]);
    $skus[] = $sku;
}

$items = [
    ['sku' => $skus[0], 'quantity' => 4],
    ['sku' => $skus[1], 'quantity' => 3],
    ['sku' => $skus[2], 'quantity' => 2],
    ['sku' => $skus[3], 'quantity' => 2],
    ['sku' => $skus[4], 'quantity' => 1],
];

$campaigns = [];
$publish = static function (array $rule, ?int $cap = null) use ($manual, $items, &$campaigns): int {
    $draft = Offers::changeAdvanced($manual, random_bytes(32), ['action' => 'draft', 'rule' => $rule, 'capacity' => $cap]);
    $campaigns[] = $draft['campaign'];
    $sample = ['zone' => 'inside', 'items' => $items] + $draft;
    $review = Offers::preview($manual, $sample);
    Offers::changeAdvanced($manual, random_bytes(32), [
        'action' => 'publish',
        'reviewed' => true,
        'fingerprint' => $review['fingerprint'],
    ] + $sample);

    return $draft['campaign'];
};

// Representative 8-campaign advanced configuration (BxGy, Mix&Match, Percent, Delivery + compatible pairs).
$c1 = $publish([
    'name' => 'Bench BxGy',
    'type' => 'bxgy',
    'reward_type' => 'percent',
    'value' => 5000,
    'buy_quantity' => 1,
    'get_quantity' => 1,
    'max_repetitions' => 4,
    'qualifier' => ['skus' => [$skus[0], $skus[1]]],
    'reward' => ['skus' => [$skus[0], $skus[2]]],
], 100);
$c2 = $publish(['name' => 'Bench Pct Overlap', 'type' => 'percent', 'value' => 1500, 'skus' => [$skus[0], $skus[1], $skus[3]]], 100);
$c3 = $publish([
    'name' => 'Bench MixMatch',
    'type' => 'mix_match',
    'reward_type' => 'percent',
    'value' => 2000,
    'bundle_quantity' => 2,
    'max_repetitions' => 3,
    'skus' => [$skus[3], $skus[4]],
], 100);
$c4 = $publish(['name' => 'Bench Delivery', 'type' => 'delivery', 'value' => 12000, 'skus' => $skus], 100);
$c5 = $publish(['name' => 'Bench Fixed Alt', 'type' => 'fixed', 'value' => 25000, 'skus' => $skus], 100);
$c6 = $publish(['name' => 'Bench Pct Alt', 'type' => 'percent', 'value' => 1000, 'skus' => [$skus[2], $skus[4]]], 100);
$c7 = $publish(['name' => 'Bench Delivery Alt', 'type' => 'delivery', 'value' => 8000, 'skus' => $skus], 100);
$c8 = $publish(['name' => 'Bench Spend Pct', 'type' => 'percent', 'value' => 1200, 'spend' => 500000, 'skus' => $skus], 100);

Offers::setCompatibility($manual, random_bytes(32), [
    [$c1, $c2],
    [$c1, $c4],
    [$c2, $c4],
    [$c3, $c4],
    [$c1, $c3],
]);

$stats = static function (array $samples): array {
    sort($samples);
    $n = count($samples);
    $median = $samples[intdiv($n, 2)];
    $p95 = $samples[min($n - 1, (int) floor(0.95 * ($n - 1)))];

    return [
        'runs' => $n,
        'median_ms' => round($median, 3),
        'p95_ms' => round($p95, 3),
        'max_ms' => round($samples[$n - 1], 3),
    ];
};

$runs = 15;
$quoteUnknownMs = [];
$quoteKnownMs = [];
$submitMs = [];
$confirmMs = [];
$outcomeAndReturnMs = [];

// Warm up once.
$orders->quote($web, $items, Zone::Unknown);

for ($i = 0; $i < $runs; $i++) {
    $t0 = hrtime(true);
    $orders->quote($web, $items, Zone::Unknown);
    $quoteUnknownMs[] = (hrtime(true) - $t0) / 1e6;

    $t0 = hrtime(true);
    $quote = $orders->quote($web, $items, Zone::Inside);
    $quoteKnownMs[] = (hrtime(true) - $t0) / 1e6;

    $body = json_encode([
        'items' => $items,
        'fingerprint' => $quote->fingerprint,
        'agreed' => true,
        'contact' => [
            'name' => 'Bench Guest',
            'phone' => '01711000001',
            'district' => 'Sample',
            'area' => 'Example',
            'address' => 'Benchmark Street',
            'note' => '',
        ],
    ], JSON_THROW_ON_ERROR);

    $t0 = hrtime(true);
    $receipt = $orders->submit($web, random_bytes(32), $body, Zone::Inside);
    $submitMs[] = (hrtime(true) - $t0) / 1e6;

    $ref = $receipt->reference;
    $t0 = hrtime(true);
    $flow->perform($manual, random_bytes(32), ['reference' => $ref, 'action' => 'confirm', 'version' => 1, 'revision' => 1]);
    $confirmMs[] = (hrtime(true) - $t0) / 1e6;

    if ($i < 5) {
        $flow->perform($manual, random_bytes(32), ['reference' => $ref, 'action' => 'pack', 'version' => 2, 'revision' => 1, 'checked' => true]);
        $flow->perform($manual, random_bytes(32), ['reference' => $ref, 'action' => 'dispatch', 'version' => 3, 'revision' => 1, 'handed_over' => true, 'tracking' => 'BENCH-'.$i]);
        $orderId = (int) DB::table('orders')->where('reference', $ref)->value('id');
        $revId = (int) DB::table('order_revisions')->where('order_id', $orderId)->value('id');
        $oLines = DB::table('order_lines')->where('revision_id', $revId)->orderBy('id')->get();
        $outcomeLines = [];
        foreach ($oLines as $idx => $ol) {
            $acc = $idx === 0 ? $ol->quantity - 1 : $ol->quantity;
            $outcomeLines[] = ['line' => (int) $ol->id, 'accepted' => $acc, 'returning' => $ol->quantity - $acc, 'missing' => 0];
        }
        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $t0 = hrtime(true);
        $flow->perform($manual, random_bytes(32), [
            'reference' => $ref, 'action' => 'outcome', 'version' => 4, 'revision' => 1, 'finance' => 0,
            'verified' => true, 'agreed' => true, 'day' => $today, 'fee' => 8000, 'lines' => $outcomeLines,
        ]);
        $flow->perform($manual, random_bytes(32), [
            'reference' => $ref, 'action' => 'case', 'version' => 4, 'revision' => 1, 'finance' => 1,
            'verified' => true, 'step' => 'request', 'case_no' => null,
            'payload' => ['source' => 'accepted', 'reason' => 'fit', 'received_at' => $when, 'requested_at' => $when,
                'items' => [['line' => (int) $oLines[0]->id, 'quantity' => 2]]],
        ]);
        $outcomeAndReturnMs[] = (hrtime(true) - $t0) / 1e6;
    }
}

// Cleanup active campaigns & compatibility before exiting.
Offers::setCompatibility($manual, random_bytes(32), []);
foreach ($campaigns as $cid) {
    $head = DB::table('offer_versions')->where('campaign', $cid)->orderByDesc('version')->first();
    if ($head && $head->state !== 'ended') {
        Offers::changeAdvanced($manual, random_bytes(32), ['action' => 'end', 'campaign' => (int) $head->campaign, 'version' => (int) $head->version]);
    }
}
DB::table('products')->whereIn('id', $products)->update(['published' => null, 'archived' => true]);

$report = [
    'php' => PHP_VERSION,
    'mariadb' => (string) DB::scalar('SELECT VERSION()'),
    'workload' => '5 rows, 12 units, 8 published campaigns (BxGy + MixMatch + Percent + Delivery + 5 compatible pairs)',
    'quote_unknown_2_scenarios_for_share' => $stats($quoteUnknownMs),
    'quote_known_1_scenario_for_share' => $stats($quoteKnownMs),
    'submit_pending_v3_with_triggers_and_replay' => $stats($submitMs),
    'confirm_v3_for_update_d2_stock_and_replay' => $stats($confirmMs),
    'partial_outcome_plus_case_request_v3' => $stats($outcomeAndReturnMs),
    'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
];

echo json_encode($report, JSON_PRETTY_PRINT)."\n";
