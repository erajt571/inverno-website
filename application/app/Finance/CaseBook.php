<?php

declare(strict_types=1);

namespace App\Finance;

use App\Integrity\Poisha;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\NetPrice;
use App\Pricing\RetainedPricing;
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

    private int $merchandiseTotal = 0;

    private int $merchandiseRemaining = 0;

    /** @var array<int,array<int,int>> */
    private array $activeUnitNets = [];

    /** @var array<int,array<int,array<string,mixed>>> */
    private array $activeUnitDetails = [];

    /** @var list<array{case_no:int,treatment:string}> */
    private array $approvedSequence = [];

    /**
     * @var array<int,array{
     *     merchandise_remaining: int,
     *     active_unit_nets: array<int,array<int,int>>,
     *     active_unit_details: array<int,array<int,array<string,mixed>>>
     * }>
     */
    private array $preApproveSnapshots = [];

    /**
     * @var array<int,array{
     *     nets: array<int,array<int,int>>,
     *     details: array<int,array<int,array<string,mixed>>>
     * }>
     */
    private array $approvedOriginalUnits = [];

    /** @var array<string,mixed>|null */
    private ?array $lastAdjustment = null;

    /** @var array<int,int> Remaining uncredited accepted replacement merchandise per parent case. */
    private array $replacementMerchRemaining = [];

    public function __construct(private int $id, private Delivery $delivery, private int $originalTotal)
    {
        $this->original = DB::table('parcels as p')->join('order_revisions as r', fn ($j) => $j->on('r.order_id', 'p.order_id')->on('r.revision', 'p.revision'))
            ->join('order_lines as l', 'l.revision_id', 'r.id')->where('p.order_id', $id)
            ->get(['l.id', 'l.sku_id', 'l.quantity', 'l.line_total'])->keyBy('id')->all();
        $this->syncFromDelivery();
    }

    private function syncFromDelivery(): void
    {
        $this->merchandiseTotal = $this->delivery->acceptedMerchandise();
        $this->merchandiseRemaining = $this->merchandiseTotal;
        $this->activeUnitNets = $this->delivery->acceptedUnitNets();
        $this->activeUnitDetails = $this->delivery->acceptedUnitDetails();
        $this->approvedSequence = [];
        $this->preApproveSnapshots = [];
        $this->approvedOriginalUnits = [];
        $this->lastAdjustment = null;
        $this->replacementMerchRemaining = [];
    }

    /** @param array<string,mixed> $case */
    public static function isReplacementCase(array $case): bool
    {
        return isset($case['origin']);
    }

    public function hasReplacementCases(): bool
    {
        foreach ($this->cases as $c) {
            if (self::isReplacementCase($c)) {
                return true;
            }
        }

        return false;
    }

    public function hasCommittedChild(int $parentCaseNo): bool
    {
        foreach ($this->cases as $c) {
            if (($c['origin']['parent_case'] ?? null) === $parentCaseNo
                && ! in_array($c['stage'], ['declined', 'cancelled'], true)) {
                return true;
            }
        }

        return false;
    }

    public function ancestorCollectionsVerified(int $caseNo): bool
    {
        if ($this->delivery->gross === null) {
            return false;
        }
        $parent = $this->cases[$caseNo]['origin']['parent_case'] ?? null;
        $steps = 0;
        while ($parent !== null) {
            $steps++;
            if ($steps > CaseOrigin::MAX_DEPTH) {
                return false;
            }
            $parcel = $this->shipments[$parent] ?? null;
            if (! $parcel || $parcel->gross === null) {
                return false;
            }
            $parent = $this->cases[$parent]['origin']['parent_case'] ?? null;
        }

        return true;
    }

    /**
     * Resolve caller-supplied replacement source identity into the immutable
     * canonical 13-key origin record from replayed parent shipment facts.
     *
     * @return array{
     *     version: int,
     *     order_id: int,
     *     kind: 'replacement',
     *     parent_case: int,
     *     shipment: int,
     *     outcome: int,
     *     line: int,
     *     sku_id: int,
     *     edition_id: int,
     *     unit_price: int,
     *     accepted_quantity: int,
     *     source_day: string,
     *     depth: int
     * }
     */
    public function canonicalOrigin(mixed $input): array
    {
        $validated = CaseOrigin::validateInput($input, $this->id);
        $parentNo = $validated['parent_case'];
        abort_unless(isset($this->cases[$parentNo], $this->shipments[$parentNo]), 409, 'Check return source');

        return CaseOrigin::resolve($this->id, $this->cases[$parentNo], $this->shipments[$parentNo], $validated);
    }

    /** @return array<string,int|string>|null */
    public function originRecord(int $caseNo, string $operationId, string $detailsJson): ?array
    {
        $case = $this->cases[$caseNo] ?? null;
        if (! is_array($case) || ! self::isReplacementCase($case)) {
            return null;
        }
        $origin = $case['origin'];
        $item = $case['items'][$origin['line']] ?? abort(409, 'Payment review required');

        return CaseOrigin::record($origin, $caseNo, (int) $item['quantity'], $operationId, $detailsJson);
    }

    public function replacementMerchandiseRemaining(int $parentCaseNo): int
    {
        return $this->replacementMerchRemaining[$parentCaseNo] ?? 0;
    }

    /** @return array<string,mixed>|null */
    public function lastAdjustment(): ?array
    {
        return $this->lastAdjustment;
    }

    public function merchandiseRemaining(): int
    {
        return $this->merchandiseRemaining;
    }

    private function sumActiveUnitNets(): int
    {
        $sum = 0;
        foreach ($this->activeUnitNets as $units) {
            $sum += array_sum($units);
        }

        return $sum;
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
        $this->syncFromDelivery();
    }

    /** @return array<int,array<string,int>> */
    public function eligible(): array
    {
        $left = [];
        foreach ($this->delivery->status()['lines'] as $line) {
            $left[$line['line']] = array_intersect_key($line, array_flip(['accepted', 'returning', 'missing']));
        }
        foreach ($this->cases as $case) {
            if (! self::isReplacementCase($case) && ! in_array($case['stage'], ['declined', 'cancelled'], true)) {
                foreach ($case['items'] as $line => $item) {
                    $left[$line][$case['source']] -= $item['quantity'];
                }
            }
        }

        return $left;
    }

    /**
     * Remaining accepted-unit eligibility per delivered/partially-delivered
     * replacement shipment, strictly disjoint from unaccepted returning/missing
     * replacement units and from original parcel lines.
     *
     * @return array<int,array<string,mixed>>
     */
    public function eligibleReplacements(): array
    {
        $rows = [];
        foreach ($this->shipments as $parentNo => $parcel) {
            if ($parcel->outcome === null) {
                continue;
            }
            $parent = $this->cases[$parentNo];
            if (! in_array($parent['stage'], ['shipped', 'resolved', 'financial'], true) || ! is_array($parent['line'])) {
                continue;
            }
            $status = $parcel->status();
            $outcomeLine = $status['lines'][0] ?? null;
            $accepted = (int) ($outcomeLine['accepted'] ?? 0);
            if ($accepted <= 0) {
                continue;
            }
            $shipment = (int) $parent['shipment'];
            $remaining = $this->replacementEligibleCount($parentNo, $shipment, $accepted);
            $depth = (isset($parent['origin']) ? (int) $parent['origin']['depth'] : 0) + 1;
            if ($depth > CaseOrigin::MAX_DEPTH) {
                $remaining = 0;
            }
            $parentLine = $parent['line'];
            $rows[$parentNo] = [
                'parent_case' => $parentNo,
                'shipment' => $shipment,
                'outcome' => $parcel->outcome,
                'line' => $shipment,
                'order_id' => $this->id,
                'kind' => 'replacement',
                'label' => $this->replacementLabel($parentNo),
                'day' => (string) $status['day'],
                'accepted' => $accepted,
                'remaining' => $remaining,
                'depth' => $depth,
                'sku_id' => (int) $parentLine['sku_id'],
                'edition_id' => (int) $parentLine['edition_id'],
                'unit_price' => (int) $parentLine['unit_price'],
                'name' => (string) $parentLine['name'],
                'item_kind' => (string) $parentLine['kind'],
                'colour' => $parentLine['colour'],
                'size' => $parentLine['size'],
                'origin' => [
                    'kind' => 'replacement',
                    'order_id' => $this->id,
                    'parent_case' => $parentNo,
                    'shipment' => $shipment,
                    'outcome' => $parcel->outcome,
                    'sku_id' => (int) $parentLine['sku_id'],
                    'edition_id' => (int) $parentLine['edition_id'],
                ],
            ];
        }

        return $rows;
    }

    private function replacementEligibleCount(int $parentCaseNo, int $shipment, int $accepted): int
    {
        $remaining = $accepted;
        foreach ($this->cases as $child) {
            if (($child['origin']['parent_case'] ?? null) === $parentCaseNo
                && ($child['origin']['shipment'] ?? null) === $shipment
                && ! in_array($child['stage'], ['declined', 'cancelled'], true)) {
                $remaining -= (int) ($child['items'][$shipment]['quantity'] ?? 0);
            }
        }
        abort_unless($remaining >= 0, 409, 'Check unit history');

        return $remaining;
    }

    private function replacementLabel(int $parentCaseNo): string
    {
        $ordered = [];
        foreach ($this->shipments as $caseNo => $shipment) {
            $ordered[$caseNo] = $shipment->handover;
        }
        asort($ordered, SORT_NUMERIC);
        $position = 0;
        foreach (array_keys($ordered) as $caseNo) {
            $position++;
            if ($caseNo === $parentCaseNo) {
                return match ($position) {
                    1 => 'First replacement',
                    2 => 'Later replacement',
                    default => 'Later replacement #'.$position,
                };
            }
        }

        return 'Replacement';
    }

    // Reserve the lowest still-free ordinal ranges on an accepted replacement
    // shipment without moving or renumbering other open or resolved claims.
    /** @return list<array{int,int}> */
    private function replacementRanges(int $parentCaseNo, int $shipment, int $accepted, int $qty): array
    {
        $start = 0;
        $used = [$accepted => 0];
        foreach ($this->cases as $case) {
            if (($case['origin']['parent_case'] ?? null) === $parentCaseNo
                && ($case['origin']['shipment'] ?? null) === $shipment
                && ! in_array($case['stage'], ['cancelled', 'declined'], true)) {
                foreach ($case['items'][$shipment]['ranges'] ?? [] as [$offset, $length]) {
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
            if (! self::isReplacementCase($case) && $case['source'] === $source && ! in_array($case['stage'], ['cancelled', 'declined'], true)) {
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
        if (array_key_exists('origin', $p)) {
            $this->requestReplacement($p, $entry, $now);

            return;
        }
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
                    if ($source === 'accepted' && isset($this->activeUnitNets[$id])) {
                        $claim['unit_details'] = RetainedPricing::summarizeRanges($this->activeUnitDetails[$id], $claim['ranges']);
                        foreach ($claim['ranges'] as [$offset, $length]) {
                            for ($ord = $offset; $ord < $offset + $length; $ord++) {
                                $value += $this->activeUnitNets[$id][$ord] ?? abort(409, 'Check unit history');
                            }
                        }
                    } else {
                        $details = [];
                        foreach ($claim['ranges'] as [$offset, $length]) {
                            foreach (AdvancedPrice::unitDetails($run, $offset, $length) as $seg) {
                                $details[] = $seg;
                            }
                        }
                        $claim['unit_details'] = $details;
                        if ($source === 'accepted') {
                            $value = AdvancedPrice::sliceRanges($run, $claim['ranges']);
                        }
                    }
                } elseif ($source === 'accepted') {
                    foreach ($claim['ranges'] as [$offset, $length]) {
                        $value += NetPrice::slice($run, $offset, $length);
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

    /** @param array<string,mixed> $p */
    private function requestReplacement(array $p, int $entry, string $now): void
    {
        $source = $p['source'] ?? null;
        $reason = $p['reason'] ?? null;
        $originInput = $p['origin'] ?? null;
        abort_unless(
            is_array($originInput)
            && $source === 'accepted'
            && in_array($reason, ['mind', 'fit', 'wrong', 'defect'], true),
            422,
            'Check return source',
        );
        $parentNo = $originInput['parent_case'] ?? null;
        abort_unless(
            is_int($parentNo) && $parentNo > 0 && $parentNo < $entry
            && isset($this->cases[$parentNo], $this->shipments[$parentNo]),
            409,
            'Check return source',
        );
        $expectedOrigin = CaseOrigin::resolve($this->id, $this->cases[$parentNo], $this->shipments[$parentNo], $originInput, $entry);
        CaseOrigin::verifyCanonical($originInput, $expectedOrigin);

        $received = self::time($p['received_at'] ?? null, $now);
        $requested = self::time($p['requested_at'] ?? null, $now);
        abort_unless(
            $received <= $requested
            && $received->setTimezone('Asia/Dhaka')->toDateString() === $expectedOrigin['source_day'],
            422,
            'Check case dates',
        );
        $until = $received->addHours(72);

        abort_unless(is_array($p['items'] ?? null) && array_is_list($p['items']) && count($p['items']) === 1, 422, 'Check return request');
        $item = $p['items'][0];
        $lineId = $item['line'] ?? null;
        $qty = $item['quantity'] ?? null;
        abort_unless(
            is_array($item) && count($item) === 2 && is_int($lineId) && is_int($qty) && $qty > 0
            && $lineId === $expectedOrigin['line'],
            422,
            'Check return request',
        );
        $remaining = $this->replacementEligibleCount($parentNo, $expectedOrigin['shipment'], $expectedOrigin['accepted_quantity']);
        abort_unless($qty <= $remaining, 409, 'Quantity already claimed');

        $ranges = $this->replacementRanges($parentNo, $expectedOrigin['shipment'], $expectedOrigin['accepted_quantity'], $qty);
        $credit = (new Poisha($expectedOrigin['unit_price']))->times($qty)->value;
        abort_unless($credit > 0 && $credit <= Funds::MAX, 422, 'Check amount');

        $claim = self::item($lineId, $expectedOrigin['sku_id'], $qty) + ['ranges' => $ranges, 'credit' => $credit];
        $this->cases[$entry] = [
            'number' => $entry,
            'stage' => 'requested',
            'reason' => $reason,
            'source' => 'accepted',
            'origin' => $expectedOrigin,
            'items' => [$lineId => $claim],
            'credit' => $credit,
            'fee' => 0,
            'line' => null,
            'charge' => 0,
            'approved_at' => null,
            'released' => false,
            'shipment' => null,
            'sent_at' => null,
            'tracking' => null,
            'cod' => null,
            'back' => [],
            'due' => 0,
            'received_at' => $received->toDateTimeString(),
            'requested_at' => $requested->toDateTimeString(),
            'window' => $until->toDateTimeString(),
            'late' => $requested > $until,
            'exception' => false,
        ];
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

    /**
     * Authoritative non-mutating server evaluation for approving a requested case.
     * Computes original-net and (when applicable) safeguarded retained-basket options
     * from cumulative remaining accepted units and remaining merchandise liability.
     *
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     */
    public function previewApproval(int $number, array $p, int $currentTotal, int $paidNet, bool $preview = true): array
    {
        abort_unless(isset($this->cases[$number]), 409, 'Check case stage');
        $c = $this->cases[$number];
        abort_unless($c['stage'] === 'requested', 409, 'Check case stage');
        $free = in_array($c['reason'], ['wrong', 'defect'], true);
        $fee = $preview ? ($p['fee'] ?? 0) : ($p['fee'] ?? null);
        abort_unless(is_int($fee) && $fee >= 0 && $fee <= Funds::MAX && $fee % 100 === 0
            && (! $free || $fee === 0), 422, 'Agree case charges');
        $line = $p['line'] ?? null;
        $replacementMerchandise = is_array($line) ? (int) $line['line_total'] : 0;
        abort_unless($replacementMerchandise <= Funds::MAX - $fee, 422, 'Check amount');
        $replacementCharge = $fee + $replacementMerchandise;

        $pendingApprovedCredits = 0;
        $pendingApprovedCharges = 0;
        foreach ($this->cases as $other) {
            if ($other['stage'] === 'approved' && $other['approved_at'] === null) {
                $pendingApprovedCredits += (int) $other['credit'];
                $pendingApprovedCharges += (int) $other['fee'] + (int) ($other['line']['line_total'] ?? 0);
            }
        }

        $voluntary = in_array($c['reason'], ['mind', 'fit'], true);
        $isReplacement = self::isReplacementCase($c);
        $retained = $isReplacement ? null : $this->delivery->retainedPricing();
        $isAdvancedMerch = ! $isReplacement && $c['source'] === 'accepted' && $retained !== null;

        $buildOption = static function (
            bool $allowed,
            ?string $blockedReason,
            ?string $treatment,
            int $credit,
            int $originalNetCredit,
            int $remainingMerch,
            int $rawRetainedMerch,
            bool $wouldIncrease,
            int $suppressed,
            ?array $adjustment,
        ) use ($currentTotal, $paidNet, $replacementMerchandise, $fee, $replacementCharge, $pendingApprovedCredits, $pendingApprovedCharges): array {
            $delta = $replacementCharge - $credit;
            $projectedTotal = $currentTotal + $delta;
            $projectedAll = $currentTotal - $pendingApprovedCredits - $credit + $pendingApprovedCharges + $replacementCharge;

            return [
                'allowed' => $allowed,
                'blocked_reason' => $blockedReason,
                'treatment' => $treatment,
                'credit' => $credit,
                'original_net_credit' => $originalNetCredit,
                'remaining_merchandise_liability' => $remainingMerch,
                'raw_retained_merchandise' => $rawRetainedMerch,
                'would_increase_liability' => $wouldIncrease,
                'liability_increase_suppressed' => $suppressed,
                'replacement_merchandise' => $replacementMerchandise,
                'replacement_fee' => $fee,
                'replacement_charge' => $replacementCharge,
                'net_order_delta' => $delta,
                'projected_total' => $projectedTotal,
                'projected_due' => max(0, $projectedTotal - $paidNet),
                'projected_refund' => max(0, $paidNet - $projectedTotal),
                'projected_total_all_approved' => $projectedAll,
                'projected_due_all_approved' => max(0, $projectedAll - $paidNet),
                'projected_refund_all_approved' => max(0, $paidNet - $projectedAll),
                'promotion_adjustment' => $adjustment,
            ];
        };

        if ($isAdvancedMerch) {
            $calc = $this->evaluateAcceptedCase($c, $retained);
            $options = [
                'original_net' => $buildOption(
                    true,
                    null,
                    'original_net',
                    $calc['original_net_credit'],
                    $calc['original_net_credit'],
                    $calc['original_net_remaining'],
                    $calc['eval']['raw_retained_merchandise'],
                    false,
                    0,
                    $calc['adjustments']['original_net'],
                ),
                'retained_basket' => $buildOption(
                    $calc['retained_allowed'],
                    $calc['retained_blocked_reason'],
                    'retained_basket',
                    $calc['retained_credit'],
                    $calc['original_net_credit'],
                    $calc['eval']['retained_merchandise'],
                    $calc['eval']['raw_retained_merchandise'],
                    $calc['eval']['would_increase_liability'],
                    $calc['eval']['liability_increase_suppressed'],
                    $calc['adjustments']['retained_basket'],
                ),
            ];

            return [
                'case_no' => $number,
                'source' => $c['source'],
                'reason' => $c['reason'],
                'voluntary' => $voluntary,
                'late' => (bool) $c['late'],
                'requires_exception' => (bool) $c['late'],
                'advanced_promotional' => true,
                'fingerprint_required' => true,
                'default_treatment' => 'original_net',
                'is_complete_return' => $calc['is_complete_return'],
                'merchandise_liability_before' => $this->merchandiseRemaining,
                'current_order_total' => $currentTotal,
                'paid_net' => $paidNet,
                'pending_approved_credits' => $pendingApprovedCredits,
                'pending_approved_charges' => $pendingApprovedCharges,
                'replacement_merchandise' => $replacementMerchandise,
                'replacement_fee' => $fee,
                'replacement_charge' => $replacementCharge,
                'options' => $options,
            ];
        }

        if ($isReplacement) {
            $parentNo = (int) $c['origin']['parent_case'];
            $sourceMerchBefore = $this->replacementMerchRemaining[$parentNo] ?? 0;
            $credit = (int) $c['credit'];
            $remAfter = $sourceMerchBefore - $credit;
            abort_unless($remAfter >= 0, 409, 'Check amount');

            return [
                'case_no' => $number,
                'source' => $c['source'],
                'source_kind' => 'replacement',
                'parent_case' => $parentNo,
                'origin' => $c['origin'],
                'reason' => $c['reason'],
                'voluntary' => $voluntary,
                'late' => (bool) $c['late'],
                'requires_exception' => (bool) $c['late'],
                'advanced_promotional' => false,
                'fingerprint_required' => false,
                'default_treatment' => null,
                'is_complete_return' => $remAfter === 0,
                'merchandise_liability_before' => $sourceMerchBefore,
                'current_order_total' => $currentTotal,
                'paid_net' => $paidNet,
                'pending_approved_credits' => $pendingApprovedCredits,
                'pending_approved_charges' => $pendingApprovedCharges,
                'replacement_merchandise' => $replacementMerchandise,
                'replacement_fee' => $fee,
                'replacement_charge' => $replacementCharge,
                'options' => [
                    'original_net' => $buildOption(
                        true,
                        null,
                        null,
                        $credit,
                        $credit,
                        $remAfter,
                        $remAfter,
                        false,
                        0,
                        null,
                    ),
                    'retained_basket' => null,
                ],
            ];
        }

        $credit = (int) $c['credit'];
        $defaultTreatment = ($c['source'] === 'accepted' && $this->delivery->units !== []) ? 'original_net' : null;
        $remAfter = $c['source'] === 'accepted' ? max(0, $this->merchandiseRemaining - $credit) : $this->merchandiseRemaining;

        return [
            'case_no' => $number,
            'source' => $c['source'],
            'reason' => $c['reason'],
            'voluntary' => $voluntary,
            'late' => (bool) $c['late'],
            'requires_exception' => (bool) $c['late'],
            'advanced_promotional' => false,
            'fingerprint_required' => false,
            'default_treatment' => $defaultTreatment,
            'is_complete_return' => $c['source'] === 'accepted' && $remAfter === 0,
            'merchandise_liability_before' => $this->merchandiseRemaining,
            'current_order_total' => $currentTotal,
            'paid_net' => $paidNet,
            'pending_approved_credits' => $pendingApprovedCredits,
            'pending_approved_charges' => $pendingApprovedCharges,
            'replacement_merchandise' => $replacementMerchandise,
            'replacement_fee' => $fee,
            'replacement_charge' => $replacementCharge,
            'options' => [
                'original_net' => $buildOption(
                    true,
                    null,
                    $defaultTreatment,
                    $credit,
                    $credit,
                    $remAfter,
                    $remAfter,
                    false,
                    0,
                    null,
                ),
                'retained_basket' => null,
            ],
        ];
    }

    /**
     * Single source of truth for evaluating an accepted-return case against live cumulative D4 state.
     *
     * @param  array<string,mixed>  $case
     * @return array{
     *     voluntary: bool,
     *     is_complete_return: bool,
     *     original_net_credit: int,
     *     original_net_remaining: int,
     *     original_line_credits: array<int,int>,
     *     original_line_details: array<int,list<array<string,mixed>>>,
     *     retained_credit: int,
     *     retained_line_credits: array<int,int>,
     *     retained_allowed: bool,
     *     retained_blocked_reason: ?string,
     *     eval: array{
     *         gross_retained: int,
     *         discount_retained: int,
     *         raw_retained_merchandise: int,
     *         retained_merchandise: int,
     *         would_increase_liability: bool,
     *         liability_increase_suppressed: int,
     *         line_nets: array<int,int>,
     *         line_unit_nets: array<int,list<int>>,
     *         line_unit_details: array<int,list<array<string,mixed>>>,
     *         sealed_winning_campaigns: list<array{campaign:int,version:int,type:string}>,
     *         retained_winning_campaigns: list<array{campaign:int,version:int,type:string,repetitions:int,discount:int}>
     *     },
     *     adjustments: array{original_net:array<string,mixed>,retained_basket:array<string,mixed>}
     * }
     */
    private function evaluateAcceptedCase(array $case, RetainedPricing $retained): array
    {
        $originalLineCredits = [];
        $originalLineDetails = [];
        $originalNetCredit = 0;
        $claimedByLine = [];

        foreach ($case['items'] as $lineId => $item) {
            $lineNet = 0;
            $ranges = $item['ranges'] ?? [];
            foreach ($ranges as [$offset, $length]) {
                for ($ord = $offset; $ord < $offset + $length; $ord++) {
                    $lineNet += $this->activeUnitNets[$lineId][$ord] ?? abort(409, 'Check unit history');
                }
            }
            $originalLineCredits[$lineId] = $lineNet;
            $originalLineDetails[$lineId] = RetainedPricing::summarizeRanges($this->activeUnitDetails[$lineId], $ranges);
            $originalNetCredit += $lineNet;
            $claimedByLine[$lineId] = (int) $item['quantity'];
        }

        $remainingQty = [];
        $retainedQtyList = [];
        foreach ($this->activeUnitNets as $lineId => $units) {
            $rem = count($units) - ($claimedByLine[$lineId] ?? 0);
            abort_unless($rem >= 0, 409, 'Check unit history');
            $remainingQty[$lineId] = $rem;
            $retainedQtyList[] = ['line' => $lineId, 'quantity' => $rem];
        }
        usort($retainedQtyList, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);

        $isCompleteReturn = array_sum($remainingQty) === 0;
        $originalNetRemaining = $this->merchandiseRemaining - $originalNetCredit;
        abort_unless($originalNetRemaining >= 0, 409, 'Check amount');
        if ($isCompleteReturn) {
            abort_unless($originalNetRemaining === 0, 409, 'Check pricing totals');
        }

        $eval = $retained->evaluate($remainingQty, $this->merchandiseRemaining);
        $retainedCredit = $this->merchandiseRemaining - $eval['retained_merchandise'];
        abort_unless($retainedCredit >= 0, 409, 'Check amount');

        $voluntary = in_array($case['reason'], ['mind', 'fit'], true);
        $retainedAllowed = $voluntary || ($retainedCredit >= $originalNetCredit);
        $retainedBlockedReason = $retainedAllowed ? null : 'Wrong or defective item return cannot reduce credit below original net';
        $retainedLineCredits = RetainedPricing::allocateWholeTaka($retainedCredit, $originalLineCredits);

        $baseAdjustment = [
            'version' => RetainedPricing::ADJUSTMENT_VERSION,
            'scope' => 'case_approval',
            'case_no' => (int) $case['number'],
            'reason' => (string) $case['reason'],
            'voluntary' => $voluntary,
            'is_complete_return' => $isCompleteReturn,
            'original_merchandise' => $retained->originalMerchandise(),
            'accepted_merchandise' => $this->merchandiseTotal,
            'merchandise_liability_before' => $this->merchandiseRemaining,
            'original_net_credit' => $originalNetCredit,
            'raw_retained_merchandise' => $eval['raw_retained_merchandise'],
            'retained_quantities' => $retainedQtyList,
            'sealed_winning_campaigns' => $eval['sealed_winning_campaigns'],
        ];

        $adjustments = [
            'original_net' => $baseAdjustment + [
                'treatment' => 'original_net',
                'credit' => $originalNetCredit,
                'merchandise_liability_after' => $originalNetRemaining,
                'would_increase_liability' => false,
                'liability_increase_suppressed' => 0,
                'retained_winning_campaigns' => [],
            ],
            'retained_basket' => $baseAdjustment + [
                'treatment' => 'retained_basket',
                'credit' => $retainedCredit,
                'merchandise_liability_after' => $eval['retained_merchandise'],
                'would_increase_liability' => $eval['would_increase_liability'],
                'liability_increase_suppressed' => $eval['liability_increase_suppressed'],
                'retained_winning_campaigns' => $eval['retained_winning_campaigns'],
            ],
        ];

        return [
            'voluntary' => $voluntary,
            'is_complete_return' => $isCompleteReturn,
            'original_net_credit' => $originalNetCredit,
            'original_net_remaining' => $originalNetRemaining,
            'original_line_credits' => $originalLineCredits,
            'original_line_details' => $originalLineDetails,
            'retained_credit' => $retainedCredit,
            'retained_line_credits' => $retainedLineCredits,
            'retained_allowed' => $retainedAllowed,
            'retained_blocked_reason' => $retainedBlockedReason,
            'eval' => $eval,
            'adjustments' => $adjustments,
        ];
    }

    /** @param array<string,mixed> $details
     * @return array<int,int> */
    public function apply(array $details, int $entry, string $now, Funds $funds, bool $review = false): array
    {
        $this->restock = [];
        $this->lastAdjustment = null;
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
            $isReplacement = self::isReplacementCase($c);
            if ($isReplacement) {
                abort_if(
                    array_key_exists('treatment', $p) || array_key_exists('adjustment_version', $p),
                    422,
                    'Replacement returns do not support promotional recalculation',
                );
                $parentNo = (int) $c['origin']['parent_case'];
                $rem = ($this->replacementMerchRemaining[$parentNo] ?? 0) - (int) $c['credit'];
                abort_unless($rem >= 0, 409, 'Check amount');
                $this->replacementMerchRemaining[$parentNo] = $rem;
            } else {
                $isD4 = ($p['adjustment_version'] ?? null) === RetainedPricing::ADJUSTMENT_VERSION;
                if ($isD4) {
                    $retained = $this->delivery->retainedPricing();
                    abort_unless($retained !== null && $c['source'] === 'accepted', 409, 'Check pricing seal');
                    $treatment = $p['treatment'] ?? null;
                    abort_unless(in_array($treatment, ['original_net', 'retained_basket'], true), 422, 'Review promotional return treatment');
                    $calc = $this->evaluateAcceptedCase($c, $retained);
                    if ($treatment === 'retained_basket') {
                        abort_unless($calc['retained_allowed'], 422, $calc['retained_blocked_reason'] ?? 'Review rights');
                        $this->preApproveSnapshots[$number] = [
                            'merchandise_remaining' => $this->merchandiseRemaining,
                            'active_unit_nets' => $this->activeUnitNets,
                            'active_unit_details' => $this->activeUnitDetails,
                        ];
                        foreach ($c['items'] as $lineId => &$item) {
                            $item['credit'] = $calc['retained_line_credits'][$lineId];
                            $item['original_net_credit'] = $calc['original_line_credits'][$lineId];
                            $item['unit_details'] = $calc['original_line_details'][$lineId];
                            foreach ($item['ranges'] ?? [] as [$offset, $length]) {
                                for ($ord = $offset; $ord < $offset + $length; $ord++) {
                                    unset($this->activeUnitNets[$lineId][$ord], $this->activeUnitDetails[$lineId][$ord]);
                                }
                            }
                        }
                        unset($item);
                        foreach ($this->activeUnitNets as $lineId => $units) {
                            $remainingOrds = array_keys($units);
                            sort($remainingOrds, SORT_NUMERIC);
                            $newUnitNets = $calc['eval']['line_unit_nets'][$lineId];
                            $newUnitDetails = $calc['eval']['line_unit_details'][$lineId];
                            abort_unless(count($remainingOrds) === count($newUnitNets), 409, 'Check unit history');
                            $reanchoredNets = [];
                            $reanchoredDetails = [];
                            foreach ($remainingOrds as $pos => $ord) {
                                $reanchoredNets[$ord] = $newUnitNets[$pos];
                                $reanchoredDetails[$ord] = $newUnitDetails[$pos];
                            }
                            $this->activeUnitNets[$lineId] = $reanchoredNets;
                            $this->activeUnitDetails[$lineId] = $reanchoredDetails;
                        }
                        $c['credit'] = $calc['retained_credit'];
                        $c['original_net_credit'] = $calc['original_net_credit'];
                        $this->merchandiseRemaining = $calc['eval']['retained_merchandise'];
                    } else {
                        $savedNets = [];
                        $savedDetails = [];
                        foreach ($c['items'] as $lineId => &$item) {
                            $item['credit'] = $calc['original_line_credits'][$lineId];
                            $item['original_net_credit'] = $calc['original_line_credits'][$lineId];
                            $item['unit_details'] = $calc['original_line_details'][$lineId];
                            foreach ($item['ranges'] ?? [] as [$offset, $length]) {
                                for ($ord = $offset; $ord < $offset + $length; $ord++) {
                                    $savedNets[$lineId][$ord] = $this->activeUnitNets[$lineId][$ord] ?? abort(409, 'Check unit history');
                                    $savedDetails[$lineId][$ord] = $this->activeUnitDetails[$lineId][$ord] ?? abort(409, 'Check unit history');
                                    unset($this->activeUnitNets[$lineId][$ord], $this->activeUnitDetails[$lineId][$ord]);
                                }
                            }
                        }
                        unset($item);
                        $this->approvedOriginalUnits[$number] = ['nets' => $savedNets, 'details' => $savedDetails];
                        $c['credit'] = $calc['original_net_credit'];
                        $c['original_net_credit'] = $calc['original_net_credit'];
                        $this->merchandiseRemaining = $calc['original_net_remaining'];
                    }
                    abort_unless($this->sumActiveUnitNets() === $this->merchandiseRemaining, 409, 'Check pricing totals');
                    $c['treatment'] = $treatment;
                    $c['promotion_adjustment'] = $calc['adjustments'][$treatment];
                    $this->lastAdjustment = $c['promotion_adjustment'];
                    $this->approvedSequence[] = ['case_no' => $number, 'treatment' => $treatment];
                } else {
                    if ($c['source'] === 'accepted' && $this->delivery->units) {
                        abort_unless(($p['treatment'] ?? null) === 'original_net', 422, 'Review original promotional credit');
                        $c['treatment'] = 'original_net';
                    }
                    if ($c['source'] === 'accepted') {
                        if ($this->delivery->advancedPricing) {
                            $savedNets = [];
                            $savedDetails = [];
                            foreach ($c['items'] as $lineId => $item) {
                                foreach ($item['ranges'] ?? [] as [$offset, $length]) {
                                    for ($ord = $offset; $ord < $offset + $length; $ord++) {
                                        $savedNets[$lineId][$ord] = $this->activeUnitNets[$lineId][$ord] ?? abort(409, 'Check unit history');
                                        $savedDetails[$lineId][$ord] = $this->activeUnitDetails[$lineId][$ord] ?? abort(409, 'Check unit history');
                                        unset($this->activeUnitNets[$lineId][$ord], $this->activeUnitDetails[$lineId][$ord]);
                                    }
                                }
                            }
                            $this->approvedOriginalUnits[$number] = ['nets' => $savedNets, 'details' => $savedDetails];
                        }
                        $this->merchandiseRemaining -= (int) $c['credit'];
                        abort_unless($this->merchandiseRemaining >= 0, 409, 'Check amount');
                        $this->approvedSequence[] = ['case_no' => $number, 'treatment' => 'original_net'];
                    }
                }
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
            if ($stage === 'approved' && self::isReplacementCase($c)) {
                $parentNo = (int) $c['origin']['parent_case'];
                $this->replacementMerchRemaining[$parentNo] = ($this->replacementMerchRemaining[$parentNo] ?? 0) + (int) $c['credit'];
            } elseif ($stage === 'approved' && $c['source'] === 'accepted') {
                $seqIdx = null;
                foreach ($this->approvedSequence as $i => $seqRow) {
                    if ($seqRow['case_no'] === $number) {
                        $seqIdx = $i;
                        break;
                    }
                }
                abort_unless($seqIdx !== null, 409, 'Check unit history');
                $thisTreatment = $this->approvedSequence[$seqIdx]['treatment'];
                $later = array_slice($this->approvedSequence, $seqIdx + 1);
                if ($later !== []) {
                    $blocked = $thisTreatment === 'retained_basket'
                        || in_array('retained_basket', array_column($later, 'treatment'), true);
                    abort_if($blocked, 409, 'Later approved case depends on this case');
                }
                if ($thisTreatment === 'retained_basket') {
                    $snap = $this->preApproveSnapshots[$number] ?? abort(409, 'Check unit history');
                    $this->merchandiseRemaining = $snap['merchandise_remaining'];
                    $this->activeUnitNets = $snap['active_unit_nets'];
                    $this->activeUnitDetails = $snap['active_unit_details'];
                    unset($this->preApproveSnapshots[$number]);
                } else {
                    if ($this->delivery->advancedPricing) {
                        $saved = $this->approvedOriginalUnits[$number] ?? abort(409, 'Check unit history');
                        foreach ($saved['nets'] as $lineId => $unitNets) {
                            foreach ($unitNets as $ord => $net) {
                                $this->activeUnitNets[$lineId][$ord] = $net;
                                $this->activeUnitDetails[$lineId][$ord] = $saved['details'][$lineId][$ord];
                            }
                            ksort($this->activeUnitNets[$lineId], SORT_NUMERIC);
                            ksort($this->activeUnitDetails[$lineId], SORT_NUMERIC);
                        }
                        unset($this->approvedOriginalUnits[$number]);
                    }
                    $this->merchandiseRemaining += (int) $c['credit'];
                }
                array_splice($this->approvedSequence, $seqIdx, 1);
                if ($this->delivery->advancedPricing) {
                    abort_unless($this->sumActiveUnitNets() === $this->merchandiseRemaining, 409, 'Check pricing totals');
                }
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
            abort_unless($this->ancestorCollectionsVerified($number) && ($p['handed_over'] ?? false) === true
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
            abort_if($this->hasCommittedChild($number), 409, 'Child case depends on replacement outcome');
            foreach ($c['back'] as $item) {
                abort_if($item['received'] || $item['lost'], 409, 'Case depends on outcome');
            }
            abort_if($free && ($p['fee'] ?? null) !== 0, 422, 'Agree case charges');
            $parcel = $this->shipments[$number];
            $c['charge'] = $parcel->outcome($p, $entry, $now);
            $this->replacementMerchRemaining[$number] = $parcel->acceptedMerchandise();
            $status = $parcel->status();
            $units = $status['returning_units'] + $status['missing_units'];
            $c['back'] = $units ? [$c['shipment'] => self::item($c['shipment'], $c['line']['sku_id'], $units)] : [];
            $c['approved_at'] = $now;
        } elseif ($step === 'collection' && ($stage === 'shipped' || ($review && $stage === 'financial'))) {
            // Keep the dedicated REDX review route available without
            // reviving shipment controls or withdrawing verified ancestry.
            abort_if($stage === 'financial' && ! isset($p['amount']), 409, 'Outstanding case work');
            $amount = $p['amount'] ?? null;
            abort_unless(($amount === null && ($p['withdraw'] ?? false) === true) || (is_int($amount) && ! isset($p['withdraw'])), 422);
            $parcel = $this->shipments[$number];
            abort_if(! $review && $parcel->collection !== null && $this->hasCommittedChild($number), 409, 'Child case depends on replacement outcome');
            abort_if($review && $amount === null && $this->hasCommittedChild($number), 409, 'Outstanding case work');
            $parts = $parcel->collect($p, $entry, $amount, $funds, $now);
        } elseif (in_array($step, ['receive_back', 'inspect_back'], true) && $stage === 'shipped') {
            $this->disposition($c['back'], $p, $step === 'inspect_back', false);
        } elseif ($step === 'resolve' && in_array($stage, ['review', 'shipped', 'financial'], true)) {
            $parcel = $this->shipments[$number] ?? null;
            abort_unless($this->ancestorCollectionsVerified($number) && ! $c['due'] && ! ($this->refunds[$number]['amount'] ?? 0)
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

    /**
     * Source-qualified effective liabilities (total and merchandise) per source
     * bucket: 0 = original parcel, case_no = replacement shipment bucket.
     * Each finalized case credits only its own source's effective liability and
     * never credits the source's delivery fee as merchandise.
     *
     * @return array<int,array{total:int,merchandise:int}>
     */
    public function sourceLiabilities(): array
    {
        $buckets = [
            0 => [
                'total' => $this->originalTotal,
                'merchandise' => $this->merchandiseTotal,
            ],
        ];
        foreach ($this->cases as $number => $c) {
            if ($c['approved_at']) {
                $parent = (int) ($c['origin']['parent_case'] ?? 0);
                abort_unless(isset($buckets[$parent]), 409, 'Check amount');
                $buckets[$parent]['total'] -= (int) $c['credit'];
                if ($c['source'] === 'accepted') {
                    $buckets[$parent]['merchandise'] -= (int) $c['credit'];
                    abort_if($buckets[$parent]['merchandise'] < 0, 409, 'Check amount');
                }
                abort_if($buckets[$parent]['total'] < 0, 409, 'Check amount');
                $merch = isset($this->shipments[$number]) && $this->shipments[$number]->outcome !== null
                    ? $this->shipments[$number]->acceptedMerchandise()
                    : ($c['released'] ? 0 : (int) ($c['line']['line_total'] ?? 0));
                $buckets[$number] = [
                    'total' => (int) $c['charge'],
                    'merchandise' => $merch,
                ];
            }
        }

        return $buckets;
    }

    /**
     * Merchandise, customer delivery charges and units actually recognized:
     * accepted shipments less finalized accepted-unit credits. Contractual
     * replacement liability counts only after its own accepted outcome.
     *
     * @return array{parcels:int,merchandise:int,fees:int,units:array<int,int>}
     */
    public function recognized(): array
    {
        $fees = $this->delivery->outcome === null ? 0 : (int) $this->delivery->status()['fee'];
        $units = $this->delivery->acceptedSkus();
        $parcels = (int) (array_sum($units) > 0);
        $merchandise = $this->merchandiseTotal;
        foreach ($this->cases as $number => $c) {
            if (! $c['approved_at']) {
                continue;
            }
            if ($c['source'] === 'accepted') {
                $parent = (int) ($c['origin']['parent_case'] ?? 0);
                $from = $parent ? ($this->shipments[$parent] ?? abort(409, 'Payment review required')) : $this->delivery;
                $merchandise -= (int) $c['credit'];
                foreach ($c['items'] as $line => $item) {
                    $sku = $from->sku((int) $line);
                    $units[$sku] = ($units[$sku] ?? 0) - (int) $item['quantity'];
                }
            }
            $shipment = $this->shipments[$number] ?? null;
            if ($shipment !== null && $shipment->outcome !== null) {
                $parcels += (int) (array_sum($shipment->acceptedSkus()) > 0);
                $merchandise += $shipment->acceptedMerchandise();
                $fees += (int) $shipment->status()['fee'];
                foreach ($shipment->acceptedSkus() as $sku => $count) {
                    $units[$sku] = ($units[$sku] ?? 0) + $count;
                }
            } elseif (! $c['line']) {
                $fees += (int) $c['fee'];
            }
        }

        return ['parcels' => $parcels, 'merchandise' => $merchandise, 'fees' => $fees, 'units' => array_filter($units)];
    }

    /** @return array<int,int> */
    private function liabilities(): array
    {
        return array_map(static fn (array $bucket): int => $bucket['total'], $this->sourceLiabilities());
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
    public function allocate(Funds $funds, bool $review = false, bool $correction = false): array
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
                if ($correction && $c['due']) {
                    $this->financialFollowUp($number);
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

    private function financialFollowUp(int $number): void
    {
        if ($this->cases[$number]['stage'] === 'resolved') {
            abort_unless($this->ancestorCollectionsVerified($number), 409, 'Verify ancestor collections first');
            $this->cases[$number]['stage'] = 'financial';
        }
    }

    /** @return array<int,int> */
    public function frozen(): array
    {
        $due = [];
        foreach ($this->shipments as $number => $shipment) {
            if ($shipment->gross === null && ! $shipment->outcome) {
                $due[$number] = $this->cases[$number]['due'];
            }
        }

        return $due;
    }

    public function refundDeadline(int $number): ?string
    {
        return $this->refundLimit($number) ? $this->refunds[$number]['deadline'] : null;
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
    public function reconcile(int $due, int $entry, string $kind, array $details, ?int $original, string $now, ?string $revived = null): void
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
            if ($no && $revived !== null) {
                $this->financialFollowUp($no);
            }
            if ($no && $this->cases[$no]['stage'] === 'resolved') {
                abort(409, 'Outstanding case work');
            }
            if ($this->refundLimit($no) || ($kind === 'reverse' && isset($this->refunds[$no]))) {
                $deadline = $this->refunds[$no]['deadline'];
            }
            if ($revived !== null) {
                abort_if($this->refundLimit($no) && $deadline !== $revived, 409, 'Separate refund deadlines need review');
                $deadline = $revived;
            }
            $this->refunds[$no] = ['amount' => $this->refundLimit($no) + $change, 'deadline' => $deadline];
        } elseif ($change < 0) {
            if (($details['correction_version'] ?? null) === 6) {
                abort_if(count(array_filter(array_column($this->refunds, 'amount'))) > 1, 409, 'Check which refund uses this receipt');
            }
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
            if ($source === 'accepted' || self::isReplacementCase($case)) {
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
            if ($case['source'] !== 'accepted' && ! self::isReplacementCase($case)) {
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
        $retained = $this->delivery->retainedPricing();
        foreach ($this->cases as $no => $case) {
            $isReplacement = self::isReplacementCase($case);
            if (! $guest && ! $isReplacement && $case['stage'] === 'requested' && $case['source'] === 'accepted' && $retained !== null) {
                $calc = $this->evaluateAcceptedCase($case, $retained);
                $case['credit'] = $calc['original_net_credit'];
                foreach ($case['items'] as $lineId => $item) {
                    $case['items'][$lineId]['credit'] = $calc['original_line_credits'][$lineId];
                    $case['items'][$lineId]['unit_details'] = $calc['original_line_details'][$lineId];
                }
                $case['promotion_options'] = [
                    'default_treatment' => 'original_net',
                    'voluntary' => $calc['voluntary'],
                    'is_complete_return' => $calc['is_complete_return'],
                    'original_net' => [
                        'allowed' => true,
                        'credit' => $calc['original_net_credit'],
                        'remaining_merchandise_liability' => $calc['original_net_remaining'],
                    ],
                    'retained_basket' => [
                        'allowed' => $calc['retained_allowed'],
                        'blocked_reason' => $calc['retained_blocked_reason'],
                        'credit' => $calc['retained_credit'],
                        'remaining_merchandise_liability' => $calc['eval']['retained_merchandise'],
                        'raw_retained_merchandise' => $calc['eval']['raw_retained_merchandise'],
                        'would_increase_liability' => $calc['eval']['would_increase_liability'],
                        'liability_increase_suppressed' => $calc['eval']['liability_increase_suppressed'],
                    ],
                ];
            }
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
                $parentLine = $isReplacement ? ($this->cases[(int) $case['origin']['parent_case']]['line'] ?? null) : null;
                $case = ['stage' => $case['stage'], 'tracking' => $case['tracking'], 'refund' => $case['refund'],
                    'deadline' => $case['deadline'], 'replacement' => $case['released'] ? null : ($case['line']['name'] ?? null),
                    'outcome' => $parcel?->state, 'verified' => ! $parcel || $parcel->gross !== null,
                    'credit' => $case['approved_at'] ? $case['credit'] : 0, 'charge' => $case['charge'],
                    'quantity' => array_sum(array_column($case['items'], 'quantity')),
                    'received' => array_sum(array_column($case['items'], 'received')),
                    'for_replacement' => $isReplacement,
                    'item_name' => is_array($parentLine) ? (string) $parentLine['name'] : null];
            } else {
                $parentNo = $isReplacement ? (int) $case['origin']['parent_case'] : null;
                $case['parent_case'] = $parentNo;
                $case['source_kind'] = $isReplacement ? 'replacement' : 'original';
                $case['source_label'] = $parentNo !== null ? $this->replacementLabel($parentNo) : 'Original delivery';
                $case['source_day'] = $isReplacement ? (string) $case['origin']['source_day'] : $this->delivery->status()['day'];
                $case['has_committed_child'] = $this->hasCommittedChild($no);
                $case['parent_gross_verified'] = $this->ancestorCollectionsVerified($no);
                if ($parentNo !== null && is_array($this->cases[$parentNo]['line'] ?? null)) {
                    $parentLine = $this->cases[$parentNo]['line'];
                    $case['source_item'] = [
                        'name' => (string) $parentLine['name'],
                        'kind' => (string) $parentLine['kind'],
                        'colour' => $parentLine['colour'],
                        'size' => $parentLine['size'],
                        'unit_price' => (int) $parentLine['unit_price'],
                        'sku_id' => (int) $parentLine['sku_id'],
                        'edition_id' => (int) $parentLine['edition_id'],
                    ];
                    foreach ($case['items'] as &$itemRow) {
                        $itemRow['name'] = (string) $parentLine['name'];
                        $itemRow['kind'] = (string) $parentLine['kind'];
                        $itemRow['colour'] = $parentLine['colour'];
                        $itemRow['size'] = $parentLine['size'];
                    }
                    unset($itemRow);
                }
            }
            $rows[] = $case;
        }

        return $rows;
    }
}
