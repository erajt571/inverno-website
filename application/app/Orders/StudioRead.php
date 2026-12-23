<?php

declare(strict_types=1);

namespace App\Orders;

use App\Catalogue\Piece;
use App\Finance\CorrectionJournal;
use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\SettlementQueue;
use App\Inventory\Inventory;
use App\Operations\Status;
use App\Pricing\Agreement;
use App\Pricing\Offers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Called inside an owner-authorized transaction. Return display fields only,
// never persist contacts in Inertia history or include search text in a URL.
final class StudioRead
{
    // The stored flag describes creation only. Compare the current basket on each read,
    // through the active lookup generation once one exists.
    private static function duplicate(): string
    {
        $active = Lookup::active();
        $match = $active === null ? 'FROM orders AS other WHERE other.duplicate_key = o.duplicate_key'
            : 'FROM order_duplicates AS mine JOIN order_duplicates AS twin ON twin.generation = mine.generation AND twin.digest = mine.digest'
                .' JOIN orders AS other ON other.id = twin.order_id WHERE mine.generation = '.$active['version'].' AND mine.order_id = o.id';

        return "o.status = 'pending' AND o.created_at >= UTC_TIMESTAMP(6) - INTERVAL 24 HOUR
            AND EXISTS (SELECT 1 $match AND other.id <> o.id AND other.status = 'pending'
            AND other.created_at >= UTC_TIMESTAMP(6) - INTERVAL 24 HOUR) AS possible_duplicate";
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function page(array $input): array
    {
        $id = $input['id'] ?? 0;
        abort_unless(is_int($id) && $id >= 0, 422);

        return match ($input['screen'] ?? null) {
            'home' => $this->home(),
            'insights' => ['insights' => Insights::report($input)],
            'settings' => ['settings' => StudioSettings::current(), 'rates' => DeliveryRates::current(),
                'policy' => OrderPolicy::current(), 'settlementDays' => RedxBook::read()->days],
            'offers' => [
                'offers' => Offers::listing(),
                'choices' => $this->stock(sale: true),
                'advanced' => Offers::advancedEnabled(),
                'compatibility' => Offers::advancedEnabled() ? Offers::compatibilityListing() : null,
            ],
            'orders' => $this->orders($input),
            'payments' => $this->refunds($input['page'] ?? 1, $input['overdue'] ?? false),
            'settlements' => ['redx' => SettlementQueue::page()],
            'cases' => $this->cases($input['page'] ?? 1),
            'deliveries' => $this->deliveries($input['page'] ?? 1),
            'order' => $this->order($id),
            'edit' => [
                'order' => $id ? $this->order($id)['order'] : null,
                'choices' => $this->stock(sale: true),
                'overrides_enabled' => Offers::overrideEnabled(),
            ],
            'stock' => ['stock' => $this->filtered($input['filter'] ?? '')],
            'item' => $this->item($id),
            default => abort(422),
        };
    }

    /** @return array<string,mixed> */
    private function home(): array
    {
        try {
            $today = Insights::flows(['period' => 'today']);
        } catch (HttpException $e) {
            // Never show partial figures. Keep independent operational queues accessible.
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }
            $today = null;
        }
        $payout = SettlementQueue::page(true);
        $queues = DB::table('orders')->whereIn('status', ['pending', 'confirmed', 'packed'])->groupBy('status')
            ->selectRaw('status, COUNT(*) as count')->pluck('count', 'status');
        $stock = $this->stock();
        $conditions = $this->reminders($stock);
        $settings = $conditions['settings'];
        $alerts = $conditions['alerts'];
        $pending = $conditions['pending'];
        $confirmed = $conditions['confirmed'];
        $low = $conditions['low'];

        return ['settings' => $settings, 'alerts' => $alerts,
            'reminders' => ['pending' => count($pending), 'confirmed' => count($confirmed), 'low' => count($low)],
            'paymentReviews' => CorrectionJournal::pending()->count(), 'settlements' => $payout['urgent'], 'outstanding' => $payout['outstanding'],
            'today' => $today === null ? null : ['net' => $today['sales']['net'], 'delivered' => $today['delivered_orders'], 'date' => $today['from']],
            'overdueRefunds' => Ledger::queue()->where('f.due_since', '<=', now())->count(), 'counts' => $queues, 'cases' => $this->openCases()->count(), 'deliveries' => $this->pendingDeliveries()->count(), 'refunds' => Ledger::queue()->count(), 'issues' => count(array_filter($stock, fn ($v) => $v['issue'])),
            'unknown' => count(array_filter($stock, fn ($v) => ! $v['blocked'] && ! $v['balance'] && $v['active'])),
            'recent' => $this->orders(['state' => 'pending'], home: true)['rows'], 'service' => Status::owner()];
    }

    /** @param list<array<string,mixed>> $stock
     * @return array<string,mixed> */
    private function reminders(array $stock): array
    {
        $settings = StudioSettings::current();
        $pending = $this->overdue(DB::table('orders as o'), 'pending', $settings)->orderBy('o.id')->pluck('o.id')->all();
        $confirmed = $this->overdue(DB::table('orders as o'), 'confirmed', $settings)->orderBy('o.id')->pluck('o.id')->all();
        $low = array_filter($stock, fn ($v) => $this->low($v, $settings['low_stock']));
        $short = array_filter($stock, fn ($v) => $v['issue']);
        $alerts = $this->alerts(['pending' => $pending, 'confirmed' => $confirmed,
            'low' => array_map(fn ($v) => $v['sku'].':'.$v['balance']->revision.':'.$v['balance']->available, array_values($low)),
            'shortage' => array_map(fn ($v) => $v['sku'].':'.$v['held'].':'.($v['balance']->revision ?? 'blocked'), array_values($short))]);

        return compact('alerts', 'settings', 'low', 'pending', 'confirmed');
    }

    /** @param array{pending_hours:int,confirmed_hours:int} $settings */
    private function overdue(Builder $q, string $state, array $settings): Builder
    {
        abort_unless(in_array($state, ['pending', 'confirmed'], true), 422);
        $q->where('o.status', $state);
        if ($state === 'pending') {
            return $q->where('o.created_at', '<', now()->subHours($settings['pending_hours']));
        }

        return $q->whereRaw("COALESCE((SELECT MAX(e.created_at) FROM order_events AS e WHERE e.order_id = o.id AND e.action = 'confirm'), o.created_at) < ?",
            [now()->subHours($settings['confirmed_hours'])]);
    }

    // Verified active stock at or under the threshold, explicit zero included.
    // Unknown counts and shortages are separate queues and take precedence.
    /** @param array<string,mixed> $v */
    private function low(array $v, int $threshold): bool
    {
        return $v['active'] && $v['balance'] && ! $v['issue'] && $v['balance']->shortage === 0 && $v['balance']->available <= $threshold;
    }

    /** @return array<string,int> */
    public function inventorySummary(): array
    {
        $threshold = StudioSettings::current()['low_stock'];
        $physical = $available = $reserved = $shortage = $low = $unknown = $blocked = 0;
        foreach ($this->stock() as $v) {
            $balance = $v['balance'];
            $reserved += $v['held'];
            $physical += $balance->physical ?? 0;
            $available += $v['active'] ? ($balance->available ?? 0) : 0;
            $low += (int) $this->low($v, $threshold);
            $unknown += (int) (! $balance && $v['active'] && ! $v['blocked']);
            $blocked += (int) $v['blocked'];
            $shortage += $balance->shortage ?? 0;
        }

        return compact('physical', 'available', 'reserved', 'shortage', 'low', 'unknown', 'blocked');
    }

    /** @return list<array<string,mixed>> */
    private function filtered(mixed $filter): array
    {
        abort_unless(in_array($filter, ['', 'low', 'unknown', 'shortage'], true), 422);
        $threshold = StudioSettings::current()['low_stock'];

        return array_values(array_filter($this->stock(), fn ($v) => match ($filter) {
            'low' => $this->low($v, $threshold),
            'unknown' => ! $v['blocked'] && ! $v['balance'] && $v['active'],
            'shortage' => $v['issue'],
            default => true,
        }));
    }

    // Read state is visibility only. A changed condition has a new fingerprint
    // and shows as unread again; the queue itself is never hidden.
    /** @param array<string,list<int|string>> $conditions
     * @return list<array{alert:string,count:int,fingerprint:string,read:bool}> */
    private function alerts(array $conditions): array
    {
        $reads = DB::table('alert_reads')->pluck('fingerprint', 'alert');
        $alerts = [];
        foreach ($conditions as $alert => $items) {
            if ($items) {
                $fingerprint = hash('sha256', $alert."\n".implode(',', $items));
                $alerts[] = ['alert' => $alert, 'count' => count($items), 'fingerprint' => $fingerprint, 'read' => ($reads[$alert] ?? null) === $fingerprint];
            }
        }

        return $alerts;
    }

    public static function markRead(mixed $alert, mixed $fingerprint): void
    {
        abort_unless(in_array($alert, ['pending', 'confirmed', 'low', 'shortage'], true)
            && is_string($fingerprint) && preg_match('/\A[a-f0-9]{64}\z/', $fingerprint), 422);
        $read = new self;
        $current = array_column($read->reminders($read->stock())['alerts'], 'fingerprint', 'alert');
        abort_unless(($current[$alert] ?? null) === $fingerprint, 409, 'Reminders changed. Refresh to review.');
        DB::table('alert_reads')->upsert([['alert' => $alert, 'fingerprint' => $fingerprint, 'read_at' => now()]], ['alert'], ['fingerprint', 'read_at']);
    }

    private function openCases(): Builder
    {
        return DB::table('case_tasks as c')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('case_tasks as newer')
            ->whereColumn('newer.order_id', 'c.order_id')->whereColumn('newer.case_no', 'c.case_no')->whereColumn('newer.entry', '>', 'c.entry'))
            ->whereNotIn('c.stage', ['declined', 'cancelled', 'resolved']);
    }

    /** @return array<string,mixed> */
    private function cases(mixed $page): array
    {
        abort_unless(is_int($page) && $page > 0 && $page < 10000000, 422);
        $rows = $this->openCases()->join('orders as o', 'o.id', 'c.order_id')
            ->orderByRaw('c.deadline IS NULL')->orderBy('c.deadline')->orderBy('c.order_id')->orderBy('c.case_no')
            ->offset(($page - 1) * 20)->limit(21)->get(['o.id', 'o.reference', 'c.case_no', 'c.stage', 'c.due', 'c.refund', 'c.deadline', 'c.replacement_sku']);
        $balances = Inventory::balances($rows->pluck('replacement_sku')->filter()->unique()->values()->all());
        foreach ($rows as $row) {
            $row->shortage = in_array($row->stage, ['approved', 'reserved', 'packed'], true) && $row->replacement_sku &&
                (! isset($balances[$row->replacement_sku]) || $balances[$row->replacement_sku]->shortage);
        }

        return ['caseRows' => $rows->take(20)->values(), 'more' => $rows->count() > 20, 'page' => $page];
    }

    private function pendingDeliveries(): Builder
    {
        return DB::table('parcels as p')->join('orders as o', 'o.id', 'p.order_id')
            ->leftJoin('parcel_reports as r', 'r.parcel', 'p.operation_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('parcel_reports as later')
                ->whereColumn('later.parcel', 'p.operation_id')->whereColumn('later.entry', '>', 'r.entry'))
            ->where(fn ($q) => $q->whereNull('r.gross')->orWhere('r.state', 'pending')
                ->orWhere('r.returning_units', '>', 0)->orWhere('r.missing_units', '>', 0)
                ->orWhere('r.due', '>', 0)->orWhereColumn('r.expected', '<>', 'r.gross'));
    }

    /** @return array<string,mixed> */
    private function deliveries(mixed $page): array
    {
        abort_unless(is_int($page) && $page > 0 && $page < 10000000, 422);
        $rows = $this->pendingDeliveries()->orderBy('p.handed_over_at')->orderBy('o.id')
            ->offset(($page - 1) * 20)->limit(21)->get(['o.id', 'o.reference', 'p.cod', 'p.handed_over_at', 'r.state',
                'r.returning_units', 'r.missing_units', 'r.gross', 'r.expected', 'r.due']);

        return ['parcels' => $rows->take(20)->values(), 'more' => $rows->count() > 20, 'page' => $page];
    }

    /** @return array<string,mixed> */
    private function refunds(mixed $page, mixed $overdue): array
    {
        abort_unless(is_int($page) && $page > 0 && $page < 10000000, 422);
        abort_unless(is_bool($overdue), 422);
        $rows = Ledger::queue()->when($overdue, fn ($q) => $q->where('f.due_since', '<=', now()))->join('orders as o', 'o.id', 'f.order_id')
            ->orderBy('f.due_since')->orderBy('o.id')->offset(($page - 1) * 20)->limit(21)
            ->get(['o.id', 'o.reference', 'o.status', 'f.due_since', 'f.refund_due']);

        $reviews = CorrectionJournal::pending()->join('orders as o', 'o.id', 'b.order_id')
            ->orderBy('b.created_at')->orderBy('o.id')->orderBy('b.seq')->offset(($page - 1) * 20)->limit(21)
            ->get(['o.id', 'o.reference', 'b.original', 'b.amount']);

        return ['reviews' => $reviews->take(20)->values(), 'tasks' => $rows->take(20)->values(),
            'more' => $rows->count() > 20 || $reviews->count() > 20, 'page' => $page];
    }

    /** @param array<string,mixed> $filters
     * @return array<string,mixed> */
    private function orders(array $filters, bool $home = false): array
    {
        $size = $home ? 4 : 20;
        $q = DB::table('orders as o')->join('order_revisions as r', fn ($join) => $join->on('r.order_id', 'o.id')->on('r.revision', 'o.revision'));
        foreach (['state' => 'status', 'source' => 'source'] as $key => $column) {
            $value = $filters[$key] ?? '';
            abort_unless(is_string($value) && strlen($value) < 24, 422);
            if ($value !== '') {
                $q->where('o.'.$column, $value);
            }
        }
        $overdue = $filters['overdue'] ?? false;
        abort_unless(is_bool($overdue), 422);
        if ($overdue) {
            $this->overdue($q, is_string($filters['state'] ?? null) ? $filters['state'] : '', StudioSettings::current());
        }
        $day = $filters['day'] ?? '';
        if ($day !== '') {
            abort_unless(is_string($day) && CarbonImmutable::canBeCreatedFromFormat($day, 'Y-m-d'), 422);
            $start = CarbonImmutable::parse($day, 'Asia/Dhaka')->startOfDay()->utc();
            $q->where('o.created_at', '>=', $start)->where('o.created_at', '<', $start->addDay());
        }
        $term = $filters['search'] ?? '';
        abort_unless(is_string($term) && mb_strlen($term) <= 100, 422);
        $term = trim($term);
        if ($term !== '') {
            if (preg_match('/^#?[a-fA-F0-9]{8,32}$/D', $term) && (str_starts_with($term, '#') || strlen($term) === 32 || ! preg_match('/^01\d{9}$/D', $term))) {
                $q->where('o.reference', 'like', strtolower(ltrim($term, '#')).'%');
            } elseif (($active = Lookup::active()) !== null) {
                $phone = preg_match('/^[+0-9 ()-]+$/D', $term) === 1;
                $q->join('lookup_digests as d', 'd.revision_id', 'r.id')->where('d.generation', $active['version'])
                    ->where('d.purpose', $phone ? 'phone' : 'name')
                    ->where('d.digest', $phone ? Lookup::phone($active['key'], PendingOrders::phone($term)) : Lookup::name($active['key'], $term));
            } elseif (preg_match('/^[+0-9 ()-]+$/D', $term)) {
                $q->where('r.phone_index', Snapshot::phoneKey(PendingOrders::phone($term)));
            } else {
                $q->join('order_names as n', 'n.revision_id', 'r.id')->where('n.digest', Snapshot::nameKey($term));
            }
        }
        $page = $filters['page'] ?? 1;
        abort_unless(is_int($page) && $page > 0 && $page < 10000000, 422);
        $rows = $q->orderByDesc('o.id')->offset(($page - 1) * $size)->limit($size + 1)
            ->select(['o.id', 'o.reference', 'o.status', 'o.revision', 'o.version', 'o.source', 'o.created_at', 'r.total_min', 'r.total_max', 'r.delivery_agreed'])->selectRaw(self::duplicate());
        // Home shows pieces instead of customer details, even on a shared screen.
        if ($home) {
            $rows->selectSub(DB::table('order_lines')->whereColumn('revision_id', 'r.id')->orderBy('id')->select('name')->limit(1), 'piece');
        } else {
            $rows->addSelect('r.contact');
        }
        $rows = $rows->selectSub(DB::table('financial_events')->whereColumn('order_id', 'o.id')
            ->whereIn('kind', ['receipt', 'refund', 'reverse', 'collection', 'outcome', 'case'])->selectRaw('COUNT(*)'), 'finance')
            ->selectSub(DB::table('parcel_reports')->whereColumn('order_id', 'o.id')
                ->orderByDesc('entry')->select('state')->limit(1), 'delivery_state')
            ->selectSub(DB::table('financial_events')->whereColumn('order_id', 'o.id')
                ->orderByDesc('entry')->select('refund_due')->limit(1), 'refund_due')->get();

        return ['more' => $rows->count() > $size, 'rows' => $rows->take($size)->map(function ($row) {
            $row->name = $row->piece ?? json_decode(Crypt::decryptString($row->contact), true, flags: JSON_THROW_ON_ERROR)['name'];
            unset($row->contact);

            return $row;
        })->values()];
    }

    /** @return array<string,mixed> */
    private function order(int $id): array
    {
        $order = DB::table('orders as o')->select(['id', 'reference', 'revision', 'version', 'source', 'status', 'created_at', 'payment_state'])->selectRaw(self::duplicate())->find($id) ?? abort(404);
        $r = DB::table('order_revisions')->where('order_id', $id)->where('revision', $order->revision)->firstOrFail();
        $order->contact = json_decode(Crypt::decryptString($r->contact), true, flags: JSON_THROW_ON_ERROR);
        $order->terms = array_intersect_key((array) $r, array_flip(['terms', 'zone', 'subtotal', 'delivery_agreed', 'fee_min', 'fee_max', 'total_min', 'total_max', 'pricing_version']));
        $order->price = Agreement::display($r, studio: true);
        $order->override = Agreement::overrideSummary($r);
        $order->lines = Snapshot::lines($r->id);
        $order->balance = Ledger::read($order)->studio();
        if ($order->balance['delivery']['outcome'] ?? null) {
            $order->choices = $this->stock(sale: true);
            $order->replacementBalances = Inventory::balances(array_values(array_filter(array_column(array_column($order->balance['cases'], 'line'), 'sku_id'))));
        }
        $order->finance = $order->balance['version'];
        $order->balances = Inventory::balances(array_keys(Snapshot::quantities($order->lines)));
        $order->events = DB::table('order_events')->where('order_id', $id)->orderByDesc('version')
            ->get(['action', 'tracking', 'revision', 'created_at'])->map(function ($event) {
                if ($event->tracking !== null) {
                    $event->tracking = Crypt::decryptString($event->tracking);
                }

                return $event;
            });
        $order->tracking = $order->events->firstWhere('tracking', '!=', null)?->tracking;
        $parcel = DB::table('parcels')->where('order_id', $id)->first(['cod', 'exception']);
        $order->cod = $parcel->cod ?? null;
        $order->exception = isset($parcel->exception) ? Crypt::decryptString($parcel->exception) : null;
        $credential = DB::table('guest_credentials')->where('order_id', $id)->firstOrFail(['epoch', 'expires_at', 'restore_epoch', 'revoked_at']);
        $order->epoch = $credential->epoch;
        $order->linkActive = ! $credential->revoked_at && $credential->restore_epoch === GuestAccess::restoreEpoch()
            && (! $credential->expires_at || now()->lt($credential->expires_at));
        $order->links = DB::table('link_events')->where('order_id', $id)->orderByDesc('id')->get(['action', 'created_at', 'contact_verified']);

        return ['order' => $order];
    }

    /** @return list<array<string,mixed>> */
    private function stock(?int $id = null, bool $sale = false): array
    {
        $q = DB::table('skus as s')->join('products as p', 'p.id', 's.product_id')
            ->leftJoin('editions as e', 'e.id', 'p.published')->leftJoin('verified_stock as v', 'v.sku_id', 's.id')
            ->orderBy('p.id')->orderBy('s.id');
        if ($id !== null) {
            $q->where('s.id', $id);
        }
        if ($sale) {
            $q->where('p.archived', false)->whereNotNull('e.id');
        }
        $rows = $q->get(['s.id', 's.product_id', 's.combination', 'p.revision', 'p.draft', 'p.archived', 'e.content', 'e.price', 'v.independent']);
        $balances = Inventory::balances($rows->pluck('id')->all());
        $reserved = DB::table('reservations')->whereIn('sku_id', $rows->pluck('id'))->groupBy('sku_id')
            ->selectRaw('sku_id, SUM(quantity) as units')->pluck('units', 'sku_id');
        $replacements = DB::table('replacement_holds')->whereIn('sku_id', $rows->pluck('id'))->groupBy('sku_id')
            ->selectRaw('sku_id, SUM(quantity) as units')->pluck('units', 'sku_id');
        $result = [];
        foreach ($rows as $row) {
            $sku = $row->id;
            $variant = null;
            $active = false;
            foreach (array_filter([$row->content, $sale ? null : $row->draft]) as $json) {
                $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                if (! in_array($data['kind'] ?? null, ['single', 'set'], true)) {
                    continue;
                }
                foreach ($data['variants'] as $v) {
                    if (($v['id'] ?? null) === $sku && Piece::combination($v['size'] ?? null, $v['colour'] ?? null, $data['kind']) === $row->combination) {
                        $variant = $v;
                        $active = ! $row->archived;
                        break 2;
                    }
                }
            }
            $held = (int) ($reserved[$sku] ?? 0) + (int) ($replacements[$sku] ?? 0);
            $balance = $balances[$sku] ?? null;
            if (! $variant) {
                if ($sale || (! $held && ! $balance && $row->independent === null)) {
                    continue;
                }
                $old = DB::table('order_lines')->where('sku_id', $sku)->orderByDesc('id')->first(['name', 'kind', 'size', 'colour']);
                $variant = (array) $old;
                $data = $old ? $variant : json_decode($row->draft, true, flags: JSON_THROW_ON_ERROR);
            }
            $blocked = ! $balance && ($held > 0 || $row->independent !== null);
            $result[] = ['sku' => $sku, 'price' => $row->price, 'product' => $row->product_id, 'product_revision' => $row->revision,
                'collection' => $data['collection'] ?? null, 'name' => $data['name'], 'kind' => $data['kind'] ?? null, 'size' => $variant['size'] ?? null, 'colour' => $variant['colour'] ?? null,
                'active' => $active, 'balance' => $balance, 'held' => $held, 'blocked' => $blocked,
                'issue' => $held > 0 && ($blocked || $balance?->shortage > 0)];
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private function item(int $id): array
    {
        $item = $this->stock($id)[0] ?? abort(404);
        $item['commitments'] = DB::table('reservations as r')->join('orders as o', 'o.id', 'r.order_id')
            ->where('r.sku_id', $id)->orderBy('o.id')->get(['o.id', 'o.reference', 'o.status', 'r.quantity']);
        $item['commitments'] = $item['commitments']->concat(DB::table('replacement_holds as r')->join('orders as o', 'o.id', 'r.order_id')
            ->where('r.sku_id', $id)->selectRaw("o.id,o.reference,'replacement' as status,r.quantity")->get());
        $item['events'] = DB::table('stock_events as e')->leftJoin('parcels as p', 'p.operation_id', 'e.operation_id')
            ->leftJoin('parcel_reports as a', 'a.operation_id', 'e.operation_id')
            ->where('e.sku_id', $id)->orderByDesc('e.revision')->get(['e.action', 'e.physical', 'e.previous', 'e.note', 'e.created_at', DB::raw('COALESCE(p.order_id,a.order_id) AS order_id')]);

        return ['item' => $item];
    }
}
