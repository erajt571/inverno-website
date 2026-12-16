<?php

declare(strict_types=1);

namespace App\Finance;

// A receipt can fund a refund, a parcel, or a correction only while unspent.
// Keys are immutable entry numbers local to one order. Never allocate by SKU,
// bank deposit, current catalogue price or an editable payment status.
final class Funds
{
    // Bound both individual and running amounts for exact JSON integer transport.
    public const MAX = 9007199254740991;

    /** @var array<int,int> */
    private array $free = [];

    /** @var array<int,int> */
    private array $assigned = [];

    /** @var array<int,array<int,int>> */
    private array $refunds = [];

    public private(set) int $paid = 0;

    public private(set) int $returned = 0;

    public function net(): int
    {
        return $this->paid - $this->returned;
    }

    public function unassigned(): int
    {
        return array_sum($this->free);
    }

    public function assign(int $entry, int $amount): void
    {
        abort_unless($amount > 0 && $amount <= ($this->free[$entry] ?? 0), 409, 'Payment review required');
        $this->free[$entry] -= $amount;
        $this->assigned[$entry] = ($this->assigned[$entry] ?? 0) + $amount;
    }

    public function freeReceipt(int $entry): int
    {
        return $this->free[$entry] ?? 0;
    }

    public function available(int $entry): int
    {
        return isset($this->free[$entry]) ? $this->free[$entry] + ($this->assigned[$entry] ?? 0) : array_sum($this->refunds[$entry] ?? []);
    }

    /** @return array<int,int> */
    public function sources(): array
    {
        $active = [];
        foreach ($this->free as $entry => $amount) {
            $active[$entry] = $amount + ($this->assigned[$entry] ?? 0);
        }

        return $active;
    }

    public function receive(int $entry, int $amount): void
    {
        abort_unless($amount > 0 && $amount <= self::MAX - $this->paid && ! isset($this->free[$entry]), 409, 'Check amount');
        $this->free[$entry] = $amount;
        $this->paid += $amount;
    }

    /** @return array<int,int> */
    public function refund(int $entry, int $amount, int $due): array
    {
        abort_unless($amount > 0 && $amount <= $due && ! isset($this->refunds[$entry]), 409, 'Refund exceeds balance');
        $parts = self::take($this->free, $amount);
        $this->returned += $amount;

        return $this->refunds[$entry] = $parts;
    }

    /** @return array<int,int> */
    public function allocate(int $amount): array
    {
        $parts = self::take($this->free, $amount);
        foreach ($parts as $entry => $part) {
            $this->assigned[$entry] = ($this->assigned[$entry] ?? 0) + $part;
        }

        return $parts;
    }

    /** @return array<int,int> */
    public function release(): array
    {
        $parts = $this->assigned;
        foreach ($parts as $entry => $part) {
            $this->free[$entry] += $part;
        }
        $this->assigned = [];

        return $parts;
    }

    /** @return array<int,int> */
    public function reverse(int $original, int $amount): array
    {
        abort_unless($amount > 0 && $amount <= $this->available($original), 409, 'Correction exceeds balance');
        if (isset($this->free[$original])) {
            abort_if($amount > $this->free[$original], 409, 'Correction exceeds balance');
            $this->free[$original] -= $amount;
            $this->paid -= $amount;

            return [$original => $amount];
        }
        // Unwind only the still-active slices of this refund.
        $parts = self::take($this->refunds[$original], $amount);
        foreach ($parts as $source => $part) {
            $this->free[$source] += $part;
        }
        $this->returned -= $amount;

        return $parts;
    }

    /** @param array<int,int> $pool
     * @return array<int,int> */
    private static function take(array &$pool, int $amount): array
    {
        abort_unless($amount >= 0 && $amount <= array_sum($pool), 409, 'Payment review required');
        $parts = [];
        foreach ($pool as $source => $available) {
            if ($amount === 0) {
                break;
            }
            $part = min($available, $amount);
            if ($part > 0) {
                $pool[$source] -= $part;
                $amount -= $part;
                $parts[$source] = $part;
            }
        }

        return $parts;
    }
}
