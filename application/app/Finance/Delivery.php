<?php

declare(strict_types=1);

namespace App\Finance;

use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Agreement;
use App\Pricing\NetPrice;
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
        abort_unless(in_array($revision->pricing_version, ['bdt-whole-v1', NetPrice::VERSION, AdvancedPrice::VERSION], true), 409, 'Payment review required');
        $this->originalFee = $this->delivery = $revision->fee_max;
        $this->shipped = DB::table('order_lines')->where('revision_id', $revision->id)->orderBy('id')
            ->get(['id', 'quantity', 'line_total', 'sku_id', 'edition_id'])->keyBy('id')->all();
        if ($revision->pricing_version === NetPrice::VERSION && isset(Agreement::display($revision)[0]['campaign'])) {
            $runs = [];
            foreach (Agreement::display($revision)[0]['units'] as $unit) {
                $runs[$unit['sku']][$unit['edition']] = $unit;
            }
            foreach ($this->shipped as $line) {
                $this->units[$line->id] = $runs[$line->sku_id][$line->edition_id] ?? abort(409, 'Check unit history');
            }
        } elseif ($revision->pricing_version === AdvancedPrice::VERSION) {
            $scenario = Agreement::data($revision)['scenarios'][0] ?? null;
            if (is_array($scenario) && ($scenario['campaigns'] ?? []) !== []) {
                $this->advancedPricing = true;
                $runs = [];
                foreach ($scenario['lines'] as $unitLine) {
                    $runs[$unitLine['sku']][$unitLine['edition']] = $unitLine;
                }
                foreach ($this->shipped as $line) {
                    $this->units[$line->id] = $runs[$line->sku_id][$line->edition_id] ?? abort(409, 'Check unit history');
                }
            }
        }
        $this->earliest = self::date($this->parcel->handed_over_at);
    }

    private static function date(string $utc): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone('Asia/Dhaka')->toDateString();
    }

    /** @param array<string,mixed> $details */
    public function outcome(array $details, int $entry, string $created): int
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
        $accepted = $this->returning = $this->missing = 0;
        $this->lines = [];
        $total = $fee;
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
            // Accepted ordinals first, then returning, then missing.
            $net = isset($this->units[$id])
                ? ($this->advancedPricing
                    ? AdvancedPrice::sliceLine($this->units[$id], 0, $line['accepted'])
                    : NetPrice::slice($this->units[$id], 0, $line['accepted']))
                : intdiv($original->line_total, $original->quantity) * $line['accepted'];
            abort_unless($net <= Funds::MAX - $total, 422, 'Check amount');
            $total += $net;
            $this->lines[$id] = $line + ['net' => $net];
            $accepted += $line['accepted'];
            $this->returning += $line['returning'];
            $this->missing += $line['missing'];
        }
        $this->state = $accepted === 0 ? 'failed' : ($this->returning + $this->missing ? 'partial' : 'delivered');
        abort_unless(($details['agreed'] ?? false) === true ||
            ($this->state === 'delivered' && $fee === $this->originalFee && $this->outcome === null), 422, 'Agree outcome first');
        $this->delivery = $fee;
        $this->day = $day;
        $this->outcome = $entry;

        return $total;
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
            'outcome' => $this->outcome, 'collection' => $this->collection];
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
