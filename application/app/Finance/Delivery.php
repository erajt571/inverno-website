<?php

declare(strict_types=1);

namespace App\Finance;

use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\PreservedOverridePrice;
use App\Pricing\Agreement;
use App\Pricing\NetPrice;
use App\Pricing\RetainedPricing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// One immutable shipment. Outcome and verified gross are independent chains.
// The financial entry number is also the identity of its parcel report.
final class Delivery
{
    /** @var array<int,object> */
    private array $shipped;

    private object $parcel;

    /** @var array<int,array<string,mixed>> */
    public private(set) array $units = [];

    public private(set) bool $advancedPricing = false;

    private ?RetainedPricing $retainedPricing = null;

    private int $acceptedMerchandise = 0;

    /** @var array<int,array<int,int>> */
    private array $acceptedUnitNets = [];

    /** @var array<int,array<int,array<string,mixed>>> */
    private array $acceptedUnitDetails = [];

    /** @var array<string,mixed>|null */
    private ?array $lastAdjustment = null;

    /** @var array<int,int> Outstanding original gross per collection increment, before refunds. */
    private array $credits = [];

    /** @var array<int,string> */
    private array $verified = [];

    private ?string $checked = null;

    private ?int $previous = null;

    private int $delta = 0;

    /** @var array<int,array<string,int>> */
    private array $lines = [];

    public private(set) ?int $gross = null;

    public private(set) ?int $collection = null;

    public private(set) ?int $outcome = null;

    public private(set) string $state = 'pending';

    private ?string $day = null;

    private int $returning = 0;

    private int $missing = 0;

    private int $delivery;

    private int $originalFee;

    private string $earliest;

    /** @param array<string,mixed>|null $replacement */
    public function __construct(int $id, public readonly int $handover, ?array $replacement = null)
    {
        if ($replacement !== null) {
            $this->originalFee = $this->delivery = $replacement['fee'];
            $this->shipped = [$handover => (object) $replacement['line']];
            $this->earliest = self::date($replacement['sent_at']);

            return;
        }
        $this->parcel = DB::table('parcels')->where('order_id', $id)->sole();
        $revision = DB::table('order_revisions')->where('order_id', $id)->where('revision', $this->parcel->revision)
            ->sole(['id', 'fee_max', 'pricing_version', 'pricing']);
        abort_unless(in_array($revision->pricing_version, ['bdt-whole-v1', NetPrice::VERSION, AdvancedPrice::VERSION, OverridePrice::VERSION, PreservedOverridePrice::VERSION], true), 409, 'Payment review required');
        $this->originalFee = $this->delivery = $revision->fee_max;
        $this->shipped = DB::table('order_lines')->where('revision_id', $revision->id)->orderBy('id')
            ->get(['id', 'quantity', 'unit_price', 'line_total', 'sku_id', 'edition_id'])->keyBy('id')->all();
        if ($revision->pricing_version === NetPrice::VERSION && isset(Agreement::display($revision)[0]['campaign'])) {
            $runs = [];
            foreach (Agreement::display($revision)[0]['units'] as $unit) {
                $runs[$unit['sku']][$unit['edition']] = $unit;
            }
            foreach ($this->shipped as $line) {
                $this->units[$line->id] = $runs[$line->sku_id][$line->edition_id] ?? abort(409, 'Check unit history');
            }
        } elseif (in_array($revision->pricing_version, [AdvancedPrice::VERSION, OverridePrice::VERSION, PreservedOverridePrice::VERSION], true)) {
            $scenario = Agreement::data($revision)['scenarios'][0] ?? null;
            $hasAllocatedDiscount = is_array($scenario)
                && (($scenario['campaigns'] ?? []) !== []
                    || (in_array($revision->pricing_version, [OverridePrice::VERSION, PreservedOverridePrice::VERSION], true) && ($scenario['discount'] ?? 0) > 0));
            if ($hasAllocatedDiscount) {
                $this->advancedPricing = true;
                $runs = [];
                foreach ($scenario['lines'] as $unitLine) {
                    $runs[$unitLine['sku']][$unitLine['edition']] = $unitLine;
                }
                foreach ($this->shipped as $line) {
                    $this->units[$line->id] = $runs[$line->sku_id][$line->edition_id] ?? abort(409, 'Check unit history');
                }
            }
            $this->retainedPricing = RetainedPricing::fromRevision($revision, $this->shipped);
        }
        $this->earliest = self::date($this->parcel->handed_over_at);
    }

    private static function date(string $utc): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone('Asia/Dhaka')->toDateString();
    }

    public function retainedPricing(): ?RetainedPricing
    {
        return $this->retainedPricing;
    }

    public function hasAdvancedMerchandisePromo(): bool
    {
        return $this->retainedPricing !== null;
    }

    public function acceptedMerchandise(): int
    {
        return $this->acceptedMerchandise;
    }

    /** @return array<int,int> Accepted units by SKU, empty until an outcome is recorded. */
    public function acceptedSkus(): array
    {
        $units = [];
        if ($this->outcome !== null) {
            foreach ($this->lines as $line) {
                $sku = $this->sku((int) $line['line']);
                $units[$sku] = ($units[$sku] ?? 0) + (int) $line['accepted'];
            }
        }

        return $units;
    }

    public function sku(int $line): int
    {
        return (int) ($this->shipped[$line] ?? abort(409, 'Payment review required'))->sku_id;
    }

    /** @return array<int,array<int,int>> */
    public function acceptedUnitNets(): array
    {
        return $this->acceptedUnitNets;
    }

    /** @return array<int,array<int,array<string,mixed>>> */
    public function acceptedUnitDetails(): array
    {
        return $this->acceptedUnitDetails;
    }

    /** @return array<string,mixed>|null */
    public function lastAdjustment(): ?array
    {
        return $this->lastAdjustment;
    }

    /**
     * Authoritative non-mutating server preview for a delivery outcome.
     * Uses the exact same D4 retained-basket calculation as outcome().
     *
     * @param  array<string,mixed>  $details
     * @return array<string,mixed>
     */
    public function previewOutcome(array $details, string $created): array
    {
        $calc = $this->evaluateOutcome($details, $created, $this->retainedPricing !== null, false);

        return [
            'day' => $calc['day'],
            'fee' => $calc['fee'],
            'state' => $calc['state'],
            'lines' => array_values($calc['lines']),
            'returning_units' => $calc['returning'],
            'missing_units' => $calc['missing'],
            'merchandise' => $calc['merchandise'],
            'total' => $calc['total'],
            'requires_consent' => $calc['requires_consent'],
            'fingerprint_required' => $this->retainedPricing !== null && $calc['state'] === 'partial',
            'advanced_promotional' => $this->retainedPricing !== null,
            'promotion_adjustment' => $calc['adjustment'],
        ];
    }

    /** @param array<string,mixed> $details */
    public function outcome(array $details, int $entry, string $created): int
    {
        $useD4 = $this->retainedPricing !== null
            && ($details['adjustment_version'] ?? null) === RetainedPricing::ADJUSTMENT_VERSION;
        $calc = $this->evaluateOutcome($details, $created, $useD4, true);
        $this->lines = $calc['lines'];
        $this->returning = $calc['returning'];
        $this->missing = $calc['missing'];
        $this->state = $calc['state'];
        $this->delivery = $calc['fee'];
        $this->day = $calc['day'];
        $this->outcome = $entry;
        $this->acceptedMerchandise = $calc['merchandise'];
        $this->acceptedUnitNets = $calc['unit_nets'];
        $this->acceptedUnitDetails = $calc['unit_details'];
        $this->lastAdjustment = $calc['adjustment'];

        return $calc['total'];
    }

    /**
     * @param  array<string,mixed>  $details
     * @return array{
     *     day: string,
     *     fee: int,
     *     state: string,
     *     lines: array<int,array<string,int>>,
     *     returning: int,
     *     missing: int,
     *     merchandise: int,
     *     total: int,
     *     requires_consent: bool,
     *     unit_nets: array<int,array<int,int>>,
     *     unit_details: array<int,array<int,array<string,mixed>>>,
     *     adjustment: array<string,mixed>|null
     * }
     */
    private function evaluateOutcome(array $details, string $created, bool $useD4, bool $requireAgreed): array
    {
        $this->link($details, $this->outcome);
        $day = $details['day'] ?? null;
        $fee = $details['fee'] ?? null;
        $lines = $details['lines'] ?? null;
        abort_unless(is_string($day) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $day >= $this->earliest && $day <= self::date($created),
            422, 'Check outcome date');
        abort_unless(is_int($fee) && $fee >= 0 && $fee <= Funds::MAX && $fee % 100 === 0
            && is_array($lines) && array_is_list($lines) && count($lines) === count($this->shipped), 422, 'Check delivery details');
        $accepted = $returning = $missing = 0;
        $parsedLines = [];
        $acceptedQtys = [];
        $keys = array_keys($this->shipped);
        foreach ($lines as $i => $line) {
            $id = $line['line'] ?? null;
            abort_unless(is_array($line) && count($line) === 4 && is_int($id)
                && $keys[$i] === $id, 422, 'Check shipped quantities');
            $original = $this->shipped[$id];
            $left = $original->quantity;
            foreach (['accepted', 'returning', 'missing'] as $key) {
                $qty = $line[$key] ?? null;
                abort_unless(is_int($qty) && $qty >= 0 && $qty <= $left, 422, 'Check shipped quantities');
                $left -= $qty;
            }
            abort_unless($left === 0, 422, 'Check shipped quantities');
            $parsedLines[$id] = $line;
            $acceptedQtys[$id] = $line['accepted'];
            $accepted += $line['accepted'];
            $returning += $line['returning'];
            $missing += $line['missing'];
        }
        $state = $accepted === 0 ? 'failed' : ($returning + $missing ? 'partial' : 'delivered');
        $requiresConsent = ! ($state === 'delivered' && $fee === $this->originalFee && $this->outcome === null);
        if ($requireAgreed) {
            abort_unless(($details['agreed'] ?? false) === true || ! $requiresConsent, 422, 'Agree outcome first');
        }

        $outLines = [];
        $unitNets = [];
        $unitDetails = [];
        $adjustment = null;
        $merchandise = 0;

        if ($useD4 && $this->retainedPricing !== null) {
            if ($state === 'delivered') {
                $origMaps = $this->retainedPricing->originalUnitMaps();
                $merchandise = $this->retainedPricing->originalMerchandise();
                foreach ($parsedLines as $id => $line) {
                    $lineNets = $origMaps['nets'][$id];
                    $net = array_sum($lineNets);
                    $unitNets[$id] = $lineNets;
                    $unitDetails[$id] = $origMaps['details'][$id];
                    $outLines[$id] = $line + ['net' => $net];
                }
            } else {
                $eval = $this->retainedPricing->evaluate($acceptedQtys, $this->retainedPricing->originalMerchandise());
                $merchandise = $eval['retained_merchandise'];
                foreach ($parsedLines as $id => $line) {
                    $unitNets[$id] = $eval['line_unit_nets'][$id];
                    $unitDetails[$id] = $eval['line_unit_details'][$id];
                    $outLines[$id] = $line + ['net' => $eval['line_nets'][$id]];
                }
                $adjustment = [
                    'version' => RetainedPricing::ADJUSTMENT_VERSION,
                    'scope' => 'delivery_outcome',
                    'mode' => $state === 'failed' ? 'full_failure' : 'retained_basket',
                    'original_merchandise' => $this->retainedPricing->originalMerchandise(),
                    'gross_retained' => $eval['gross_retained'],
                    'discount_retained' => $eval['discount_retained'],
                    'raw_retained_merchandise' => $eval['raw_retained_merchandise'],
                    'retained_merchandise' => $eval['retained_merchandise'],
                    'would_increase_liability' => $eval['would_increase_liability'],
                    'liability_increase_suppressed' => $eval['liability_increase_suppressed'],
                    'sealed_winning_campaigns' => $eval['sealed_winning_campaigns'],
                    'retained_winning_campaigns' => $eval['retained_winning_campaigns'],
                ];
            }
            abort_unless($merchandise <= Funds::MAX - $fee, 422, 'Check amount');
            $total = $fee + $merchandise;
        } else {
            $total = $fee;
            foreach ($parsedLines as $id => $line) {
                $original = $this->shipped[$id];
                // Historical replay / non-D4: accepted ordinals first, then returning, then missing.
                $net = isset($this->units[$id])
                    ? ($this->advancedPricing
                        ? AdvancedPrice::sliceLine($this->units[$id], 0, $line['accepted'])
                        : NetPrice::slice($this->units[$id], 0, $line['accepted']))
                    : intdiv($original->line_total, $original->quantity) * $line['accepted'];
                abort_unless($net <= Funds::MAX - $total, 422, 'Check amount');
                $total += $net;
                $merchandise += $net;
                $outLines[$id] = $line + ['net' => $net];
                if ($this->advancedPricing && isset($this->units[$id])) {
                    [$expNets, $expDetails] = RetainedPricing::expandLineSegments($this->units[$id]);
                    $unitNets[$id] = array_slice($expNets, 0, $line['accepted']);
                    $unitDetails[$id] = array_slice($expDetails, 0, $line['accepted']);
                }
            }
        }

        return [
            'day' => $day,
            'fee' => $fee,
            'state' => $state,
            'lines' => $outLines,
            'returning' => $returning,
            'missing' => $missing,
            'merchandise' => $merchandise,
            'total' => $total,
            'requires_consent' => $requiresConsent,
            'unit_nets' => $unitNets,
            'unit_details' => $unitDetails,
            'adjustment' => $adjustment,
        ];
    }

    /** @param array<string,mixed> $details */
    private function link(array $details, ?int $prior): void
    {
        abort_unless(($details['previous'] ?? null) === $prior && ($details['reason'] ?? null) === ($prior === null ? null : 'correction'), 409, 'Check correction');
    }

    public function courierCredit(int $entry): bool
    {
        return isset($this->credits[$entry]);
    }

    /**
     * Record a verified gross TOTAL. An amended total posts only the difference.
     * A mistaken verification may be withdrawn to unknown. A verified zero
     * stays a known amount. Never reverse money used by completed refunds.
     *
     * @param  array<string,mixed>  $details
     * @return array<int,int>
     */
    public function collect(array $details, int $entry, ?int $amount, Funds $funds, string $at): array
    {
        $this->link($details, $this->collection);
        abort_unless($amount !== $this->gross && ($amount === null || ($amount >= 0 && $amount <= Funds::MAX)), 422, 'Check gross collection');
        $this->previous = $this->collection;
        $this->checked = $at;
        $delta = $this->delta = ($amount ?? 0) - ($this->gross ?? 0);
        $parts = [];
        if ($delta > 0) {
            $funds->receive($entry, $delta);
            $this->verified[$entry] = $at;
            $parts[$entry] = $this->credits[$entry] = $delta;
        } elseif ($delta < 0) {
            foreach (array_reverse($this->credits, true) as $origin => $credit) {
                $take = min(-$delta, $credit, $funds->available($origin));
                if ($take > 0) {
                    $funds->reverse($origin, $take);
                    $parts[$origin] = -$take;
                    $this->credits[$origin] -= $take;
                    $delta += $take;
                }
            }
            abort_if($delta !== 0, 409, 'Correction exceeds balance');
        }
        $this->gross = $amount;
        $this->collection = $entry;

        return $parts;
    }

    /** @return array<string,mixed> */
    public function receivable(int $expected, ?int $case = null, ?int $booked = null): array
    {
        $sources = [];
        foreach (array_filter($this->credits) as $entry => $amount) {
            $sources[$entry] = ['amount' => $amount, 'at' => $this->verified[$entry]];
        }
        abort_unless(array_sum(array_column($sources, 'amount')) === ($this->gross ?? 0), 409, 'Payment review required');

        return ['shipment' => $this->handover, 'case_no' => $case, 'booked' => $booked ?? $this->parcel->cod,
            'expected' => $expected, 'day' => $this->day, 'state' => $this->state, 'gross' => $this->gross,
            'collection' => $this->collection, 'previous' => $this->previous, 'delta' => $this->delta,
            'checked' => $this->checked, 'sources' => $sources];
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        return ['state' => $this->state, 'day' => $this->day, 'fee' => $this->delivery,
            'lines' => array_values($this->lines), 'returning_units' => $this->returning, 'missing_units' => $this->missing];
    }

    /** @return array<string,mixed> */
    public function studio(int $expected): array
    {
        return $this->status() + ['earliest' => $this->earliest, 'today' => now('Asia/Dhaka')->toDateString(),
            'shipped' => array_keys($this->shipped), 'expected' => $expected, 'gross' => $this->gross,
            'outcome' => $this->outcome, 'collection' => $this->collection,
            'advanced_promotional' => $this->retainedPricing !== null,
            'promotion_adjustment' => $this->lastAdjustment];
    }

    /** @param array<string,mixed> $event
     * @param array<string,mixed> $details
     * @return array<string,mixed> */
    public function report(array $event, array $details, int $due, int $expected): array
    {
        return array_intersect_key($event, array_flip(['order_id', 'entry', 'operation_id', 'kind', 'amount', 'created_at']))
            + ['parcel' => $this->parcel->operation_id, 'details' => json_encode($details, JSON_THROW_ON_ERROR),
                'state' => $this->state, 'returning_units' => $this->returning, 'missing_units' => $this->missing,
                'gross' => $this->gross, 'expected' => $expected, 'due' => $due];
    }
}
