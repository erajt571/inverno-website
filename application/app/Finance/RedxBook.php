<?php

declare(strict_types=1);

namespace App\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

// One ordered, owner-serialized journal. A revision replaces exactly one
// active set of allocations. Its predecessor and bank evidence remain intact.
final class RedxBook
{
    public int $version = 0;

    public int $days = 7;

    /** @var array<int,array<string,mixed>> */
    public array $batches = [];

    /** @var array<int,list<array<string,mixed>>> */
    public array $history = [];

    /** @var array<int,array<string,mixed>> */
    public array $costs = [];

    /** @var array<string,array<string,mixed>> */
    public array $blocked = [];

    /** @var array<string,array<int,int>> */
    public array $used = [];

    /** @var array<int,int> */
    public array $deducted = [];

    /** @var array<string,int> */
    private array $references = [];

    private function __construct(private readonly bool $forWrite) {}

    public static function read(bool $lock = false): self
    {
        $book = new self($lock);
        $query = DB::table('redx_entries')->orderBy('seq');
        foreach (($lock ? $query->lockForUpdate() : $query)->get() as $row) {
            abort_unless(++$book->version === $row->seq, 409, 'Review settlement');
            $book->apply($row->kind, $row->prior, json_decode($row->data, true, flags: JSON_THROW_ON_ERROR));
        }

        return $book;
    }

    /**
     * Bank batches can pool orders from both sources. Report store-wide signed
     * changes by recording time. Linked parcel costs already have their own entry.
     *
     * @return array<string,int>
     */
    public static function movements(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $book = new self(false);
        $bank = $known = $estimated = $adjustments = 0;
        foreach (DB::table('redx_entries')->where('created_at', '<', $end)->orderBy('seq')->lazyById(200, 'seq') as $row) {
            abort_unless(++$book->version === $row->seq, 409, 'Review settlement');
            $data = json_decode($row->data, true, flags: JSON_THROW_ON_ERROR);
            $id = $data['id'] ?? 0;
            $old = $row->kind === 'cost' ? ($book->costs[$id] ?? []) : ($book->batches[$id] ?? []);
            $book->apply($row->kind, $row->prior, $data);
            if ($row->created_at < $start->toDateTimeString()) {
                continue;
            }
            if ($row->kind === 'cost') {
                $known += $data['amount'] - ($old['amount'] ?? 0);
            } elseif ($row->kind === 'batch') {
                $bank += $data['net'] - ($old['net'] ?? 0);
                $known += $data['fee'] - ($old['fee'] ?? 0);
                $estimated += $data['estimate'] - ($old['estimate'] ?? 0);
                $adjustments += $data['adjustment'] - ($old['adjustment'] ?? 0);
            }
        }

        return compact('bank', 'known', 'estimated', 'adjustments');
    }

    /** @param array<string,mixed> $data */
    public function append(string $op, int $epoch, string $kind, ?int $prior, array $data): int
    {
        abort_unless($this->forWrite && DB::transactionLevel() === 1, 409);
        $this->version++;
        $this->apply($kind, $prior, $data);
        DB::table('redx_entries')->insert(['seq' => $this->version, 'operation_id' => $op, 'epoch' => $epoch,
            'actor' => 'owner:1', 'kind' => $kind, 'prior' => $prior, 'data' => json_encode($data, JSON_THROW_ON_ERROR),
            'created_at' => DB::scalar('SELECT UTC_TIMESTAMP(6)')]);
        DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'redx.'.$kind]);

        return $this->version;
    }

    /** @param array<string,mixed> $data */
    private function apply(string $kind, ?int $prior, array $data): void
    {
        if ($kind === 'days') {
            $this->days = $data['days'];

            return;
        }
        if (in_array($kind, ['blocked', 'correct', 'confirm'], true)) {
            $key = $data['key'];
            abort_unless(($this->blocked[$key]['seq'] ?? null) === $prior, 409, 'Review settlement');
            unset($this->blocked[$key]);
            if ($kind === 'blocked') {
                $this->blocked[$key] = $data + ['seq' => $this->version];
            }
            if ($kind !== 'confirm') {
                abort_unless($data['released'] === $this->affected($key), 409, 'Review settlement');
                foreach ($data['released'] as $id => $seq) {
                    // A pooled statement cannot tell us which other parcels
                    // to retain. Release the entire match for explicit review.
                    $batch = $this->batches[$id];
                    $this->remember($batch);
                    $this->release($id);
                    $batch['slices'] = [];
                    $batch['allocated'] = $batch['applied'] = 0;
                    $batch['status'] = 'reopened';
                    $batch['seq'] = $this->version;
                    $this->batches[$id] = $batch;
                }
            }

            return;
        }
        $id = $data['id'];
        $old = $kind === 'cost' ? ($this->costs[$id] ?? null) : ($this->batches[$id] ?? null);
        abort_unless(($old['seq'] ?? null) === $prior && ($old || $id === $this->version), 409, 'Review settlement');
        $data['seq'] = $this->version;
        // Build the private duplicate index only inside a locked write.
        // Home needs counts alone and must never decrypt bank references.
        if ($this->forWrite && $data['proof'] !== null) {
            $ref = $kind.':'.mb_strtolower(Crypt::decryptString($data['proof']));
            abort_unless(($this->references[$ref] ?? $id) === $id, 409, 'Duplicate reference');
            $this->references[$ref] = $id;
        }
        if ($kind === 'cost') {
            abort_if(isset($this->deducted[$id]), 409, 'Cost already used');
            foreach ($this->costs as $other) {
                abort_if($other['id'] !== $id && $other['key'] === $data['key'] && $other['type'] === $data['type']
                    && $other['amount'] && $data['amount'], 409, 'Cost already used');
            }
            $this->costs[$id] = $data;

            return;
        }
        if ($old) {
            $this->remember($old);
            $this->release($id);
            foreach ($old['costs'] as $cost) {
                unset($this->deducted[$cost]);
            }
        }
        foreach ($data['costs'] as $cost) {
            abort_unless(isset($this->costs[$cost]) && $this->costs[$cost]['amount'] > 0
                && ! isset($this->deducted[$cost]), 409, 'Cost already used');
            $this->deducted[$cost] = $id;
        }
        foreach ($data['slices'] as $key => $parts) {
            foreach ($parts as $entry => $amount) {
                $this->used[$key][$entry] = ($this->used[$key][$entry] ?? 0) + $amount;
            }
        }
        $this->batches[$id] = $data;
    }

    /** @param array<string,mixed> $batch */
    private function remember(array $batch): void
    {
        $this->history[$batch['id']][] = array_intersect_key($batch, array_flip([
            'seq', 'day', 'net', 'fee', 'linked', 'adjustment', 'estimate', 'allocated', 'applied', 'status',
        ]));
    }

    public function release(int $id): void
    {
        foreach ($this->batches[$id]['slices'] as $key => $parts) {
            foreach ($parts as $entry => $amount) {
                $this->used[$key][$entry] -= $amount;
            }
        }
    }

    /** @return array<int,int> */
    public function affected(string $key): array
    {
        $affected = [];
        foreach ($this->batches as $id => $batch) {
            if (isset($batch['targets'][$key]) && $batch['status'] !== 'reopened') {
                $affected[$id] = $batch['seq'];
            }
        }

        return $affected;
    }

    /**
     * Oldest live increments first. Completed customer refunds never spend a
     * bank receivable. A correction may remove a non-tail credit.
     *
     * @param  array<string,mixed>  $shipment
     * @return array<int,int>
     */
    public function available(string $key, array $shipment): array
    {
        $parts = array_column($shipment['sources'], 'amount');
        $remaining = array_combine(array_keys($shipment['sources']), $parts);
        foreach ($this->used[$key] ?? [] as $entry => $used) {
            abort_unless($used >= 0 && $used <= ($remaining[$entry] ?? 0), 409, 'Review settlement');
            if ($used) {
                $remaining[$entry] -= $used;
            }
        }

        return array_filter($remaining);
    }
}
