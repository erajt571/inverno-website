<?php

declare(strict_types=1);

namespace App\Finance;

use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\NetPrice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

// Replayed from the same immutable order stream as receipts and parcel reports.
// A case number is its request entry. A replacement parcel is its handover entry.
final class CaseBook
{
    /** @var array<int,array<string,mixed>> */
    public array $cases = [];

    /** @var array<int,Delivery> */
    private array $shipments = [];

    /** @var array<int,list<array<string,mixed>>> */
    private array $history = [];

    /** @var array<int,int> */
    public array $restock = [];

    public private(set) int $originalDue = 0;

    /** @var array<int,object> */
    private array $original;

    /** @var array<int,array{amount:int,deadline:string}> */
    private array $refunds = [];

    /** @var array<int,int> */
    private array $refundLinks = [];

    public function __construct(private int $id, private Delivery $delivery, private int $originalTotal)
    {
        $this->original = DB::table('parcels as p')->join('order_revisions as r', fn ($j) => $j->on('r.order_id', 'p.order_id')->on('r.revision', 'p.revision'))
            ->join('order_lines as l', 'l.revision_id', 'r.id')->where('p.order_id', $id)
            ->get(['l.id', 'l.sku_id', 'l.quantity', 'l.line_total'])->keyBy('id')->all();
    }

    public function committed(): bool
    {
        foreach ($this->cases as $c) {
            if (! in_array($c['stage'], ['declined', 'cancelled'], true)) {
                return true;
            }
        }

        return false;
    }

    public function resetTotal(int $total): void
    {
        abort_if($this->committed(), 409, 'Case depends on outcome');
        $this->originalTotal = $total;
    }

    /** @return array<int,array<string,int>> */
    public function eligible(): array
    {
        $left = [];
        foreach ($this->delivery->status()['lines'] as $line) {
            $left[$line['line']] = array_intersect_key($line, array_flip(['accepted', 'returning', 'missing']));
        }
        foreach ($this->cases as $case) {
            if (! in_array($case['stage'], ['declined', 'cancelled'], true)) {
                foreach ($case['items'] as $line => $item) {
                    $left[$line][$case['source']] -= $item['quantity'];
                }
            }
        }

        return $left;
    }

    // Reserve the lowest still-free ordinal ranges. Cancelling an earlier
    // claim frees its holes without renumbering another open case's units.
    /** @return list<array{int,int}> */
    private function ranges(int $id, string $source, int $qty): array
    {
        $line = array_column($this->delivery->status()['lines'], null, 'line')[$id];
        $start = match ($source) {
            'accepted' => 0,
            'returning' => $line['accepted'],
            default => $line['accepted'] + $line['returning'],
        };
        $used = [$start + $line[$source] => 0];
        foreach ($this->cases as $case) {
            if ($case['source'] === $source && ! in_array($case['stage'], ['cancelled', 'declined'], true)) {
                foreach ($case['items'][$id]['ranges'] ?? [] as [$offset,$length]) {
                    $used[$offset] = $length;
                }
            }
        }
        ksort($used, SORT_NUMERIC);
        $ranges = [];
        foreach ($used as $offset => $length) {
            $take = min($qty, $offset - $start);
            if ($take > 0) {
                $ranges[] = [$start, $take];
                $qty -= $take;
            }
            $start = $offset + $length;
        }
        abort_unless($qty === 0, 409, 'Check unit history');

        return $ranges;
    }

    private static function time(mixed $date, string $now): CarbonImmutable
    {
        abort_unless(is_string($date) && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}\z/', $date), 422, 'Check case dates');
        $local = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $date, 'Asia/Dhaka');
        abort_unless($local && $local->format('Y-m-d\TH:i') === $date && $local->utc()->format('Y-m-d H:i:s') <= $now, 422, 'Check case dates');

        return $local->utc();
    }

    /** @param array<string,mixed> $p */
    private function request(array $p, int $entry, string $now): void
    {
        $source = $p['source'] ?? null;
        $reason = $p['reason'] ?? null;
        $original = $this->delivery->status();
        abort_unless($this->delivery->outcome && in_array($source, ['accepted', 'returning', 'missing'], true)
            && in_array($reason, $source === 'accepted' ? ['mind', 'fit', 'wrong', 'defect'] : ['refused', 'transit', 'wrong', 'defect'], true), 422, 'Check return request');
        $received = self::time($p['received_at'] ?? null, $now);
        $requested = self::time($p['requested_at'] ?? null, $now);
        abort_unless($received <= $requested && $received->setTimezone('Asia/Dhaka')->toDateString() === $original['day'], 422, 'Check case dates');
        $until = $received->addHours(72);
        $left = $this->eligible();
        $items = [];
        $credit = 0;
        abort_unless(is_array($p['items'] ?? null) && array_is_list($p['items']) && $p['items'] !== [], 422);
        foreach ($p['items'] as $item) {
            $id = $item['line'] ?? null;
            $qty = $item['quantity'] ?? null;
            abort_unless(is_array($item) && count($item) === 2 && is_int($id) && is_int($qty) && $qty > 0 && ! isset($items[$id])
                && $qty <= ($left[$id][$source] ?? 0), 409, 'Quantity already claimed');
            $line = $this->original[$id];
            $claim = self::item($id, $line->sku_id, $qty);
            $run = $this->delivery->units[$id] ?? null;
            $value = 0;
            if ($run) {
                $claim['ranges'] = $this->ranges($id, $source, $qty);
                if ($this->delivery->advancedPricing) {
                    $details = [];
                    foreach ($claim['ranges'] as [$offset, $length]) {
                        foreach (AdvancedPrice::unitDetails($run, $offset, $length) as $seg) {
                            $details[] = $seg;
                        }
                    }
                    $claim['unit_details'] = $details;
                }
                if ($source === 'accepted') {
                    if ($this->delivery->advancedPricing) {
                        $value = AdvancedPrice::sliceRanges($run, $claim['ranges']);
                    } else {
                        foreach ($claim['ranges'] as [$offset, $length]) {
                            $value += NetPrice::slice($run, $offset, $length);
                        }
                    }
                }
            } elseif ($source === 'accepted') {
                $value = intdiv($line->line_total, $line->quantity) * $qty;
            }
            $credit += $value;
            $items[$id] = $claim + ['credit' => $value];
        }
        $this->cases[$entry] = ['number' => $entry, 'stage' => 'requested', 'reason' => $reason, 'source' => $source, 'items' => $items,
            'credit' => $credit, 'fee' => 0, 'line' => null, 'charge' => 0, 'approved_at' => null, 'released' => false, 'shipment' => null,
            'sent_at' => null, 'tracking' => null, 'cod' => null, 'back' => [], 'due' => 0, 'received_at' => $received->toDateTimeString(),
            'requested_at' => $requested->toDateTimeString(), 'window' => $until->toDateTimeString(),
            'late' => $source === 'accepted' && $requested > $until, 'exception' => false];
    }

    /** @return array<string,int> */
    private static function item(int $line, int $sku, int $quantity): array
    {
        return compact('line', 'sku', 'quantity') + ['received' => 0, 'sellable' => 0, 'damaged' => 0, 'lost' => 0];
    }

    /** @param array<int,array<string,int>> $items */
    private static function complete(array $items): bool
    {
        foreach ($items as $item) {
            if ($item['quantity'] !== $item['sellable'] + $item['damaged'] + $item['lost']) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int,array<string,int>> $items
     * @param array<string,mixed> $p */
    private function disposition(array &$items, array $p, bool $inspect, bool $wrong): void
    {
        abort_unless(is_array($p['items'] ?? null) && array_is_list($p['items']) && $p['items'] !== [], 422);
        $seen = [];
        foreach ($p['items'] as $part) {
            $line = $part['line'] ?? null;
            abort_unless(is_int($line) && isset($items[$line]) && ! isset($seen[$line]), 409, 'Check inspection');
            $seen[$line] = true;
            $item = &$items[$line];
            $waiting = $item['quantity'] - $item['lost'] - $item['received'];
            if (! $inspect) {
                $qty = $part['quantity'] ?? null;
                abort_unless(count($part) === 2 && is_int($qty) && $qty > 0 && $qty <= $waiting, 409, 'Check inspection');
                $item['received'] += $qty;

                continue;
            }
            abort_if(array_diff(array_keys($part), ['line', 'sellable', 'damaged', 'lost', 'actual_sku']) !== [], 422);
            foreach (['sellable', 'damaged', 'lost'] as $key) {
                abort_unless(is_int($part[$key] ?? null) && $part[$key] >= 0 && $part[$key] <= $item['quantity'], 422, 'Check inspection');
            }
            $checked = $part['sellable'] + $part['damaged'];
            $receive = ($p['received'] ?? false) === true ? $checked : 0;
            abort_unless($part['lost'] + $checked > 0 && $waiting >= $part['lost'] + $receive
                && $checked <= $receive + $item['received'] - $item['sellable'] - $item['damaged'], 409, 'Check inspection');
            $item['received'] += $receive;
            foreach (['sellable', 'damaged', 'lost'] as $key) {
                $item[$key] += $part[$key];
            }
            if ($part['sellable']) {
                $sku = $wrong ? ($part['actual_sku'] ?? null) : $item['sku'];
                abort_unless(is_int($sku) && $sku > 0 && ($wrong || ! isset($part['actual_sku'])), 422, 'Verify returned SKU');
                $this->restock[$sku] = ($this->restock[$sku] ?? 0) + $part['sellable'];
            }
        }
        unset($item);
    }

    /** @param array<string,mixed> $details
     * @return array<int,int> */
    public function apply(array $details, int $entry, string $now, Funds $funds): array
    {
        $this->restock = [];
        $step = $details['step'];
        $p = $details['payload'];
        $number = $details['case_no'];
        $this->history[$number ?? $entry][] = ['step' => $step, 'created_at' => $now,
            'gross' => $step === 'collection' ? ($p['amount'] ?? null) : null];
        if ($step === 'request') {
            $this->request($p, $entry, $now);

            return [];
        }
        abort_unless(isset($this->cases[$number]), 409, 'Check case stage');
        $c = &$this->cases[$number];
        $stage = $c['stage'];
        $free = in_array($c['reason'], ['wrong', 'defect'], true);
        $agreed = ($p['agreed'] ?? false) === true;
        $parts = [];
        if ($step === 'decline' && $stage === 'requested') {
            $c['stage'] = 'declined';
        } elseif ($step === 'approve' && $stage === 'requested') {
            $fee = $p['fee'] ?? null;
            abort_unless($agreed && is_int($fee) && $fee >= 0 && $fee <= Funds::MAX && $fee % 100 === 0
                && (! $free || $fee === 0), 422, 'Agree case charges');
            abort_if($c['late'] && ($p['exception'] ?? null) !== true, 422, 'Review rights');
            if ($c['source'] === 'accepted' && $this->delivery->units) {
                abort_unless(($p['treatment'] ?? null) === 'original_net', 422, 'Review original promotional credit');
                $c['treatment'] = 'original_net';
            }
            $c['exception'] = $c['late'];
            $c['fee'] = $fee;
            $c['line'] = $p['line'] ?? null;
            abort_unless(($c['line']['line_total'] ?? 0) <= Funds::MAX - $fee, 422, 'Check amount');
            $c['stage'] = 'approved';
        } elseif ($step === 'cancel' && in_array($stage, ['requested', 'approved'], true)) {
            foreach ($c['items'] as $item) {
                abort_if($item['received'] || $item['lost'], 409, 'Check case stage');
            }
            $c['stage'] = 'cancelled';
        } elseif (in_array($step, ['receive', 'inspect'], true) && $stage === 'approved') {
            $this->disposition($c['items'], $p, $step === 'inspect', $c['reason'] === 'wrong');
            if (($p['approved'] ?? false) === true) {
                $this->finalize($c, $now);
            }
        } elseif ($step === 'finalize' && $stage === 'approved' && $agreed) {
            $this->finalize($c, $now);
        } elseif ($step === 'release' && in_array($stage, ['reserved', 'packed'], true) && $agreed) {
            $c['released'] = true;
            $c['charge'] = $c['fee'] = 0;
            $c['stage'] = 'review';
            $c['approved_at'] = $now;
        } elseif ($step === 'pack' && $stage === 'reserved') {
            $c['stage'] = 'packed';
        } elseif ($step === 'dispatch' && $stage === 'packed') {
            abort_unless($this->delivery->gross !== null && ($p['handed_over'] ?? false) === true
                && ($p['cod'] ?? null) === $c['due'] && ($c['due'] % 100 === 0 || ($p['exact_agreed'] ?? false) === true), 409, 'Check replacement COD');
            $c['sent_at'] = $now;
            $c['shipment'] = $entry;
            $c['cod'] = $c['due'];
            $c['tracking'] = $p['tracking'];
            $c['stage'] = 'shipped';
            $this->shipments[$number] = new Delivery($this->id, $entry, $c);
        } elseif ($step === 'tracking' && $stage === 'shipped') {
            $c['tracking'] = $p['tracking'];
        } elseif ($step === 'outcome' && $stage === 'shipped') {
            foreach ($c['back'] as $item) {
                abort_if($item['received'] || $item['lost'], 409, 'Case depends on outcome');
            }
            abort_if($free && ($p['fee'] ?? null) !== 0, 422, 'Agree case charges');
            $parcel = $this->shipments[$number];
            $c['charge'] = $parcel->outcome($p, $entry, $now);
            $status = $parcel->status();
            $units = $status['returning_units'] + $status['missing_units'];
            $c['back'] = $units ? [$c['shipment'] => self::item($c['shipment'], $c['line']['sku_id'], $units)] : [];
            $c['approved_at'] = $now;
        } elseif ($step === 'collection' && $stage === 'shipped') {
            $amount = $p['amount'] ?? null;
            abort_unless(($amount === null && ($p['withdraw'] ?? false) === true) || (is_int($amount) && ! isset($p['withdraw'])), 422);
            $parts = $this->shipments[$number]->collect($p, $entry, $amount, $funds, $now);
        } elseif (in_array($step, ['receive_back', 'inspect_back'], true) && $stage === 'shipped') {
            $this->disposition($c['back'], $p, $step === 'inspect_back', false);
        } elseif ($step === 'resolve' && in_array($stage, ['review', 'shipped'], true)) {
            $parcel = $this->shipments[$number] ?? null;
            abort_unless($this->delivery->gross !== null && ! $c['due'] && ! ($this->refunds[$number]['amount'] ?? 0)
                && (! $parcel || ($parcel->outcome && $parcel->gross !== null && self::complete($c['back']))), 409, 'Outstanding case work');
            $c['stage'] = 'resolved';
        } else {
            abort(409, 'Check case stage');
        }

        return $parts;
    }

    /** @param array<string,mixed> $case */
    private function finalize(array &$case, string $now): void
    {
        abort_unless(self::complete($case['items']), 409, 'Check inspection');
        $case['approved_at'] = $now;
        $case['charge'] = $case['fee'] + ($case['line']['line_total'] ?? 0);
        $case['stage'] = $case['line'] ? 'reserved' : 'review';
    }

    /** @return array<int,int> */
    private function liabilities(): array
    {
        $amounts = [0 => $this->originalTotal];
        foreach ($this->cases as $number => $c) {
            if ($c['approved_at']) {
                $amounts[0] -= $c['credit'];
                $amounts[$number] = $c['charge'];
            }
        }
        abort_if($amounts[0] < 0, 409, 'Check amount');

        return $amounts;
    }

    public function total(): int
    {
        $sum = 0;
        foreach ($this->liabilities() as $amount) {
            abort_if($amount > Funds::MAX - $sum, 422, 'Check amount');
            $sum += $amount;
        }

        return $sum;
    }

    public function courierCredit(int $entry): bool
    {
        foreach ($this->shipments as $shipment) {
            if ($shipment->courierCredit($entry)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string,mixed>> */
    public function receivables(): array
    {
        $rows = [];
        foreach ($this->shipments as $number => $shipment) {
            $c = $this->cases[$number];
            $rows[] = $shipment->receivable($shipment->gross === null ? $c['due'] : $c['cod'], $number, $c['cod']);
        }

        return $rows;
    }

    // A reviewed collection correction can reopen financial work. Keep the
    // existing agreement, inspection, shipment, deadlines and transfers.
    public function reopen(int $number): void
    {
        if (($this->cases[$number]['stage'] ?? null) === 'resolved') {
            $this->cases[$number]['stage'] = isset($this->shipments[$number]) ? 'shipped' : 'review';
        }
    }

    // Own courier receipts first. Only the remainder can cover another parcel.
    // An in-flight COD cannot be charged twice when another case is opened.
    /** @return array<int,array<int,int>> */
    public function allocate(Funds $funds, bool $review = false): array
    {
        $needs = $this->liabilities();
        $splits = [];
        foreach ([0 => $this->delivery] + $this->shipments as $number => $shipment) {
            foreach ($funds->sources() as $entry => $amount) {
                if ($shipment->courierCredit($entry) && $amount && $needs[$number]) {
                    $used = min($amount, $needs[$number]);
                    $funds->assign($entry, $used);
                    $splits[$number][$entry] = $used;
                    $needs[$number] -= $used;
                }
            }
        }
        $remaining = $funds->unassigned();
        // Do not shift a credit already included on an in-flight booking to a
        // later approval, or offset its frozen COD with a second case's credit.
        $limits = [];
        foreach ($this->shipments as $number => $shipment) {
            if ($shipment->gross === null && ! $shipment->outcome) {
                $limits[$number] = $needs[$number] - $this->cases[$number]['cod'];
            }
        }
        foreach (array_keys($limits + $needs) as $number) {
            $amount = $needs[$number];
            $take = min($limits[$number] ?? $amount, $remaining);
            foreach ($funds->allocate($take) as $entry => $part) {
                $splits[$number][$entry] = ($splits[$number][$entry] ?? 0) + $part;
            }
            $remaining -= $take;
            if ($number === 0) {
                $this->originalDue = $amount - $take;
            } else {
                $c = &$this->cases[$number];
                $c['due'] = $amount - $take;
                if ($review && $c['due']) {
                    $this->reopen($number);
                }
                abort_if($c['stage'] === 'resolved' && $c['due'], 409, 'Outstanding case work');
                unset($c);
            }
        }
        // If a later agreement frees still more value, reduce the live amount
        // to collect and surface the difference from the immutable booking.
        foreach ($limits as $number => $limit) {
            $extra = min($remaining, $this->cases[$number]['due']);
            foreach ($funds->allocate($extra) as $entry => $part) {
                $splits[$number][$entry] = ($splits[$number][$entry] ?? 0) + $part;
            }
            $this->cases[$number]['due'] -= $extra;
            $remaining -= $extra;
        }
        abort_unless($this->originalDue + array_sum(array_column($this->cases, 'due')) === max(0, $this->total() - $funds->net()), 409, 'Payment review required');

        return $splits;
    }

    public function refundLimit(int $number): int
    {
        return $this->refunds[$number]['amount'] ?? 0;
    }

    public function beginRefund(int $amount, ?string $since): void
    {
        if ($amount && $since) {
            $this->refunds[0] = ['amount' => $amount, 'deadline' => $since];
        }
    }

    /** @param array<string,mixed> $details */
    public function reconcile(int $due, int $entry, string $kind, array $details, ?int $original, string $now): void
    {
        $change = $due - array_sum(array_column($this->refunds, 'amount'));
        $no = $details['case_no'] ?? 0;
        if ($kind === 'refund') {
            abort_unless(is_int($no) && -$change <= $this->refundLimit($no), 409, 'Refund exceeds balance');
            $this->refundLinks[$entry] = $no;
            $this->refunds[$no]['amount'] += $change;
        } elseif ($change > 0) {
            if ($kind === 'reverse') {
                $no = $this->refundLinks[$original] ?? 0;
            }
            $deadline = $no ? CarbonImmutable::parse($now, 'UTC')->addHours(48)->format('Y-m-d H:i:s.u') : $now;
            if ($no && $this->cases[$no]['stage'] === 'resolved') {
                abort(409, 'Outstanding case work');
            }
            if ($this->refundLimit($no) || ($kind === 'reverse' && isset($this->refunds[$no]))) {
                $deadline = $this->refunds[$no]['deadline'];
            }
            $this->refunds[$no] = ['amount' => $this->refundLimit($no) + $change, 'deadline' => $deadline];
        } elseif ($change < 0) {
            // Repricing or a verified receipt correction may extinguish surplus.
            // Consume the affected case first, preserving other, older deadlines.
            foreach (array_unique([$no, ...array_reverse(array_keys($this->refunds))]) as $key) {
                $part = min(-$change, $this->refundLimit($key));
                if ($part) {
                    $this->refunds[$key]['amount'] -= $part;
                    $change += $part;
                }
            }
        }
        abort_unless(array_sum(array_column($this->refunds, 'amount')) === $due, 409, 'Payment review required');
    }

    public function deadline(): ?string
    {
        $dates = array_column(array_filter($this->refunds, fn ($row) => $row['amount'] > 0), 'deadline');

        return $dates ? min($dates) : null;
    }

    /** @return list<array<string,mixed>> */
    public function tasks(int $entry): array
    {
        $rows = [];
        foreach ($this->cases as $no => $case) {
            $refund = $this->refundLimit($no);
            $rows[] = ['order_id' => $this->id, 'entry' => $entry, 'case_no' => $no, 'stage' => $case['stage'],
                'shipment' => $case['shipment'], 'replacement_sku' => $case['line']['sku_id'] ?? null,
                'deadline' => $refund ? $this->refunds[$no]['deadline'] : null, 'refund' => $refund, 'due' => $case['due']];
        }

        return $rows;
    }

    /** @param array<string,mixed> $status
     * @return array<string,mixed> */
    public function outstanding(array $status): array
    {
        foreach ($this->cases as $case) {
            $source = $case['source'];
            if ($source === 'accepted') {
                continue;
            }
            foreach ($status['lines'] as &$line) {
                $item = $case['items'][$line['line']] ?? null;
                if ($item) {
                    $resolved = $item['sellable'] + $item['damaged'] + $item['lost'];
                    $line[$source] -= $resolved;
                    $status[$source.'_units'] -= $resolved;
                    $line['accounted'] = ($line['accounted'] ?? 0) + $resolved;
                }
            }
            unset($line);
        }

        return $status;
    }

    /** @return array<string,int> */
    public function processed(): array
    {
        $counts = ['returning_units' => 0, 'missing_units' => 0];
        foreach ($this->cases as $case) {
            if ($case['source'] !== 'accepted') {
                foreach ($case['items'] as $item) {
                    $counts[$case['source'].'_units'] += $item['sellable'] + $item['damaged'] + $item['lost'];
                }
            }
        }

        return $counts;
    }

    /** @return list<array<string,mixed>> */
    public function display(bool $guest): array
    {
        $rows = [];
        foreach ($this->cases as $no => $case) {
            $case['tracking'] = $case['tracking'] ? Crypt::decryptString($case['tracking']) : null;
            $case['refund'] = $this->refundLimit($no);
            $case['deadline'] = $case['refund'] ? $this->refunds[$no]['deadline'] : null;
            $case['items'] = array_values($case['items']);
            $case['back'] = array_values($case['back']);
            $parcel = $this->shipments[$no] ?? null;
            $case['delivery'] = $parcel?->studio($parcel->gross === null ? $case['due'] : $case['cod']);
            if ($case['delivery'] && $case['back']) {
                $back = $case['back'][0];
                $done = $back['sellable'] + $back['damaged'] + $back['lost'];
                $case['delivery']['accounted'] = $done;
            }
            $case['inspected'] = self::complete($case['items']);
            $case['back_complete'] = self::complete($case['back']);
            $case['history'] = $this->history[$no];
            if ($guest) {
                $case = ['stage' => $case['stage'], 'tracking' => $case['tracking'], 'refund' => $case['refund'],
                    'deadline' => $case['deadline'], 'replacement' => $case['released'] ? null : ($case['line']['name'] ?? null),
                    'outcome' => $parcel?->state, 'verified' => ! $parcel || $parcel->gross !== null,
                    'credit' => $case['approved_at'] ? $case['credit'] : 0, 'charge' => $case['charge'],
                    'quantity' => array_sum(array_column($case['items'], 'quantity')),
                    'received' => array_sum(array_column($case['items'], 'received'))];
            }
            $rows[] = $case;
        }

        return $rows;
    }
}
