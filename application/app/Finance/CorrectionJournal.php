<?php

declare(strict_types=1);

namespace App\Finance;

use App\Integrity\Keys;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Evidence only. Money is derived exclusively from the financial stream.
final class CorrectionJournal
{
    /** @var array<int,object> */
    public private(set) array $open = [];

    /** @var array<int,list<object>> */
    private array $reviews = [];

    public private(set) int $version = 0;

    /** @var array<int,object> */
    private array $applied = [];

    public function __construct(private int $order, bool $lock)
    {
        if (! Schema::hasTable('payment_corrections')) {
            return; // Offline replay during upgrades through 022.
        }
        $query = DB::table('payment_corrections')->where('order_id', $order)->orderBy('seq');
        $anchor = 0;
        foreach (($lock ? $query->lockForUpdate() : $query)->get() as $row) {
            abort_unless($row->seq === ++$this->version && $row->anchor >= $anchor &&
                hash_equals(self::seal((array) $row), $row->seal), 409, 'Check correction history');
            $anchor = $row->anchor;
            $pending = $this->open[$row->original] ?? null;
            if ($row->prior !== null) {
                abort_unless($pending && $pending->seq === $row->prior && $pending->amount === $row->amount, 409, 'Check correction history');
                unset($this->open[$row->original]);
            }
            if ($row->decision === 'blocked' || $row->prior !== null) {
                $this->reviews[$row->original][] = $row;
            }
            if ($row->decision === 'blocked') {
                abort_if($pending !== null, 409, 'Check correction history');
                $this->open[$row->original] = $row;
            } elseif ($row->decision === 'applied') {
                $this->applied[++$anchor] = $row;
            }
        }
    }

    /** @param array<string,mixed> $row */
    private static function seal(array $row): string
    {
        unset($row['seal']);
        ksort($row);

        return hash_hmac('sha256', 'payment-correction-v6:'.json_encode($row, JSON_THROW_ON_ERROR), Keys::integrity());
    }

    /** @param array<string,mixed> $event */
    public function verify(array $event): void
    {
        $row = $this->applied[$event['entry']] ?? null;
        abort_unless($row && $row->operation_id === $event['operation_id']
            && $row->original === $event['original'] && $row->amount === $event['amount']
            && hash_equals($row->event_hash, self::seal($event)), 409, 'Check correction history');
        unset($this->applied[$event['entry']]);
    }

    public function complete(): void
    {
        abort_if($this->applied !== [], 409, 'Missing correction');
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>|null  $event
     */
    public function append(int $anchor, array $data, string $decision, ?string $reason, ?array $event): int
    {
        $pending = $this->open[$data['original']] ?? null;
        abort_if($pending && $decision === 'blocked', 409, 'Review the existing evidence first');
        $row = ['order_id' => $this->order, 'seq' => $this->version + 1, 'anchor' => $anchor,
            'original' => $data['original'], 'prior' => $pending && $pending->amount === $data['amount'] ? $pending->seq : null,
            'operation_id' => $data['operation_id'], 'epoch' => $data['epoch'], 'created_at' => $data['created_at'],
            'amount' => $data['amount'], 'decision' => $decision, 'reason' => $reason,
            'proof' => $data['proof'], 'event_hash' => $event ? self::seal($event) : null];
        $row['seal'] = self::seal($row);
        DB::table('payment_corrections')->insert($row);
        abort_unless((array) DB::table('payment_corrections')->where('operation_id', $data['operation_id'])->lockForUpdate()->sole() === $row, 409);

        return $row['seq'];
    }

    /** @return list<array<string,mixed>> */
    public function history(int $entry): array
    {
        return array_map(static function (object $row): array {
            $checked = json_decode(Crypt::decryptString($row->proof), true, flags: JSON_THROW_ON_ERROR);

            return ['seq' => $row->seq, 'prior' => $row->prior, 'decision' => $row->decision,
                'amount' => $row->amount, 'reason' => $row->reason, 'created_at' => $row->created_at] + $checked;
        }, $this->reviews[$entry] ?? []);
    }

    public static function pending(): Builder
    {
        return DB::table('payment_corrections as b')->where('b.decision', 'blocked')->whereNotExists(fn ($q) => $q
            ->selectRaw('1')->from('payment_corrections as next')->whereColumn('next.order_id', 'b.order_id')->whereColumn('next.prior', 'b.seq'));
    }
}
