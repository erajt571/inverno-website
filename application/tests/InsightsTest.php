<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\Site;
use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\Settlement;
use App\Identity\OwnerAccess;
use App\Integrity\Operation;
use App\Inventory\Inventory;
use App\Orders\DeliveryRates;
use App\Orders\Insights;
use App\Orders\Lifecycle;
use App\Orders\Requote;
use App\Orders\StudioRead;
use App\Orders\StudioSettings;
use App\Orders\Zone;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

// P4F checkpoint 1: event-dated insights, reminder settings, queues and alerts.
final class InsightsTest extends OrderTestCase
{
    private int $id;

    private int $line;

    private int $version = 0;

    private string $ref;

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    private function send(array $data): array
    {
        $command = array_filter($data + ['version' => 4, 'revision' => 1, 'reference' => $this->ref, 'finance' => $this->version, 'verified' => true], fn ($v) => $v !== null);
        $result = (new Lifecycle)->perform($this->manual, random_bytes(32), $command);
        $this->version = $result['finance'] ?? $this->version;

        return $result;
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed> */
    private function step(int $no, string $step, array $payload = []): array
    {
        return $this->send(['action' => 'case', 'case_no' => $no ?: null, 'step' => $step, 'payload' => $payload]);
    }

    private function delivered(int $price, int $quantity, ?int $accepted = null, bool $promotion = false, ?int $gross = null, ?string $day = null): void
    {
        $accepted ??= $quantity;
        $this->sku = $this->piece($price, 5);
        if ($promotion) {
            OfferFixture::publish($this->manual, $this->sku, [], 1);
        }
        $this->items = [['sku' => $this->sku, 'quantity' => $quantity]];
        $this->pendingOrder();
        $this->send(['action' => 'confirm', 'version' => 1, 'verified' => null]);
        $this->send(['action' => 'pack', 'version' => 2, 'checked' => true, 'verified' => null]);
        $this->send(['action' => 'dispatch', 'version' => 3, 'tracking' => 'P4F', 'handed_over' => true, 'exact_agreed' => true, 'verified' => null]);
        $this->send(['action' => 'outcome', 'day' => $day ?? now('Asia/Dhaka')->toDateString(), 'fee' => 8000, 'agreed' => true,
            'lines' => [['line' => $this->line, 'accepted' => $accepted, 'returning' => $quantity - $accepted, 'missing' => 0]]]);
        $this->send(['action' => 'collection', 'amount' => $gross ?? $price * $accepted + 8000]);
    }

    /** @return array<string,mixed> */
    private function insights(string $from, string $to, string $source = ''): array
    {
        return DB::transaction(fn () => Insights::report(['period' => 'custom', 'from' => $from, 'to' => $to, 'source' => $source]));
    }

    /** @param array<string,mixed> $after
     * @param array<string,mixed> $before
     * @return array<string,mixed> */
    private function change(array $after, array $before): array
    {
        $out = [];
        foreach (['sales', 'cash'] as $group) {
            foreach ($after[$group] as $key => $value) {
                $out[$group][$key] = $value - $before[$group][$key];
            }
        }
        $out['delivered'] = $after['delivered_orders'] - $before['delivered_orders'];
        $out['shipments'] = $after['accepted_shipments'] - $before['accepted_shipments'];

        return $out;
    }

    public function test_first_listing_needs_publication_evidence_and_respects_dhaka_boundaries(): void
    {
        // The fixture has an edition and a live pointer but no publication event.
        $product = $this->product;
        $rank = fn (array $report) => array_column($report['ranking']['least'], null, 'product')[$product] ?? null;
        $today = now('Asia/Dhaka')->toDateString();
        $current = $this->insights($today, $today);
        self::assertSame(0, $rank($current)['units']);
        self::assertNull($rank($current)['new']);
        self::assertStringContainsString(','.$product.',0,"Unknown","No"', Insights::csv($current));

        $publish = function (string $at) use ($product): void {
            (new Operation)->run('fixture', 'publish', random_bytes(32), $at, function ($op) use ($product, $at) {
                DB::table('catalogue_events')->insert(['operation_id' => $op, 'action' => 'publish', 'product_id' => $product,
                    'revision' => DB::table('products')->find($product)->revision, 'created_at' => $at]);

                return 'published';
            });
        };
        $publish('2025-03-01 18:00:00');
        $this->publish($product, 119000);
        $publish('2025-03-02 18:00:00');
        self::assertNull($rank($this->insights('2025-03-01', '2025-03-01')));
        $first = $this->insights('2025-03-02', '2025-03-02');
        self::assertTrue($rank($first)['new']);
        self::assertSame(0, $rank($first)['units']);
        self::assertStringContainsString(','.$product.',0,"Yes","No"', Insights::csv($first));
        self::assertFalse($rank($this->insights('2025-03-03', '2025-03-03'))['new']);
        DB::table('products')->where('id', $product)->update(['archived' => true, 'published' => null]);
        self::assertNull($rank($this->insights('2025-03-02', '2025-03-02')));
        [$start, $end] = Insights::window(['period' => 'custom', 'from' => '2025-03-02', 'to' => '2025-03-02']);
        $historical = (new \ReflectionMethod(Insights::class, 'rank'))->invoke(null, [$this->sku => 2], $start, $end);
        foreach (['best', 'least'] as $list) {
            $row = array_column($historical[$list], null, 'product')[$product];
            self::assertTrue($row['archived']);
            self::assertSame(2, $row['units']);
        }
    }

    private function pendingOrder(): void
    {
        $quote = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $this->ref = $this->orders->submit($this->web, random_bytes(32), $this->body($quote), Zone::Inside)->reference;
        $this->id = DB::table('orders')->where('reference', $this->ref)->sole()->id;
        $this->line = DB::table('order_lines')->where('revision_id', DB::table('order_revisions')->where('order_id', $this->id)->sole()->id)->sole()->id;
    }

    private function correctPayment(int $original, int $amount, int $actual, int $version): void
    {
        $command = compact('original', 'amount', 'actual', 'version') + ['action' => 'reverse', 'reference' => $this->ref,
            'revision' => 1, 'finance' => $this->version, 'verified' => true, 'proof' => 'Synthetic cash count'];
        $preview = (new Lifecycle)->preview($this->manual, $command);
        self::assertNull($preview['blocked']);
        $this->send($command + ['fingerprint' => $preview['fingerprint']]);
    }

    public function test_receipt_and_refund_corrections_keep_their_own_event_days_and_csv_columns(): void
    {
        // MariaDB supplies the immutable event timestamps. Move only this test session's clock.
        $clock = fn (string $utc) => DB::statement('SET timestamp='.CarbonImmutable::parse($utc, 'UTC')->timestamp);
        $report = fn (string $day) => $this->insights($day, $day, 'website');
        $before = $report('2025-04-02');
        try {
            $clock('2025-04-01 17:59:59');
            $this->pendingOrder();
            $this->send(['action' => 'receipt', 'version' => 1, 'method' => 'cash', 'amount' => 10000]);
            $clock('2025-04-01 18:00:00');
            $this->correctPayment(2, 1234, 8766, 1);
            $this->send(['action' => 'cancel', 'version' => 1, 'verified' => null]);
            $this->send(['action' => 'refund', 'version' => 2, 'amount' => 8766, 'method' => 'cash', 'exact_agreed' => true]);
            $reversed = [$this->id, $this->ref, $this->line, $this->version];
            // An unrelated Tk1200 + Tk80 COD sale accepted on the same Dhaka day.
            $clock('2025-04-01 18:30:00');
            $this->version = 0;
            $this->delivered(120000, 1, day: '2025-04-02');
            $unrelated = [$this->id, $this->sku, DB::table('skus')->find($this->sku)->product_id];
            [$this->id, $this->ref, $this->line, $this->version] = $reversed;
            $clock('2025-04-02 18:00:00');
            $this->correctPayment(5, 1, 8765, 2);
        } finally {
            DB::statement('SET timestamp=DEFAULT');
        }

        $day = $report('2025-04-02');
        $all = $this->insights('2025-04-01', '2025-04-03', 'website');
        $cash = fn ($row) => array_values($row['cash']);
        // [direct, courier, refunds, direct reversals, refund reversals]: 10000 received, 1234 of it
        // reversed, 8766 refunded, 1 of that refund reversed. Only the unrelated sale has courier cash.
        self::assertSame([10000, 0, 0, 0, 0], $cash($report('2025-04-01')));
        self::assertSame([0, 128000, 8766, 1234, 0], $cash($day));
        self::assertSame([0, 0, 0, 0, 1], $cash($report('2025-04-03')));
        self::assertSame([10000, 128000, 8766, 1234, 1], $cash($all));
        self::assertSame(1, $all['refund_due'] - $before['refund_due']);
        // Recognized sales and units are the unrelated order's alone, on its acceptance day.
        $sale = ['accepted' => 120000, 'reductions' => 0, 'net' => 120000, 'fees' => 8000];
        self::assertSame(Insights::EMPTY['sales'], $report('2025-04-01')['sales']);
        self::assertSame(Insights::EMPTY['sales'], $report('2025-04-03')['sales']);
        self::assertSame([$sale, 1, 1], [$day['sales'], $day['delivered_orders'], $day['accepted_shipments']]);
        self::assertSame([$sale, 1, 1], [$all['sales'], $all['delivered_orders'], $all['accepted_shipments']]);
        self::assertSame(1, array_column($day['ranking']['best'], null, 'product')[$unrelated[2]]['units']);
        self::assertSame([], $this->totals()['units']);
        // The receipt corrections record no REDX movement. Only the unrelated COD is outstanding.
        foreach (['bank', 'known', 'estimated', 'adjustments'] as $field) {
            self::assertSame($before['redx'][$field], $day['redx'][$field]);
        }
        self::assertSame(128000, $day['redx']['outstanding'] - $before['redx']['outstanding']);
        self::assertSame(0, DB::table('redx_entries')->where('created_at', '<', '2025-04-03')->count());
        $other = Insights::accumulate(Insights::EMPTY, Ledger::read(DB::table('orders')->find($unrelated[0]))->timeline(),
            CarbonImmutable::parse('2025-04-01 18:00:00', 'UTC'), CarbonImmutable::parse('2025-04-02 18:00:00', 'UTC'));
        self::assertSame([$sale, 1], [$other['sales'], $other['units'][$unrelated[1]]]);
        self::assertSame(['direct' => 0, 'courier' => 128000, 'refunds' => 0, 'reversals' => 0, 'refund_reversals' => 0], $other['cash']);
        foreach (['Direct receipts' => 10000, 'Courier-reported collections' => 128000, 'Direct receipt reversals' => 1234,
            'Completed refunds' => 8766, 'Refund reversals' => 1, 'Net merchandise sales' => 120000] as $label => $value) {
            self::assertStringContainsString('"'.$label.'",'.$value."\r\n", Insights::csv($all));
        }
        self::assertStringContainsString('"Direct receipt reversals",1234'."\r\n", Insights::csv($day));
        self::assertStringContainsString('"Direct receipts",0'."\r\n", Insights::csv($day));
        self::assertStringContainsString('"Net merchandise sales",120000'."\r\n", Insights::csv($day));
    }

    public function test_promotional_partial_delivery_correction_settlement_and_content_are_independent(): void
    {
        $today = now('Asia/Dhaka')->toDateString();
        $report = fn () => $this->insights($today, $today, 'website');
        $base = $report();
        $this->sku = $this->piece(120000, 5);
        OfferFixture::publish($this->manual, $this->sku, [], 1);
        $this->items = [['sku' => $this->sku, 'quantity' => 3]];
        $this->pendingOrder();
        $ledger = fn () => Ledger::read(DB::table('orders')->find($this->id));
        $events = fn () => DB::table('financial_events')->where('order_id', $this->id)->orderBy('entry')->get()->toJson();
        $stock = function (): array {
            $b = Inventory::balances([$this->sku])[$this->sku];

            return [$b->physical, $b->reserved, $b->available];
        };

        $this->send(['action' => 'receipt', 'version' => 1, 'amount' => 10000, 'method' => 'cash']);
        $receipt = $events();
        $this->correctPayment(2, 1000, 9000, 1);
        self::assertSame($receipt, DB::table('financial_events')->where('order_id', $this->id)->orderBy('entry')->limit(2)->get()->toJson());
        $this->send(['action' => 'confirm', 'version' => 1, 'verified' => null]);
        self::assertSame([5, 3, 2], $stock());
        // 3 x 120000 less one 100 discount, plus 8000 delivery, less 9000 advance.
        self::assertSame(358900, $ledger()->due());
        $this->send(['action' => 'pack', 'version' => 2, 'checked' => true, 'verified' => null]);
        $this->send(['action' => 'dispatch', 'version' => 3, 'tracking' => 'P4R', 'handed_over' => true, 'verified' => null]);
        $this->send(['action' => 'outcome', 'day' => $today, 'fee' => 8000, 'agreed' => true,
            'lines' => [['line' => $this->line, 'accepted' => 2, 'returning' => 1, 'missing' => 0]]]);
        // The refused unit is still in transit. The first two retain the entire discount.
        self::assertSame([2, 0, 2], $stock());
        self::assertSame(238900, $ledger()->due());
        $this->send(['action' => 'collection', 'amount' => 238900]);
        $balance = $ledger()->summary();
        self::assertSame([247900, 247900, 0, 0], [$balance['total'], $balance['net'], $balance['due'], $balance['refund']]);
        $unsettled = $report();
        self::assertSame(238900, $unsettled['redx']['outstanding'] - $base['redx']['outstanding']);
        $expected = ['sales' => ['accepted' => 239900, 'reductions' => 0, 'net' => 239900, 'fees' => 8000],
            'cash' => ['direct' => 10000, 'courier' => 238900, 'refunds' => 0, 'reversals' => 1000, 'refund_reversals' => 0],
            'delivered' => 1, 'shipments' => 1];
        self::assertSame($expected, $this->change($unsettled, $base));
        self::assertSame(2, $this->totals()['units'][$this->sku]);

        $prior = $events();
        $key = array_key_first($ledger()->receivables());
        Settlement::record($this->manual, random_bytes(32), ['kind' => 'batch', 'version' => RedxBook::read()->version,
            'lines' => [['key' => $key, 'amount' => 238900, 'finance' => $this->version]], 'fee' => 6000, 'net' => 232900]);
        $settled = $report();
        self::assertSame($prior, $events());
        self::assertSame($balance, $ledger()->summary());
        self::assertSame($expected, $this->change($settled, $base));
        self::assertSame([232900, 6000, 0], array_map(fn ($k) => $settled['redx'][$k] - $base['redx'][$k], ['bank', 'known', 'outstanding']));

        $snapshot = function () use ($events, $stock): array {
            return [$events(), $stock(), DB::table('orders')->find($this->id), DB::table('order_revisions')->where('order_id', $this->id)->get()->toJson(),
                DB::table('stock_events')->where('sku_id', $this->sku)->orderBy('revision')->get()->toJson(),
                DB::table('redx_entries')->orderBy('seq')->get()->toJson(), DB::table('offer_versions')->count()];
        };
        $commercial = $snapshot();
        $site = fn ($command) => json_decode((new Operation)->run('owner:1', 'catalogue.site', random_bytes(32), json_encode($command, JSON_THROW_ON_ERROR),
            fn ($op) => json_encode(Site::change($command, $op, 1), JSON_THROW_ON_ERROR), fn () => (new OwnerAccess)->lockOwner(1)), true, flags: JSON_THROW_ON_ERROR);
        $draft = Site::blank();
        $draft['signoff'] = 'Winter study';
        $version = (int) DB::table('site_state')->sole()->draft;
        $site(['action' => 'save', 'content' => $draft, 'version' => $version]);
        $proof = $site(['action' => 'review', 'version' => ++$version])['proof'];
        $site(['action' => 'publish', 'approved' => true, 'proof' => $proof, 'version' => $version]);
        self::assertSame($draft, Site::read());
        self::assertEquals($commercial, $snapshot());
        self::assertSame($expected, $this->change($report(), $base));
        self::assertSame($balance, $ledger()->summary());
    }

    public function test_golden_event_dated_sales_return_and_separate_cash(): void
    {
        $today = now('Asia/Dhaka')->toDateString();
        $base = [$this->insights($today, $today), $this->insights($today, $today, 'website'), $this->insights($today, $today, 'instagram')];
        $this->delivered(40000, 3);
        $date = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $case = $this->step(0, 'request', ['source' => 'accepted', 'reason' => 'mind', 'items' => [['line' => $this->line, 'quantity' => 1]],
            'received_at' => $date, 'requested_at' => $date])['entry'];
        $this->step($case, 'approve', ['fee' => 0, 'agreed' => true]);
        $this->step($case, 'inspect', ['approved' => true, 'received' => true, 'items' => [['line' => $this->line, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        $this->send(['action' => 'refund', 'case_no' => $case, 'amount' => 40000, 'method' => 'cash']);
        $events = DB::table('financial_events')->count();

        // End to end on the real clock: cash and courier figures are never sales.
        self::assertSame($today, now('Asia/Dhaka')->toDateString(), 'Test crossed Dhaka midnight; rerun.');
        $golden = ['sales' => ['accepted' => 120000, 'reductions' => 40000, 'net' => 80000, 'fees' => 8000],
            'cash' => ['direct' => 0, 'courier' => 128000, 'refunds' => 40000, 'reversals' => 0, 'refund_reversals' => 0], 'delivered' => 1, 'shipments' => 1];
        self::assertSame($golden, $this->change($this->insights($today, $today), $base[0]));
        self::assertSame($golden, $this->change($this->insights($today, $today, 'website'), $base[1]));
        $none = $this->change($this->insights($today, $today, 'instagram'), $base[2]);
        self::assertSame([0, 0, 0], [$none['sales']['net'], $none['cash']['refunds'], $none['delivered']]);
        self::assertSame($events, DB::table('financial_events')->count());

        // Same verified replay, delivery at 23:59 Dhaka and the return two days later.
        $timeline = Ledger::read(DB::table('orders')->find($this->id))->timeline();
        $split = array_search('case', array_column($timeline, 'kind'), true);
        self::assertIsInt($split);
        foreach ($timeline as $i => $event) {
            $timeline[$i]['at'] = $i < $split ? '2026-12-01 17:59:00' : '2026-12-03 04:00:00';
        }
        $period = function (string $from, string $to) use ($timeline): array {
            [$start, $end] = Insights::window(['period' => 'custom', 'from' => $from, 'to' => $to]);

            return Insights::accumulate(Insights::EMPTY, $timeline, $start, $end);
        };
        $sku = $this->sku;
        $day1 = $period('2026-12-01', '2026-12-01');
        self::assertSame(['accepted' => 120000, 'reductions' => 0, 'net' => 120000, 'fees' => 8000], $day1['sales']);
        self::assertSame([128000, 0, 3, 1], [$day1['cash']['courier'], $day1['cash']['refunds'], $day1['units'][$sku], $day1['delivered']]);
        self::assertSame(Insights::EMPTY['sales'], $period('2026-12-02', '2026-12-02')['sales']);
        $day3 = $period('2026-12-03', '2026-12-03');
        self::assertSame(['accepted' => 0, 'reductions' => 40000, 'net' => -40000, 'fees' => 0], $day3['sales']);
        self::assertSame([0, 40000, -1, 0], [$day3['cash']['courier'], $day3['cash']['refunds'], $day3['units'][$sku], $day3['delivered']]);
        $all = $period('2026-12-01', '2026-12-03');
        self::assertSame(['accepted' => 120000, 'reductions' => 40000, 'net' => 80000, 'fees' => 8000], $all['sales']);
        self::assertSame(2, $all['units'][$sku]);
    }

    public function test_rates_change_only_future_quotes_and_preserve_confirmable_agreements(): void
    {
        $quote = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $body = $this->body($quote);
        $request = random_bytes(32);
        $receipt = $this->orders->submit($this->web, $request, $body, Zone::Inside);
        $this->ref = $receipt->reference;
        $change = ['version' => 1, 'inside' => 9500, 'outside' => 13000];
        $key = random_bytes(32);
        $this->denied(403, fn () => DeliveryRates::change($this->web, $key, $change));
        foreach ([1.5, -100, 9501, '9500'] as $bad) {
            $this->denied(422, fn () => DeliveryRates::change($this->manual, $key, ['inside' => $bad] + $change));
        }
        $saved = DeliveryRates::change($this->manual, $key, $change);
        self::assertSame(2, $saved);
        self::assertSame(2, DeliveryRates::change($this->manual, $key, $change));
        $this->denied(409, fn () => DeliveryRates::change($this->manual, random_bytes(32), $change));
        self::assertSame(127000, $this->orders->submit($this->web, $request, $body, Zone::Inside)->totalMax);
        try {
            $this->orders->submit($this->web, random_bytes(32), $body, Zone::Inside);
            self::fail('Stale fee accepted');
        } catch (Requote $e) {
            self::assertSame(128500, $e->current->terms['total_max']);
        }
        $unknown = $this->orders->quote($this->web, $this->items, Zone::Unknown)->terms;
        self::assertSame([9500, 13000, false], [$unknown['fee_min'], $unknown['fee_max'], $unknown['delivery_agreed']]);
        self::assertSame(132000, $this->orders->quote($this->manual, $this->items, Zone::Outside)->terms['total_max']);
        $this->send(['action' => 'confirm', 'version' => 1, 'verified' => null]);
        $order = DB::table('orders')->where('reference', $this->ref)->sole();
        self::assertSame(127000, Ledger::read($order)->summary()['total']);
        self::assertSame(1, DB::table('order_revisions')->where('order_id', $order->id)->value('policy_version'));
        self::assertSame('Fixture policy', DB::table('order_policy')->value('terms'));
        $this->expectException(QueryException::class);
        DB::table('delivery_changes')->delete();
    }

    public function test_signed_collection_and_outcome_changes_do_not_invent_new_parcels(): void
    {
        $this->delivered(40000, 3, 2);
        $last = DB::table('financial_events')->where('order_id', $this->id);
        $this->send(['action' => 'outcome', 'previous' => (clone $last)->where('kind', 'outcome')->value('entry'), 'reason' => 'correction', 'agreed' => true,
            'day' => now('Asia/Dhaka')->toDateString(), 'fee' => 9000, 'lines' => [['line' => $this->line, 'accepted' => 3, 'returning' => 0, 'missing' => 0]]]);
        $paid = $this->send(['action' => 'collection', 'amount' => 129000, 'previous' => $last->where('kind', 'collection')->value('entry'), 'reason' => 'correction']);
        $this->send(['action' => 'collection', 'amount' => 128999, 'previous' => $paid['entry'], 'reason' => 'correction']);
        $t = $this->totals();
        self::assertSame([120000, 9000, 1, 1, 128999, 0], [$t['sales']['net'], $t['sales']['fees'], $t['delivered'], $t['acceptances'], $t['cash']['courier'], $t['cash']['direct']]);
    }

    public function test_windows_are_inclusive_dhaka_days_and_bounded(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 18:30:00', 'UTC')); // 00:30 on the 11th in Dhaka
        [$start, $end, $from, $to] = Insights::window(['period' => 'today']);
        self::assertSame(['2026-12-10 18:00:00', '2026-12-11 18:00:00', '2026-12-11', '2026-12-11'],
            [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $from, $to]);
        self::assertSame('2026-12-05', Insights::window(['period' => '7d'])[2]);
        self::assertSame('2026-11-12', Insights::window(['period' => '30d'])[2]);
        foreach ([['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-01'], ['period' => 'custom', 'from' => '2026-12-02', 'to' => '2026-12-01'],
            ['period' => 'custom', 'from' => '2025-01-01', 'to' => '2026-12-01'], ['period' => 'year']] as $bad) {
            $this->denied(422, fn () => Insights::window($bad));
        }
        $this->denied(422, fn () => DB::transaction(fn () => Insights::report(['period' => '7d', 'source' => 'tiktok'])));
    }

    public function test_csv_cells_are_formula_safe_and_aggregate_only(): void
    {
        self::assertSame(['"\'=1+1"', '"\' =cmd"', '"\'@x"', "\"'\t-2\"", '"\'-2"', '"say ""hi"""', '-5', '"plain"'],
            array_map(Insights::cell(...), ['=1+1', ' =cmd', '@x', "\t-2", '-2', 'say "hi"', -5, 'plain']));
        $this->delivered(40000, 1);
        $today = now('Asia/Dhaka')->toDateString();
        $csv = Insights::csv($this->insights($today, $today));
        self::assertStringStartsWith("\u{FEFF}\"Inverno insights\"", $csv);
        self::assertMatchesRegularExpression('/\r\n"Net merchandise sales",-?\d+\r\n/', $csv);
        $contact = json_decode(Crypt::decryptString(DB::table('order_revisions')->where('order_id', $this->id)->value('contact')), true);
        self::assertStringNotContainsString($contact['phone'], $csv);
        self::assertStringNotContainsString($this->ref, $csv);
    }

    /** @param array<string,mixed> $home
     * @return array{alert:string,count:int,fingerprint:string,read:bool} */
    private function alert(array $home, string $name): array
    {
        foreach ($home['alerts'] as $alert) {
            if ($alert['alert'] === $name) {
                return $alert;
            }
        }
        self::fail('Missing alert '.$name);
    }

    public function test_settings_are_versioned_validated_and_immutable(): void
    {
        if (! DB::table('studio_settings')->exists()) {
            self::assertSame(StudioSettings::DEFAULTS, StudioSettings::current());
        }
        $rows = DB::table('studio_settings')->count();
        $version = StudioSettings::current()['version'];
        $change = ['version' => $version, 'pending_hours' => 12, 'confirmed_hours' => 36, 'low_stock' => 0];
        $key = random_bytes(32);
        $expected = ['version' => $version + 1, 'pending_hours' => 12, 'confirmed_hours' => 36, 'low_stock' => 0];
        self::assertSame($expected, StudioSettings::change($this->manual, $key, $change));
        self::assertSame($version + 1, StudioSettings::change($this->manual, $key, $change)['version']); // exact retry is idempotent
        $this->denied(409, fn () => StudioSettings::change($this->manual, random_bytes(32), $change));
        foreach ([['low_stock' => 21], ['pending_hours' => 0], ['confirmed_hours' => '48'], ['extra' => 1]] as $bad) {
            $this->denied(422, fn () => StudioSettings::change($this->manual, random_bytes(32), $bad + ['version' => $version + 1] + $change));
        }
        self::assertSame($rows + 1, DB::table('studio_settings')->count());
        // Restore the defaults as a new version; history is never rewritten.
        StudioSettings::change($this->manual, random_bytes(32), ['version' => $version + 1] + StudioSettings::DEFAULTS);
        $this->expectException(QueryException::class);
        DB::table('studio_settings')->update(['low_stock' => 5]);
    }

    public function test_reminder_counts_match_drilldowns_and_alert_read_never_hides_work(): void
    {
        $settings = StudioSettings::current();
        if (array_slice($settings, 1) !== array_slice(StudioSettings::DEFAULTS, 1)) {
            StudioSettings::change($this->manual, random_bytes(32), ['version' => $settings['version']] + StudioSettings::DEFAULTS);
        }
        $two = $this->piece(50000, 2);
        $quote = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $this->orders->submit($this->web, random_bytes(32), $this->body($quote), Zone::Inside);
        $id = (int) DB::table('orders')->max('id');
        $read = fn (array $input) => DB::transaction(fn () => (new StudioRead)->page($input));
        $drill = fn () => $read(['screen' => 'orders', 'state' => 'pending', 'overdue' => true]);
        self::assertNotContains($id, array_column($drill()['rows']->all(), 'id'));
        $this->travel(25)->hours();
        $home = $read(['screen' => 'home']);
        $overdue = $drill();
        self::assertContains($id, array_column($overdue['rows']->all(), 'id'));
        self::assertSame(min(20, $home['reminders']['pending']), count($overdue['rows']));
        self::assertSame($home['reminders']['pending'] > 20, $overdue['more']);
        $low = $read(['screen' => 'stock', 'filter' => 'low'])['stock'];
        self::assertCount($home['reminders']['low'], $low);
        self::assertContains($two, array_column($low, 'sku'));
        $alert = $this->alert($home, 'pending');
        self::assertFalse($alert['read']);
        self::assertSame($home['reminders']['pending'], $alert['count']);
        DB::transaction(fn () => StudioRead::markRead('pending', $alert['fingerprint']));
        $after = $read(['screen' => 'home']);
        self::assertTrue($this->alert($after, 'pending')['read']);
        self::assertSame($home['reminders'], $after['reminders']);
        self::assertSame('pending', DB::table('orders')->find($id)->status);
        self::assertContains($id, array_column($drill()['rows']->all(), 'id'));
        // New evidence (another overdue order) reopens the alert.
        $quote = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $this->orders->submit($this->web, random_bytes(32), $this->body($quote), Zone::Inside);
        $this->travel(25)->hours();
        self::assertFalse($this->alert($read(['screen' => 'home']), 'pending')['read']);
        $this->denied(422, fn () => StudioRead::markRead('cash', $alert['fingerprint']));
        $this->denied(422, fn () => $read(['screen' => 'stock', 'filter' => 'all']));
    }

    // AUD-05 (P5B B2): an unresponsive confirmed customer is flagged, never released or cancelled.
    // The reminder test above covers pending orders; this one covers the confirmed-order invariant.
    // Its own process (dev/test.sh): the main group already sits near the pinned 128M limit.
    #[Group('p5b-b2')]
    public function test_an_overdue_confirmed_order_is_flagged_and_keeps_its_reservation(): void
    {
        $settings = StudioSettings::current();
        if (array_slice($settings, 1) !== array_slice(StudioSettings::DEFAULTS, 1)) {
            StudioSettings::change($this->manual, random_bytes(32), ['version' => $settings['version']] + StudioSettings::DEFAULTS);
        }
        $this->sku = $this->piece(50000, 3);
        $this->items = [['sku' => $this->sku, 'quantity' => 2]];
        $this->pendingOrder();
        $this->send(['action' => 'confirm', 'version' => 1, 'verified' => null]);
        $stock = function (): array {
            $b = Inventory::balances([$this->sku])[$this->sku];

            return [$b->physical, $b->reserved, $b->available];
        };
        $state = fn () => [DB::table('orders')->find($this->id)->status, $stock(), DB::table('order_events')->where('order_id', $this->id)->count()];
        $before = $state();
        self::assertSame(['confirmed', [3, 2, 1], $before[2]], $before);
        $read = fn (array $input) => DB::transaction(fn () => (new StudioRead)->page($input));
        $drill = fn () => array_column($read(['screen' => 'orders', 'state' => 'confirmed', 'overdue' => true])['rows']->all(), 'id');
        self::assertNotContains($this->id, $drill());
        $this->travel(StudioSettings::DEFAULTS['confirmed_hours'] + 1)->hours();
        $home = $read(['screen' => 'home']);
        // Earlier tests in the class share the database, so counts are compared, not fixed at one.
        self::assertContains($this->id, $drill());
        self::assertGreaterThanOrEqual(1, $home['reminders']['confirmed']);
        $alert = $this->alert($home, 'confirmed');
        self::assertSame($home['reminders']['confirmed'], $alert['count']);
        // The scheduled housekeeping runs and the alert is read: nothing about the order changes.
        $this->artisan('ops:prune', ['--apply' => true])->assertSuccessful();
        DB::transaction(fn () => StudioRead::markRead('confirmed', $alert['fingerprint']));
        $this->travel(30)->days();
        $this->artisan('ops:prune', ['--apply' => true])->assertSuccessful();
        self::assertSame($before, $state());
        self::assertContains($this->id, $drill());
        self::assertGreaterThanOrEqual($home['reminders']['confirmed'], $read(['screen' => 'home'])['reminders']['confirmed']);
    }

    /** @return array{sales:array<string,int>,cash:array<string,int>,units:array<int,int>,delivered:int,acceptances:int} */
    private function totals(): array
    {
        $timeline = Ledger::read(DB::table('orders')->find($this->id))->timeline();
        // Payments, refunds and reversals never move merchandise, fees or units.
        foreach ($timeline as $i => $event) {
            if ($i && in_array($event['kind'], ['receipt', 'refund', 'reverse'], true)) {
                self::assertSame([$timeline[$i - 1]['merchandise'], $timeline[$i - 1]['fees'], $timeline[$i - 1]['units']],
                    [$event['merchandise'], $event['fees'], $event['units']]);
            }
        }

        return Insights::accumulate(Insights::EMPTY, $timeline, CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());
    }

    /** @param array<string,mixed> $payload */
    private function finalizedReturn(string $source, string $reason, int $qty, array $payload = []): int
    {
        $date = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $case = $this->step(0, 'request', ['source' => $source, 'reason' => $reason, 'items' => [['line' => $this->line, 'quantity' => $qty]],
            'received_at' => $date, 'requested_at' => $date])['entry'];
        $this->step($case, 'approve', $payload + ['fee' => 0, 'agreed' => true]);

        return $case;
    }

    public function test_partial_acceptance_counts_only_accepted_units_and_refused_return_is_not_a_reduction(): void
    {
        // 3 x Tk400 shipped, 2 accepted, 1 refused at the door: Tk800 + Tk80 fee.
        $this->delivered(40000, 3, 2);
        $case = $this->finalizedReturn('returning', 'refused', 1);
        $this->step($case, 'inspect', ['approved' => true, 'received' => true, 'items' => [['line' => $this->line, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        $t = $this->totals();
        self::assertSame(['accepted' => 80000, 'reductions' => 0, 'net' => 80000, 'fees' => 8000], $t['sales']);
        self::assertSame([2, 1, 1, 88000], [$t['units'][$this->sku], $t['acceptances'], $t['delivered'], $t['cash']['courier']]);
    }

    public function test_accepted_replacement_counts_once_after_its_own_outcome_with_its_fee(): void
    {
        // Tk1200 + Tk80 delivered; exchanged for a Tk1000 piece with a Tk80 replacement fee.
        $this->delivered(120000, 1);
        $original = $this->sku;
        $replacement = $this->piece(100000, 3);
        $case = $this->finalizedReturn('accepted', 'fit', 1, ['sku' => $replacement, 'quantity' => 1, 'price' => 100000, 'fee' => 8000]);
        $this->step($case, 'receive', ['items' => [['line' => $this->line, 'quantity' => 1]]]);
        $this->step($case, 'inspect', ['received' => false, 'approved' => true, 'items' => [['line' => $this->line, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        // Reserved, not delivered: the original credit is final, the replacement is not yet a sale.
        $reserved = $this->totals();
        self::assertSame(['accepted' => 120000, 'reductions' => 120000, 'net' => 0, 'fees' => 8000], $reserved['sales']);
        self::assertSame([0, 0], [$reserved['units'][$original], $reserved['units'][$replacement] ?? 0]);
        $refund = ['action' => 'refund', 'amount' => 11999, 'method' => 'cash', 'exact_agreed' => true, 'case_no' => $case];
        $this->send($refund);
        $this->send(['amount' => 1] + $refund);
        $this->step($case, 'pack');
        $parcel = $this->step($case, 'dispatch', ['tracking' => 'P4F-R', 'cod' => 0, 'handed_over' => true])['entry'];
        self::assertSame(0, $this->totals()['sales']['net'], 'In flight replacement is not a sale');
        $this->step($case, 'outcome', ['fee' => 8000, 'day' => now('Asia/Dhaka')->toDateString(), 'lines' => [['line' => $parcel, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
        $this->step($case, 'collection', ['amount' => 0]);
        $this->step($case, 'resolve');
        $t = $this->totals();
        self::assertSame(['accepted' => 220000, 'reductions' => 120000, 'net' => 100000, 'fees' => 16000], $t['sales']);
        self::assertSame([0, 1, 2, 1], [$t['units'][$original], $t['units'][$replacement], $t['acceptances'], $t['delivered']]);
        self::assertSame(['direct' => 0, 'courier' => 128000, 'refunds' => 12000, 'reversals' => 0, 'refund_reversals' => 0], $t['cash']);
        // Reporting is read only: the ledger replays to the same customer balance.
        self::assertSame(116000, Ledger::read(DB::table('orders')->find($this->id))->studio()['total']);
    }

    public function test_d4_retained_promotion_credit_is_the_discounted_unit_net(): void
    {
        // 3 x Tk1200 with a Tk1 fixed promotion on one unit; 2 accepted (Tk2399), 1 refused.
        $this->delivered(120000, 3, 2, true, 247900);
        $case = $this->finalizedReturn('accepted', 'mind', 1, ['treatment' => 'original_net']);
        $this->step($case, 'inspect', ['approved' => true, 'received' => true, 'items' => [['line' => $this->line, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        $t = $this->totals();
        self::assertSame(['accepted' => 239900, 'reductions' => 119900, 'net' => 120000, 'fees' => 8000], $t['sales']);
        self::assertSame(1, $t['units'][$this->sku]);
    }

    public function test_fully_discounted_delivery_counts_a_parcel_without_merchandise_income(): void
    {
        $this->delivered(100, 1, 1, true, 8000);
        $t = $this->totals();
        self::assertSame([0, 8000, 1, 1, 1], [$t['sales']['net'], $t['sales']['fees'], $t['units'][$this->sku], $t['acceptances'], $t['delivered']]);
    }

    public function test_same_sku_exchange_counts_the_second_parcel_and_only_its_incremental_cash(): void
    {
        $this->delivered(120000, 1);
        $case = $this->finalizedReturn('accepted', 'fit', 1, ['sku' => $this->sku, 'quantity' => 1, 'price' => 120000, 'fee' => 8000]);
        $this->step($case, 'inspect', ['received' => true, 'approved' => true, 'items' => [['line' => $this->line, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        $this->step($case, 'pack');
        $parcel = $this->step($case, 'dispatch', ['tracking' => 'P4F-S', 'cod' => 8000, 'handed_over' => true])['entry'];
        $this->step($case, 'outcome', ['fee' => 8000, 'day' => now('Asia/Dhaka')->toDateString(), 'lines' => [['line' => $parcel, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
        $this->step($case, 'collection', ['amount' => 8000]);
        $t = $this->totals();
        self::assertSame([120000, 16000, 1, 2, 1, 136000], [$t['sales']['net'], $t['sales']['fees'], $t['units'][$this->sku], $t['acceptances'], $t['delivered'], $t['cash']['courier']]);
    }

    public function test_product_views_are_disabled_and_synthetic_dedup_counts_views_not_people(): void
    {
        self::assertFalse(Insights::viewsEnabled());
        $today = now('Asia/Dhaka')->toDateString();
        self::assertSame(['enabled' => false, 'count' => null], $this->insights($today, $today)['views']);
        $e = fn (string $session, string $at, array $extra = []) => ['session' => $session, 'product' => 7, 'at' => $at] + $extra;
        self::assertSame(3, Insights::syntheticViews([
            $e('a', '2026-12-01 10:00:00'), $e('a', '2026-12-01 10:29:59'), $e('a', '2026-12-01 10:30:00'),
            $e('b', '2026-12-01 10:05:00'), $e('c', '2026-12-01 10:06:00', ['owner' => true]), $e('d', '2026-12-01 10:07:00', ['bot' => true]),
        ]));
    }
}
