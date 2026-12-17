<?php

// P5B B2 business invariants after a write workload (docs/p5b-performance.md 1.6). Bench application
// container only. Prints one JSON object; exits 1 when any invariant fails.
//   php /bench/invariants.php all [--perturb=<name>]     every SKU, order and protected history table
//   php /bench/invariants.php sku <sku>                   one SKU's stock, events and orders, for the race driver
// --perturb changes the readings in memory before checking (negative control of this checker only):
// negative-available, over-reserved, pending-reservation, missing-revision, empty-revision,
// confirmed-unreserved, history-writable.
use App\Inventory\Inventory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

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
$mode = $argv[1] ?? '';
$perturb = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--perturb=')) {
        $perturb = substr($arg, 10);
    }
}

if ($mode === 'sku') {
    $sku = (int) ($argv[2] ?? 0);
    $b = Inventory::balances([$sku])[$sku] ?? null;
    $orders = DB::table('orders as o')->join('order_revisions as r', 'r.order_id', 'o.id')->join('order_lines as l', 'l.revision_id', 'r.id')
        ->where('l.sku_id', $sku)->selectRaw('o.status, COUNT(DISTINCT o.id) AS n')->groupBy('o.status')->pluck('n', 'status');
    echo json_encode(['sku' => $sku, 'physical' => $b?->physical, 'reserved' => $b?->reserved, 'available' => $b?->available,
        'stockEvents' => DB::table('stock_events')->where('sku_id', $sku)->count(),
        'reservations' => (int) DB::table('reservations')->where('sku_id', $sku)->sum('quantity'),
        'orders' => $orders], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}
if ($mode !== 'all') {
    exit(2);
}

// Readings.
$skus = DB::table('verified_stock')->where('independent', true)->pluck('sku_id')->map(fn ($v) => (int) $v)->all();
$balances = array_map(fn ($b) => ['physical' => $b->physical, 'reserved' => $b->reserved, 'available' => $b->available], Inventory::balances($skus));
$orders = DB::table('orders')->get(['id', 'status', 'revision'])->keyBy('id')->map(fn ($o) => (array) $o)->all();
$revisions = DB::table('order_revisions')->selectRaw('order_id, MIN(revision) AS first, COUNT(*) AS n')->groupBy('order_id')->get()->keyBy('order_id')->map(fn ($r) => (array) $r)->all();
$lines = DB::table('order_revisions as r')->join('order_lines as l', 'l.revision_id', 'r.id')->selectRaw('r.order_id, r.revision, COUNT(*) AS n')
    ->groupBy('r.order_id', 'r.revision')->get()->map(fn ($r) => $r->order_id.':'.$r->revision)->flip()->all();
$reserved = DB::table('reservations')->selectRaw('order_id, SUM(quantity) AS q')->groupBy('order_id')->pluck('q', 'order_id')->map(fn ($v) => (int) $v)->all();
// Protected history: each write must be refused by its trigger; nothing is kept either way.
$writable = [];
foreach ([
    // orders may change status, never identity.
    'orders' => fn () => DB::table('orders')->limit(1)->update(['reference' => DB::raw("CONCAT('x', SUBSTRING(reference, 2))")]),
    'order_revisions' => fn () => DB::table('order_revisions')->limit(1)->delete(),
    'order_lines update' => fn () => DB::table('order_lines')->limit(1)->update(['name' => 'changed']),
    'order_lines' => fn () => DB::table('order_lines')->limit(1)->delete(),
    'stock_events' => fn () => DB::table('stock_events')->limit(1)->delete(),
    'order_events' => fn () => DB::table('order_events')->limit(1)->delete(),
] as $table => $write) {
    if (! DB::table(explode(' ', $table)[0])->exists()) {
        continue;
    }
    DB::beginTransaction();
    try {
        $write();
        $writable[] = $table;
    } catch (Throwable) {
    } finally {
        DB::rollBack();
    }
}

// Negative controls of the checker itself.
$first = array_key_first($orders);
$sku = array_key_first($balances);
if ($perturb !== null && ($first === null || $sku === null)) {
    exit(2);
}
switch ($perturb) {
    case null:
        break;
    case 'negative-available':
        $balances[$sku]['available'] = -1;
        break;
    case 'over-reserved':
        $balances[$sku]['reserved'] = $balances[$sku]['physical'] + 1;
        break;
    case 'pending-reservation':
        $orders[$first]['status'] = 'pending';
        $reserved[$first] = 1;
        break;
    case 'missing-revision':
        $revisions[$first]['first'] = 2;
        break;
    case 'empty-revision':
        unset($lines[$first.':1']);
        break;
    case 'confirmed-unreserved':
        $orders[$first]['status'] = 'confirmed';
        $reserved[$first] = 0;
        break;
    case 'history-writable':
        $writable[] = 'stock_events';
        break;
    default:
        exit(2);
}

$failures = [];
foreach ($balances as $sku => $b) {
    if ($b['available'] < 0 || $b['physical'] < 0 || $b['reserved'] < 0 || $b['reserved'] > $b['physical']) {
        $failures[] = "stock $sku ".json_encode($b);
    }
}
foreach ($orders as $id => $o) {
    if (($revisions[$id]['first'] ?? null) !== 1 || ($revisions[$id]['n'] ?? 0) !== (int) $o['revision']) {
        $failures[] = "order $id revisions ".json_encode($revisions[$id] ?? null);
    }
    if (! isset($lines[$id.':1'])) {
        $failures[] = "order $id first revision has no lines";
    }
    if ($o['status'] === 'pending' && ($reserved[$id] ?? 0) !== 0) {
        $failures[] = "pending order $id reserves stock";
    }
    if ($o['status'] === 'confirmed' && ($reserved[$id] ?? 0) <= 0) {
        $failures[] = "confirmed order $id reserves nothing";
    }
}
foreach ($writable as $table) {
    $failures[] = "protected history writable: $table";
}
$statuses = array_count_values(array_column($orders, 'status'));
echo json_encode(['skus' => count($balances), 'orders' => count($orders), 'statuses' => $statuses,
    'reservedUnits' => array_sum($reserved), 'perturb' => $perturb, 'failures' => $failures], JSON_THROW_ON_ERROR).PHP_EOL;
exit($failures === [] ? 0 : 1);
