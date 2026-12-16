<?php

declare(strict_types=1);

namespace App\Finance;

use App\Inventory\Balance;
use App\Orders\Selection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Live effects only. Replay reads sealed facts without touching today's stock.
final readonly class CaseStock
{
    private function __construct(private int $id, private Selection $selection) {}

    /** @param array<string,mixed> $input */
    public static function lock(array $input): self
    {
        $id = DB::table('orders')->where('reference', $input['reference'])->value('id');
        abort_unless($id, 409, 'Stale order');
        $ids = DB::table('order_lines as l')->join('order_revisions as r', 'r.id', 'l.revision_id')
            ->where('r.order_id', $id)->where('r.revision', $input['revision'])->pluck('l.sku_id')
            ->merge(DB::table('case_tasks')->where('order_id', $id)->whereNotNull('replacement_sku')->distinct()->pluck('replacement_sku'));
        if (Schema::hasTable('case_origins')) {
            $ids = $ids->merge(DB::table('case_origins')->where('order_id', $id)->distinct()->pluck('sku_id'));
        }
        $payload = $input['payload'] ?? null;
        abort_unless(is_array($payload), 422);
        if (is_int($payload['sku'] ?? null)) {
            $ids->push($payload['sku']);
        }
        if (is_array($payload['origin'] ?? null) && is_int($payload['origin']['sku_id'] ?? null) && $payload['origin']['sku_id'] > 0) {
            $ids->push($payload['origin']['sku_id']);
        }
        foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $item) {
            if (is_int($item['actual_sku'] ?? null)) {
                $ids->push($item['actual_sku']);
            }
        }

        return new self($id, Selection::lock($ids->unique()->sort()->values()->all()));
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public function prepare(array $input, bool $preview = false): array
    {
        $step = $input['step'] ?? null;
        $number = $input['case_no'] ?? null;
        $p = $input['payload'];
        if ($preview) {
            abort_unless($step === 'approve', 422);
        }
        $fields = match ($step) {
            'request' => ['source', 'reason', 'items', 'received_at', 'requested_at', 'origin'],
            'approve' => ['treatment', 'agreed', 'fee', 'sku', 'quantity', 'price', 'exception', 'fingerprint'],
            'receive','receive_back' => ['items'],
            'inspect','inspect_back' => ['items', 'received', 'approved'],
            'finalize','release' => ['agreed'],
            'dispatch' => ['tracking', 'handed_over', 'cod', 'exact_agreed'],
            'tracking' => ['tracking'],
            'outcome' => ['day', 'fee', 'lines', 'agreed', 'previous', 'reason'],
            'collection' => ['amount', 'previous', 'reason', 'withdraw'],
            'pack','cancel','decline','resolve' => [],
            default => abort(422),
        };
        abort_unless(($step === 'request' ? $number === null : is_int($number) && $number > 0)
            && array_diff(array_keys($p), $fields) === [], 422);
        foreach (['agreed', 'received', 'approved', 'exception', 'handed_over', 'exact_agreed', 'withdraw'] as $field) {
            abort_if(array_key_exists($field, $p) && ! is_bool($p[$field]), 422);
        }
        if ($step === 'request' && array_key_exists('origin', $p)) {
            $p['origin'] = CaseOrigin::validateInput($p['origin'], $this->id);
            abort_unless(($p['source'] ?? null) === 'accepted', 422, 'Check return source');
        }
        if ($step === 'approve' && array_key_exists('fingerprint', $p)) {
            abort_unless(is_string($p['fingerprint']) && preg_match('/\A[a-f0-9]{64}\z/', $p['fingerprint']), 422);
        }
        abort_if($step === 'approve' && ! isset($p['sku']) && (isset($p['price']) || isset($p['quantity'])), 422);
        if ($step === 'approve' && isset($p['sku'])) {
            abort_unless(is_int($p['sku']) && is_int($p['quantity'] ?? null) && $p['quantity'] > 0 && $p['quantity'] <= 9999, 422);
            $line = $this->selection->sale($p['sku'], $p['quantity']);
            abort_unless(($p['price'] ?? null) === $line['unit_price'] && $line['line_total'] <= Funds::MAX, 409, 'Review changed terms');
            $p['line'] = $line;
        }
        if (in_array($step, ['dispatch', 'tracking'], true)) {
            abort_unless(is_string($p['tracking'] ?? null) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/', $p['tracking']), 422, 'Check tracking identifier');
            $p['tracking'] = Crypt::encryptString($p['tracking']);
        }

        return ['step' => $step, 'case_no' => $number, 'payload' => $p];
    }

    /** @param array<string,mixed> $case
     * @param array<int,int> $restock */
    public function apply(string $step, array $case, array $restock, string $op, int $epoch): void
    {
        $hold = DB::table('replacement_holds')->where('order_id', $this->id)->where('case_no', $case['number']);
        $line = $case['line'];
        if ($step === 'approve' && $line) {
            $hold->insert(['sku_id' => $line['sku_id'], 'order_id' => $this->id, 'case_no' => $case['number'], 'quantity' => $line['quantity']]);
        }
        if ($line && in_array($step, ['cancel', 'release', 'pack', 'dispatch'], true)) {
            $row = $hold->lockForUpdate()->first();
            $sku = $line['sku_id'];
            abort_unless($row && $row->sku_id === $sku && $row->quantity === $line['quantity'], 409, 'Reservation mismatch');
            if (in_array($step, ['pack', 'dispatch'], true)) {
                $this->selection->verifyIdentity([$line]);
                $b = $this->selection->balances[$sku] ?? null;
                abort_unless($b && $b->shortage === 0 && $b->reserved >= $row->quantity, 409, 'Stock shortage or unverified mapping');
                if ($step === 'dispatch') {
                    $this->movement($sku, -$row->quantity, $op, $epoch);
                }
            }
            if ($step !== 'pack') {
                abort_unless($hold->delete() === 1, 409, 'Reservation mismatch');
            }
        }
        ksort($restock);
        foreach ($restock as $sku => $quantity) {
            $this->movement($sku, $quantity, $op, $epoch);
        }
    }

    private function movement(int $sku, int $delta, string $op, int $epoch): void
    {
        $balance = $this->selection->balances[$sku] ?? null;
        abort_unless($balance && $balance->revision < Balance::MAX && $balance->physical + $delta >= 0
            && $balance->physical + $delta <= Balance::MAX, 409, 'Stock shortage or unverified mapping');
        abort_unless(DB::table('verified_stock')->where('sku_id', $sku)->where('revision', $balance->revision)
            ->increment('revision') === 1, 409);
        DB::table('stock_events')->insert(['operation_id' => $op, 'actor' => 'owner:1', 'epoch' => $epoch,
            'action' => $delta > 0 ? 'restock' : 'dispatch', 'sku_id' => $sku,
            'product_revision' => $this->selection->productRevision($sku), 'revision' => $balance->revision + 1,
            'previous' => $balance->physical, 'physical' => $balance->physical + $delta]);
    }
}
