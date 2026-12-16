<?php

declare(strict_types=1);

namespace App\Orders;

use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\SettlementQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// Owner-only event-dated insights, replayed from the verified ledger inside the
// caller's read transaction. A replay failure aborts: no partial totals. Flows
// are exact poisha; snapshot balances are labelled as-of and never summed in.
final class Insights
{
    public const DAYS = 366;

    public const SOURCES = ['', 'website', 'instagram'];

    /** @param array<string,mixed> $input
     * @return array{0:CarbonImmutable,1:CarbonImmutable,2:string,3:string} UTC start, UTC end (exclusive), Dhaka first and last day */
    public static function window(array $input): array
    {
        $today = CarbonImmutable::now('Asia/Dhaka')->startOfDay();
        [$from, $to] = match ($input['period'] ?? '30d') {
            'today' => [$today, $today],
            '7d' => [$today->subDays(6), $today],
            '30d' => [$today->subDays(29), $today],
            'custom' => [self::day($input['from'] ?? null), self::day($input['to'] ?? null)],
            default => abort(422, 'Check dates'),
        };
        abort_unless($from <= $to && $from->diffInDays($to) < self::DAYS, 422, 'Check dates');

        return [$from->utc(), $to->addDay()->utc(), $from->toDateString(), $to->toDateString()];
    }

    private static function day(mixed $value): CarbonImmutable
    {
        abort_unless(is_string($value) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]), 422, 'Check dates');

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Asia/Dhaka');
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function flows(array $input): array
    {
        [$start, $end, $from, $to] = self::window($input);
        $source = $input['source'] ?? '';
        abort_unless(in_array($source, self::SOURCES, true), 422, 'Check source');
        $totals = self::EMPTY;
        $page = $input['page'] ?? 1;
        abort_unless(is_int($page) && $page >= 1 && $page < 10000000, 422);
        $activity = [];
        $index = 0;
        // Only orders with a verified event in the window can change a flow.
        $orders = DB::table('orders as o')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('financial_events as f')->whereColumn('f.order_id', 'o.id')
                ->where('f.created_at', '>=', $start)->where('f.created_at', '<', $end));
        if ($source !== '') {
            $orders->where('o.source', $source);
        }
        foreach ($orders->select('o.*')->lazyById(100, 'o.id', 'id') as $order) {
            $ledger = Ledger::read($order);
            $events = $ledger->timeline();
            $totals = self::accumulate($totals, $events, $start, $end);
            if ($index++ >= ($page - 1) * 20 && count($activity) < 20) {
                $row = self::accumulate(self::EMPTY, $events, $start, $end);
                $activity[] = ['id' => $order->id, 'source' => $order->source, 'net' => $row['sales']['net'],
                    'fees' => $row['sales']['fees'], 'cash' => $row['cash'], 'day' => $ledger->reportedDay()];
            }
        }
        ['sales' => $sales, 'cash' => $cash, 'units' => $units, 'delivered' => $delivered, 'acceptances' => $acceptances] = $totals;

        return compact('sales', 'cash', 'units', 'from', 'to', 'source', 'activity', 'page') +
            ['more' => $index > $page * 20, 'delivered_orders' => $delivered, 'accepted_shipments' => $acceptances];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function report(array $input): array
    {
        [$start,$end] = self::window($input);
        $flows = self::flows($input);
        $source = $flows['source'];
        $units = $flows['units'];
        unset($flows['units']);
        $cohort = DB::table('orders')->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->when($source !== '', fn ($q) => $q->where('source', $source))
            ->selectRaw('source, COALESCE((SELECT state FROM parcel_reports WHERE order_id=orders.id ORDER BY entry DESC LIMIT 1),status) AS outcome, COUNT(*) AS count')
            ->groupBy('source', 'outcome')->orderBy('source')->orderBy('outcome')->get()
            ->map(fn ($row) => ['source' => $row->source, 'status' => $row->outcome, 'count' => (int) $row->count])->all();
        $refundDue = (int) Ledger::queue()->join('orders as o', 'o.id', 'f.order_id')
            ->when($source !== '', fn ($q) => $q->where('o.source', $source))->sum('f.refund_due');

        // Include open agreements and cases, excluding orders whose last
        // verified projection already proves no customer debt remains.
        $due = 0;
        $open = DB::table('orders as o')->whereIn('o.status', ['confirmed', 'packed', 'dispatched'])
            ->when($source !== '', fn ($q) => $q->where('o.source', $source))
            ->whereRaw('(COALESCE((SELECT due FROM parcel_reports WHERE order_id=o.id ORDER BY entry DESC LIMIT 1),1)>0 OR EXISTS (SELECT 1 FROM case_tasks WHERE order_id=o.id AND due>0))');
        foreach ($open->lazyById(100) as $order) {
            $due += Ledger::read($order)->due() ?? 0;
        }

        return $flows + ['cohort' => $cohort, 'due' => $due, 'inventory' => (new StudioRead)->inventorySummary(),
            'redx' => RedxBook::movements($start, $end) + SettlementQueue::page(true, $source),
            'ranking' => self::rank($units, $start, $end), 'as_of' => now('Asia/Dhaka')->format('Y-m-d H:i'), 'refund_due' => $refundDue,
            'views' => ['enabled' => self::viewsEnabled(), 'count' => null]];
    }

    // Product detail views stay off until an approved privacy assessment. There
    // is no capture route; only synthetic test events reach the counter.
    public static function viewsEnabled(): bool
    {
        return false;
    }

    /**
     * Views, not people: one per browser session and product per 30 minutes.
     * Owner previews and declared bots are excluded. No IP, URL or fingerprint.
     *
     * @param  list<array{session:string,product:int,at:string,owner?:bool,bot?:bool}>  $events
     */
    public static function syntheticViews(array $events): int
    {
        usort($events, fn ($a, $b) => [$a['at'], $a['session'], $a['product']] <=> [$b['at'], $b['session'], $b['product']]);
        $last = [];
        $views = 0;
        foreach ($events as $e) {
            if (($e['owner'] ?? false) || ($e['bot'] ?? false)) {
                continue;
            }
            $at = CarbonImmutable::parse($e['at'], 'UTC');
            $key = $e['session']."\n".$e['product'];
            if (! isset($last[$key]) || $at->gte($last[$key]->addMinutes(30))) {
                $last[$key] = $at;
                $views++;
            }
        }

        return $views;
    }

    /**
     * Structured business export: one row per order with a verified event in
     * the window, stable numeric IDs and a data dictionary. Contacts, order
     * references, proofs, tracking and guest links are never included.
     *
     * @param  array<string,mixed>  $input
     */
    public static function business(array $input): string
    {
        [$start, $end, $from, $to] = self::window($input);
        $source = $input['source'] ?? '';
        abort_unless(in_array($source, self::SOURCES, true), 422, 'Check source');
        $rows = [['Inverno business export', $from.' to '.$to.' (Asia/Dhaka, inclusive)'],
            ['Field', 'Meaning'],
            ['order_id', 'Stable internal order ID'], ['source', 'website or instagram, inherited from the order'],
            ['status', 'Order status as of export'], ['created_dhaka', 'Order placed (Asia/Dhaka)'],
            ['accepted', 'Merchandise accepted in window, poisha'], ['reductions', 'Finalized returns and signed corrections in window, poisha'],
            ['net', 'accepted minus reductions'], ['delivery_charges', 'Customer delivery charges in window, separate from sales'],
            ['direct', 'Direct receipts'], ['courier', 'Courier-reported collections (REDX receivable until payout)'],
            ['refunds', 'Completed refunds'], ['reversals', 'Direct receipt reversals'], ['refund_reversals', 'Refund reversals'],
            [],
            ['order_id', 'source', 'status', 'created_dhaka', 'accepted', 'reductions', 'net', 'delivery_charges', 'direct', 'courier', 'refunds', 'reversals', 'refund_reversals']];
        $orders = DB::table('orders as o')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('financial_events as f')->whereColumn('f.order_id', 'o.id')
                ->where('f.created_at', '>=', $start)->where('f.created_at', '<', $end))
            ->when($source !== '', fn ($q) => $q->where('o.source', $source));
        foreach ($orders->select('o.*')->lazyById(100, 'o.id', 'id') as $order) {
            $t = self::accumulate(self::EMPTY, Ledger::read($order)->timeline(), $start, $end);
            $rows[] = [(int) $order->id, (string) $order->source, (string) $order->status,
                CarbonImmutable::parse($order->created_at, 'UTC')->setTimezone('Asia/Dhaka')->format('Y-m-d H:i'),
                $t['sales']['accepted'], $t['sales']['reductions'], $t['sales']['net'], $t['sales']['fees'],
                $t['cash']['direct'], $t['cash']['courier'], $t['cash']['refunds'], $t['cash']['reversals'], $t['cash']['refund_reversals']];
        }

        return "\u{FEFF}".implode("\r\n", array_map(fn (array $row) => implode(',', array_map(self::cell(...), $row)), $rows))."\r\n";
    }

    public const EMPTY = ['sales' => ['accepted' => 0, 'reductions' => 0, 'net' => 0, 'fees' => 0],
        'cash' => ['direct' => 0, 'courier' => 0, 'refunds' => 0, 'reversals' => 0, 'refund_reversals' => 0], 'units' => [], 'delivered' => 0, 'acceptances' => 0];

    /**
     * Add one order's replayed timeline: each event contributes the signed
     * change it made, on its own timestamp. Earlier periods are never restated.
     *
     * @param  array{sales:array<string,int>,cash:array<string,int>,units:array<int,int>,delivered:int,acceptances:int}  $totals
     * @param  list<array{entry:int,kind:string,at:string,amount:?int,courier:bool,refundCorrection:bool,parcels:int,merchandise:int,fees:int,units:array<int,int>}>  $timeline
     * @return array{sales:array<string,int>,cash:array<string,int>,units:array<int,int>,delivered:int,acceptances:int}
     */
    public static function accumulate(array $totals, array $timeline, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $before = ['parcels' => 0, 'merchandise' => 0, 'fees' => 0, 'units' => []];
        $parcelChange = 0;
        foreach ($timeline as $event) {
            $at = CarbonImmutable::parse($event['at'], 'UTC');
            if ($at >= $start && $at < $end) {
                $parcelChange += $event['parcels'] - $before['parcels'];
                $delta = $event['merchandise'] - $before['merchandise'];
                if ($delta > 0) {
                    $totals['sales']['accepted'] += $delta;
                } else {
                    $totals['sales']['reductions'] -= $delta;
                }
                $totals['sales']['fees'] += $event['fees'] - $before['fees'];
                foreach (array_keys($event['units'] + $before['units']) as $sku) {
                    $totals['units'][$sku] = ($totals['units'][$sku] ?? 0) + ($event['units'][$sku] ?? 0) - ($before['units'][$sku] ?? 0);
                }
                $bucket = match ($event['kind']) {
                    'receipt', 'collection' => $event['courier'] ? 'courier' : 'direct',
                    'refund' => 'refunds',
                    'reverse' => $event['refundCorrection'] ? 'refund_reversals' : 'reversals',
                    default => null,
                };
                if ($bucket !== null) {
                    $totals['cash'][$bucket] += (int) $event['amount'];
                }
            }
            $before = $event;
        }
        // Quantity/fee edits within an accepted shipment are not new deliveries.
        $totals['acceptances'] += $parcelChange;
        $totals['delivered'] += $parcelChange <=> 0;
        $totals['sales']['net'] = $totals['sales']['accepted'] - $totals['sales']['reductions'];

        return $totals;
    }

    /** @param array<int,int> $units net accepted units by SKU
     * @return array{best:list<array<string,mixed>>,least:list<array<string,mixed>>} */
    private static function rank(array $units, CarbonImmutable $start, CarbonImmutable $end): array
    {
        // Catalogue records the publish event one revision after the edition.
        // A later re-publication cannot establish an undocumented first listing.
        $history = DB::table('editions as e')->leftJoin('catalogue_events as c', function ($join) {
            $join->on('c.product_id', '=', 'e.product_id')->where('c.action', 'publish')->whereRaw('c.revision = e.revision + 1');
        })->groupBy('e.product_id')->selectRaw('e.product_id, MIN(c.created_at) AS known,
            CASE WHEN MIN(c.revision) = MIN(e.revision) + 1 THEN MIN(c.created_at) END AS opened')->get()->keyBy('product_id');
        $current = $end->isFuture();
        $products = [];
        $rows = DB::table('skus as s')->join('products as p', 'p.id', 's.product_id')->leftJoin('editions as e', 'e.id', 'p.published')
            ->orderBy('p.id')->get(['s.id as sku', 'p.id', 'p.archived', 'p.published', 'p.draft', 'e.content']);
        foreach ($rows as $row) {
            $data = json_decode($row->content ?? $row->draft, true, flags: JSON_THROW_ON_ERROR);
            $opened = $history[$row->id]->opened ?? null;
            $known = $history[$row->id]->known ?? null;
            $listed = $row->published !== null && ! $row->archived;
            $eligible = $listed && ($known ? $known < $end->toDateTimeString() : $current);
            if (! $eligible && ! isset($units[$row->sku])) {
                continue;
            }
            $products[$row->id] ??= ['product' => (int) $row->id, 'name' => (string) ($data['name'] ?? ''), 'units' => 0,
                'new' => $opened === null ? null : $opened >= $start->toDateTimeString() && $opened < $end->toDateTimeString(),
                'listed' => $listed, 'archived' => (bool) $row->archived];
            $products[$row->id]['units'] += $units[$row->sku] ?? 0;
        }
        $active = array_values(array_filter($products, fn ($p) => $p['units'] !== 0 || $p['listed']));
        $order = fn (int $direction) => function (array $a, array $b) use ($direction): int {
            return [$direction * $b['units'], $a['name'], $a['product']] <=> [$direction * $a['units'], $b['name'], $b['product']];
        };
        $best = $active;
        usort($best, $order(1));
        $least = $active;
        usort($least, $order(-1));

        return ['best' => array_slice($best, 0, 5), 'least' => array_slice($least, 0, 5)];
    }

    /** @param array<string,mixed> $report */
    public static function csv(array $report): string
    {
        $rows = [['Inverno insights', $report['from'].' to '.$report['to'].' (Asia/Dhaka, inclusive)'],
            ['Source', $report['source'] === '' ? 'All' : $report['source']],
            ['Metric', 'Value (BDT poisha unless stated)']];
        foreach (['accepted' => 'Accepted merchandise', 'reductions' => 'Finalized returns and corrections',
            'net' => 'Net merchandise sales', 'fees' => 'Customer delivery charges (separate)'] as $key => $label) {
            $rows[] = [$label, $report['sales'][$key]];
        }
        foreach (['direct' => 'Direct receipts', 'courier' => 'Courier-reported collections', 'refunds' => 'Completed refunds',
            'reversals' => 'Direct receipt reversals', 'refund_reversals' => 'Refund reversals'] as $key => $label) {
            $rows[] = [$label, $report['cash'][$key]];
        }
        $rows[] = ['Delivered orders (count)', $report['delivered_orders']];
        $rows[] = ['Accepted shipments incl. replacements (count)', $report['accepted_shipments']];
        $rows[] = ['Refund due as of '.$report['as_of'].' (snapshot)', $report['refund_due']];
        $rows[] = ['Customer due now', $report['due']];
        $rows[] = ['Current inventory (units or options, store-wide)'];
        foreach ($report['inventory'] as $field => $value) {
            $rows[] = [$field, $value];
        }
        $rows[] = ['REDX recorded in period (store-wide, poisha)'];
        foreach (['bank', 'known', 'estimated', 'adjustments'] as $field) {
            $rows[] = [$field, $report['redx'][$field]];
        }
        $rows[] = ['Absent costs are unknown. Linked costs counted once.'];
        $rows[] = ['Verified gross outstanding now', $report['redx']['outstanding']];
        $rows[] = ['Unverified expected COD now', $report['redx']['expected']];
        $rows[] = ['Unverified parcels now', $report['redx']['unverified']];
        foreach (['blocked', 'urgent', 'open', 'reviewed'] as $field) {
            $rows[] = ['REDX now (store-wide count) '.$field, $report['redx'][$field]];
        }
        $rows[] = ['Orders placed', 'Current outcome', 'Count'];
        foreach ($report['cohort'] as $row) {
            $rows[] = [$row['source'], $row['status'], $row['count']];
        }
        $rows[] = ['Rank', 'Product', 'Product ID', 'Net accepted units', 'First listed in period', 'Archived'];
        foreach (['best' => 'Best', 'least' => 'Least'] as $key => $label) {
            foreach ($report['ranking'][$key] as $i => $p) {
                $rows[] = [$label.' '.($i + 1), $p['name'], $p['product'], $p['units'],
                    $p['new'] === null ? 'Unknown' : ($p['new'] ? 'Yes' : 'No'), $p['archived'] ? 'Yes' : 'No'];
            }
        }

        return "\u{FEFF}".implode("\r\n", array_map(fn (array $row) => implode(',', array_map(self::cell(...), $row)), $rows))."\r\n";
    }

    // Spreadsheet-safe: text that could start a formula, even after leading
    // whitespace or control characters, is forced to literal text.
    public static function cell(string|int $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (preg_match('/\A[\s\x00-\x1F\x7F]*[=+\-@]|\A[\t\r]/u', $value)) {
            $value = "'".$value;
        }

        return '"'.str_replace('"', '""', $value).'"';
    }
}
