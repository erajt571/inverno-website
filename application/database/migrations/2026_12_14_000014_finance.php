<?php

use App\Integrity\Definition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Offline MySQL 8.4. One atomic CREATE, then resumable immutable guards.
    public const TABLE = <<<'SQL'
CREATE TABLE `financial_events` (
  `order_id` bigint unsigned NOT NULL,
  `entry` int unsigned NOT NULL,
  `revision` int unsigned NOT NULL,
  `operation_id` char(64) NOT NULL,
  `kind` varchar(12) NOT NULL,
  `amount` bigint DEFAULT NULL,
  `allocation` longtext NOT NULL,
  `original` int unsigned DEFAULT NULL,
  `method` varchar(12) DEFAULT NULL,
  `proof` text,
  `actor` varchar(32) NOT NULL,
  `epoch` bigint unsigned DEFAULT NULL,
  `exact_agreed` tinyint(1) NOT NULL,
  `refund_due` bigint NOT NULL,
  `due_since` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  PRIMARY KEY (`order_id`,`entry`),
  UNIQUE KEY `financial_operation` (`operation_id`),
  KEY `financial_revision` (`order_id`,`revision`),
  KEY `financial_original` (`order_id`,`original`),
  KEY `financial_queue` (`due_since`,`order_id`),
  CONSTRAINT `financial_operation` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `financial_original` FOREIGN KEY (`order_id`, `original`) REFERENCES `financial_events` (`order_id`, `entry`),
  CONSTRAINT `financial_revision` FOREIGN KEY (`order_id`, `revision`) REFERENCES `order_seals` (`order_id`, `revision`),
  CONSTRAINT `financial_kind` CHECK (((`kind` in (_utf8mb4'terms',_utf8mb4'cancel',_utf8mb4'parcel',_utf8mb4'receipt',_utf8mb4'refund',_utf8mb4'reverse')) and ((`kind` = _utf8mb4'terms') or (`amount` is not null)) and ((`amount` is null) or (`amount` between 0 and 9007199254740991)) and ((`kind` in (_utf8mb4'terms',_utf8mb4'cancel',_utf8mb4'parcel')) or (`amount` > 0)) and (((`kind` = _utf8mb4'reverse') and (`original` < `entry`) and (`original` is not null)) or ((`kind` <> _utf8mb4'reverse') and (`original` is null))))),
  CONSTRAINT `financial_method` CHECK ((((`kind` in (_utf8mb4'receipt',_utf8mb4'refund')) and (`method` is not null) and (`method` in (_utf8mb4'cash',_utf8mb4'bank',_utf8mb4'bkash',_utf8mb4'other'))) or ((`kind` not in (_utf8mb4'receipt',_utf8mb4'refund')) and (`method` is null)))),
  CONSTRAINT `financial_values` CHECK (((`entry` > 0) and json_valid(`allocation`) and (`exact_agreed` in (0,1)) and (((`refund_due` = 0) and (`due_since` is null)) or ((`refund_due` > 0) and (`due_since` is not null)))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    public const GUARD = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable financial history'";

    public const SOURCE = <<<'SQL'
BEGIN
    IF NEW.kind IN ('receipt','refund','reverse') THEN
        IF NOT EXISTS (SELECT 1 FROM operations p JOIN orders o ON o.id=NEW.order_id
            JOIN users u ON u.id=1 AND u.epoch=NEW.epoch
            WHERE p.id=NEW.operation_id AND p.action='order.change' AND p.result IS NULL
            AND o.revision=NEW.revision AND o.payment_state='none' AND NEW.actor='owner:1'
            AND (o.status IN ('pending','confirmed','packed') OR
                (o.status='cancelled' AND NEW.kind IN ('refund','reverse')))) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid payment source';
        END IF;
    ELSEIF NOT EXISTS (SELECT 1 FROM order_revisions r WHERE NEW.kind='terms'
        AND r.order_id=NEW.order_id AND r.revision=NEW.revision AND r.operation_id=NEW.operation_id
        AND NEW.amount <=> IF(r.delivery_agreed, r.total_max, NULL))
        AND NOT EXISTS (SELECT 1 FROM order_events e WHERE e.order_id=NEW.order_id
        AND e.revision=NEW.revision AND e.operation_id=NEW.operation_id AND
        ((NEW.kind='cancel' AND e.action='cancel' AND NEW.amount=0) OR
         (NEW.kind='parcel' AND e.action='dispatch' AND EXISTS
          (SELECT 1 FROM parcels t WHERE t.operation_id=e.operation_id AND t.cod=NEW.amount)))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid obligation source';
    END IF;
END
SQL;

    public function up(): void
    {
        $exists = Schema::hasTable('financial_events');
        if ($exists) {
            $this->verify();
        }
        $guards = ['INSERT' => self::SOURCE, 'UPDATE' => self::GUARD, 'DELETE' => self::GUARD];
        foreach (DB::select("SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
            AND (EVENT_OBJECT_TABLE='financial_events' OR TRIGGER_NAME IN ('finance_INSERT','finance_UPDATE','finance_DELETE'))") as $row) {
            $verb = $row->EVENT_MANIPULATION;
            if ($row->EVENT_OBJECT_TABLE !== 'financial_events' || ! isset($guards[$verb])
                || $row->TRIGGER_NAME !== "finance_$verb" || $row->ACTION_TIMING !== 'BEFORE'
                || $row->ACTION_STATEMENT !== $guards[$verb]) {
                throw new RuntimeException('Unexpected financial trigger.');
            }
            unset($guards[$verb]);
        }

        // Never infer the absence of receipts from a missing table alone.
        $this->legacy($exists, false);
        if (! $exists) {
            DB::statement(self::TABLE);
            $this->verify();
        }
        foreach ($guards as $verb => $definition) {
            DB::unprepared("CREATE TRIGGER finance_$verb BEFORE $verb ON financial_events FOR EACH ROW ".$definition);
        }
        DB::transaction(fn () => $this->legacy(true, true));
    }

    private function verify(): void
    {
        if (Definition::of('financial_events') !== self::TABLE) {
            throw new RuntimeException('Unexpected financial_events definition.');
        }
    }

    private function legacy(bool $exists, bool $write): void
    {
        if (DB::table('outbox')->where('topic', 'like', 'finance.%')->exists()
            || DB::selectOne('SELECT r.id FROM order_revisions r LEFT JOIN operations p ON p.id=r.operation_id
                WHERE p.result IS NULL OR p.action<>IF(r.revision=1,"order.pending","order.change") LIMIT 1')
            || DB::selectOne('SELECT l.id FROM order_lines l LEFT JOIN skus s ON s.id=l.sku_id
                LEFT JOIN editions e ON e.id=l.edition_id WHERE e.id IS NULL OR s.id IS NULL
                OR s.product_id<>e.product_id OR l.unit_price<>e.price LIMIT 1')) {
            throw new RuntimeException('Financial activity already exists. Reconcile before migration.');
        }
        DB::table('orders')->chunkById(100, function ($orders) use ($exists, $write) {
            foreach ($orders as $order) {
                $this->upgrade($order, $exists, $write);
            }
        });
    }

    // Frozen P3-only replay. No application service, later allocation policy
    // or later delivery event can change the bytes produced by this migration.
    private function upgrade(object $order, bool $exists, bool $write): void
    {
        abort_unless($order->payment_state === 'none' && $order->status !== 'building'
            && DB::table('order_revisions')->where('order_id', $order->id)->count() === $order->revision,
            409, 'Payment review required');
        $rows = $exists ? DB::table('financial_events')->where('order_id', $order->id)->orderBy('entry')->get()->all() : [];
        $facts = self::history($order);
        abort_unless(count($rows) <= count($facts), 409, 'Payment review required');
        $total = null;
        foreach ($facts as $i => $fact) {
            if ($fact['kind'] === 'terms') {
                $total = $fact['amount'];
            } elseif ($fact['kind'] === 'parcel') {
                abort_unless($total !== null && $total === $fact['amount'] && $total % 100 === 0, 409, 'Payment review required');
                $fact['allocation'] = ['version' => 1, 'receipts' => []];
            }
            $fact['allocation'] = json_encode($fact['allocation'] ?? [], JSON_THROW_ON_ERROR);
            $expected = $fact + ['order_id' => $order->id, 'entry' => $i + 1, 'original' => null, 'method' => null,
                'proof' => null, 'exact_agreed' => 0, 'refund_due' => 0, 'due_since' => null];
            if (! isset($rows[$i]) && $write) {
                DB::table('financial_events')->insert($expected);
                $rows[$i] = DB::table('financial_events')->where('order_id', $order->id)->where('entry', $i + 1)->firstOrFail();
            }
            if (isset($rows[$i])) {
                $stored = (array) $rows[$i];
                ksort($expected);
                ksort($stored);
                abort_unless($expected === $stored, 409, 'Payment review required');
            }
        }
    }

    /** @return list<array<string,mixed>> */
    private static function history(object $order): array
    {
        $revisions = DB::table('order_revisions as r')->join('order_seals as s', fn ($join) => $join
            ->on('r.order_id', 's.order_id')->on('r.revision', 's.revision'))
            ->where('r.order_id', $order->id)->orderBy('r.revision')
            ->get(['r.id', 'r.revision', 'r.pricing_version', 'r.operation_id', 'r.agreed_at', 'r.subtotal',
                'r.total_min', 'r.total_max', 'r.fee_min', 'r.fee_max', 'r.delivery_agreed', 's.line_count']);
        $lines = DB::table('order_lines')->whereIn('revision_id', $revisions->pluck('id'))->orderBy('id')
            ->get(['id', 'revision_id', 'quantity', 'unit_price', 'line_total'])->groupBy('revision_id');
        $events = DB::table('order_events')->where('order_id', $order->id)->orderBy('version')
            ->get(['revision', 'action', 'status', 'operation_id', 'actor', 'epoch', 'created_at']);
        $edits = $events->where('action', 'edit')->keyBy('revision');
        abort_unless($order->revision === $revisions->count() && $order->revision > 0
            && $order->revision === $edits->count() + 1 && $order->version === $events->count() + 1
            && ($events->last()->status ?? 'pending') === $order->status, 409, 'Payment review required');

        $facts = [];
        foreach ($revisions as $r) {
            $edit = $edits->get($r->revision);
            abort_unless($r->revision === count($facts) + 1 && $r->pricing_version === 'bdt-whole-v1'
                && ($r->revision === 1 || $edit?->operation_id === $r->operation_id)
                && $r->total_max <= 9007199254740991 && $r->line_count > 0, 409, 'Payment review required');
            $net = [];
            $subtotal = 0;
            foreach ($lines->get($r->id, []) as $line) {
                abort_unless($line->line_total > 0 && $line->line_total <= 9007199254740991 - $subtotal
                    && $line->line_total === $line->quantity * $line->unit_price, 409, 'Payment review required');
                $net[$line->id] = $line->line_total;
                $subtotal += $line->line_total;
            }
            abort_unless(count($net) === $r->line_count && $subtotal === $r->subtotal
                && $r->total_max === $subtotal + $r->fee_max && $r->total_min === $subtotal + $r->fee_min
                && (! $r->delivery_agreed || $r->total_min === $r->total_max), 409, 'Payment review required');
            $facts[] = ['kind' => 'terms', 'revision' => $r->revision, 'operation_id' => $r->operation_id,
                'actor' => $edit->actor ?? $order->source, 'epoch' => $edit->epoch ?? null, 'created_at' => $r->agreed_at,
                'amount' => $r->delivery_agreed ? $r->total_max : null,
                'allocation' => ['version' => 1, 'lines' => $net, 'delivery' => $r->delivery_agreed ? $r->fee_max : null]];
        }
        $parcel = DB::table('parcels')->where('order_id', $order->id)->first(['revision', 'operation_id', 'cod']);
        $closing = $events->whereIn('action', ['cancel', 'dispatch']);
        $closed = in_array($order->status, ['cancelled', 'dispatched'], true);
        abort_unless(($parcel !== null) === ($order->status === 'dispatched') && $closing->count() === (int) $closed
            && (in_array($order->status, ['pending', 'cancelled'], true) || $revisions->last()->delivery_agreed),
            409, 'Payment review required');
        if ($closed) {
            $event = $closing->first();
            abort_unless($event->revision === $order->revision && $event->status === $order->status
                && ($parcel ? $event->action === 'dispatch' && $parcel->revision === $event->revision
                    && $parcel->operation_id === $event->operation_id : $event->action === 'cancel'), 409, 'Payment review required');
            $facts[] = ['kind' => $parcel ? 'parcel' : 'cancel', 'revision' => $event->revision,
                'operation_id' => $event->operation_id, 'actor' => $event->actor, 'epoch' => $event->epoch,
                'amount' => $parcel->cod ?? 0, 'created_at' => $event->created_at];
        }

        return $facts;
    }

    public function down(): void
    {
        $this->verify();
        if (DB::table('orders')->exists() || DB::table('financial_events')->exists()) {
            throw new RuntimeException('Refusing to discard financial history.');
        }
        Schema::drop('financial_events');
    }
};
