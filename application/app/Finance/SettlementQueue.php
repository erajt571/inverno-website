<?php

declare(strict_types=1);

namespace App\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SettlementQueue
{
    /** @return array<string,mixed> */
    public static function page(bool $countOnly = false, string $source = ''): array
    {
        $book = RedxBook::read();
        $today = CarbonImmutable::now('Asia/Dhaka');
        $shipments = [];
        $urgent = $outstanding = $unverified = $expected = 0;
        // Only the projection attached to the latest immutable report can
        // supply the list. The writer always replays selected orders.
        $orders = DB::table('orders as o')->join('parcel_reports as r', 'r.order_id', 'o.id')
            ->leftJoin('redx_snapshots as s', 's.operation_id', 'r.operation_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('parcel_reports as later')
                ->whereColumn('later.order_id', 'o.id')->whereColumn('later.entry', '>', 'r.entry'))
            ->orderByDesc('o.id')->get(['o.id', 'o.reference', 'o.source', 'o.version', 'o.revision', 'o.status', 's.shipments']);
        foreach ($orders as $order) {
            $rows = $order->shipments === null ? Ledger::read($order)->receivables()
                : json_decode($order->shipments, true, flags: JSON_THROW_ON_ERROR);
            foreach ($rows as $key => $row) {
                $free = $book->available($key, $row);
                $remaining = $row['gross'] === null ? null : array_sum($free);
                $due = null;
                if ($free) {
                    $first = $row['sources'][array_key_first($free)]['at'];
                    $due = CarbonImmutable::parse($first, 'UTC')->setTimezone('Asia/Dhaka')->addDays($book->days);
                } elseif ($remaining === null && $row['expected'] > 0 && $row['day']) {
                    $due = CarbonImmutable::parse($row['day'], 'Asia/Dhaka')->addDays($book->days);
                }
                if ($source === '' || $order->source === $source) {
                    $outstanding += $remaining ?? 0;
                    if ($remaining === null && $row['expected'] > 0) {
                        $expected += $row['expected'];
                        $unverified++;
                    }
                }
                $blocked = $book->blocked[$key] ?? null;
                $overdue = $due && $due <= $today;
                if ($blocked || $overdue) {
                    $urgent++;
                }
                if (! $countOnly) {
                    unset($row['sources']);
                    $shipments[$key] = $row + compact('key', 'remaining', 'blocked', 'overdue')
                        + ['reference' => $order->reference, 'version' => $order->version, 'revision' => $order->revision,
                            'review' => $due?->format('Y-m-d H:i')];
                }
            }
        }
        if ($countOnly) {
            return compact('urgent', 'outstanding', 'expected', 'unverified') + ['blocked' => count($book->blocked),
                'open' => count(array_filter($book->batches, fn ($b) => in_array($b['status'], ['open', 'reopened'], true))),
                'reviewed' => count(array_filter($book->batches, fn ($b) => in_array($b['status'], ['reviewed', 'estimated'], true)))];
        }
        $batches = $costs = [];
        foreach (array_reverse($book->batches, true) as $batch) {
            $batch['proof'] = $batch['proof'] === null ? '' : Crypt::decryptString($batch['proof']);
            $batch['coverage'] = array_map('array_sum', $batch['slices']);
            $batch['history'] = $book->history[$batch['id']] ?? [];
            unset($batch['slices']);
            $batches[] = $batch;
        }
        foreach ($book->costs as $cost) {
            $cost['proof'] = $cost['proof'] === null ? '' : Crypt::decryptString($cost['proof']);
            $costs[] = $cost + ['batch' => $book->deducted[$cost['id']] ?? null];
        }
        usort($shipments, fn ($a, $b) => [! $a['blocked'], ! $a['overdue'], $a['review'] ?? 'z'] <=> [! $b['blocked'], ! $b['overdue'], $b['review'] ?? 'z']);

        return compact('urgent', 'shipments', 'batches', 'costs') + ['version' => $book->version, 'days' => $book->days,
            'today' => $today->toDateString()];
    }
}
