<?php

declare(strict_types=1);

namespace App\Finance;

use App\Integrity\Operation;
use App\Orders\Channel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class Settlement
{
    /** @param array<string,mixed> $input
     * @return array<string,int> */
    public static function record(Channel $owner, #[SensitiveParameter] string $key, #[SensitiveParameter] array $input): array
    {
        $epoch = $owner->ownerEpoch();
        abort_unless(DB::transactionLevel() === 0 && strlen($key) === 32, 422);
        $bytes = json_encode($input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $result = (new Operation)->run($owner->actor(), 'redx.record', $key, $bytes,
            fn (string $op) => (string) self::write($op, $epoch, $input), $owner->authorize(...));

        return ['seq' => (int) $result];
    }

    /** @param array<string,mixed> $p */
    private static function write(string $op, int $epoch, array $p): int
    {
        $kind = $p['kind'] ?? null;
        $fields = match ($kind) {
            'batch' => ['id', 'day', 'proof', 'net', 'fee', 'adjustment', 'costs', 'lines', 'estimate', 'acknowledged', 'correct_bank', 'apply'],
            'cost' => ['id', 'day', 'proof', 'key', 'type', 'amount', 'finance'],
            'days' => ['days'],
            'confirm' => ['key', 'finance'],
            default => abort(422, 'Check settlement'),
        };
        abort_unless(array_diff(array_keys($p), ['kind', 'version'], $fields) === [], 422, 'Check settlement');
        $lines = match ($kind) {
            'days' => [],
            'batch' => $p['lines'] ?? [],
            default => [['key' => $p['key'] ?? null, 'finance' => $p['finance'] ?? null]],
        };
        abort_unless(is_array($lines) && array_is_list($lines) && count($lines) <= 200, 422, 'Check settlement');
        $ids = [];
        foreach ($lines as $line) {
            abort_unless(is_array($line) && is_string($line['key'] ?? null), 422, 'Check settlement');
            abort_unless(preg_match('/\A([1-9]\d{0,15})-[1-9]\d{0,9}\z/', $line['key'], $m), 422, 'Check settlement');
            $ids[(int) $m[1]] = true;
        }
        // Operation and owner epoch first. Lock all selected headers in ID
        // order before any financial stream, then the settlement journal.
        $shipments = [];
        if ($ids) {
            $orders = DB::table('orders')->whereIn('id', array_keys($ids))->orderBy('id')->lockForUpdate()->get();
            foreach ($orders as $order) {
                abort_unless($order->status === 'dispatched' && $order->payment_state === 'none', 409, 'Review settlement');
                $shipments += Ledger::read($order, true)->receivables();
            }
        }
        $book = RedxBook::read(true);
        abort_unless(($p['version'] ?? null) === $book->version, 409, 'Review settlement');
        foreach ($lines as $line) {
            $row = $shipments[$line['key']] ?? abort(409, 'Review settlement');
            abort_unless($row['finance'] === ($line['finance'] ?? null), 409, 'Review settlement');
        }
        if ($kind === 'days') {
            $days = $p['days'] ?? null;
            abort_unless(is_int($days) && $days >= 1 && $days <= 365, 422, 'Check settlement');

            return $book->append($op, $epoch, 'days', null, compact('days'));
        }
        if ($kind === 'confirm') {
            $key = $p['key'];
            $prior = $book->blocked[$key]['seq'] ?? abort(409, 'Review settlement');

            return $book->append($op, $epoch, 'confirm', $prior, ['key' => $key, 'collection' => $shipments[$key]['collection']]);
        }
        $day = $p['day'] ?? now('Asia/Dhaka')->toDateString();
        abort_unless(is_string($day) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $day <= now('Asia/Dhaka')->toDateString(), 422, 'Check settlement');
        $proof = $p['proof'] ?? null;
        abort_unless($proof === null || (is_string($proof) && trim($proof) !== '' && preg_match('/\A[\pL\pN._ \/-]{1,80}\z/u', $proof)), 422, 'Check settlement');
        $proof = $proof === null ? null : Crypt::encryptString(trim($proof));
        $id = $p['id'] ?? ($book->version + 1);
        abort_unless(is_int($id), 422, 'Check settlement');
        $old = $kind === 'batch' ? ($book->batches[$id] ?? null) : ($book->costs[$id] ?? null);
        abort_unless(($old !== null) === isset($p['id']), 409, 'Review settlement');
        $data = compact('id', 'day', 'proof');
        if ($kind === 'cost') {
            $key = $p['key'];
            $amount = self::amount($p['amount'] ?? null);
            $type = $p['type'] ?? null;
            abort_unless(in_array($type, ['failed', 'return'], true) && ($old || $amount > 0)
                && (! $old || ($old['key'] === $key && $old['type'] === $type)), 422, 'Check settlement');
            $data += compact('key', 'amount', 'type');
        } else {
            if ($old && ($old['net'] !== ($p['net'] ?? null) || $old['day'] !== $day)) {
                abort_unless(($p['correct_bank'] ?? false) === true, 422, 'Check bank correction');
            }
            $data += self::matchBatch($book, $id, $p, $shipments);
        }

        return $book->append($op, $epoch, $kind, $old['seq'] ?? null, $data);
    }

    private static function amount(mixed $value, bool $signed = false): int
    {
        abort_unless(is_int($value) && $value >= ($signed ? -Funds::MAX : 0) && $value <= Funds::MAX, 422, 'Check settlement');

        return $value;
    }

    /**
     * A selection alone is only a candidate. Match an exact pool or an
     * explicit partial allocation. Never spread a guessed difference.
     *
     * @param  array<string,mixed>  $p
     * @param  array<string,array<string,mixed>>  $shipments
     * @return array<string,mixed>
     */
    private static function matchBatch(RedxBook $book, int $id, array $p, array $shipments): array
    {
        $available = clone $book;
        if (isset($book->batches[$id])) {
            $available->release($id);
        }
        $net = self::amount($p['net'] ?? null);
        $fee = self::amount($p['fee'] ?? 0);
        $adjustment = self::amount($p['adjustment'] ?? 0, true);
        $costs = $p['costs'] ?? [];
        abort_unless(is_array($costs) && array_is_list($costs) && count($costs) <= 200, 422, 'Check settlement');
        $linked = 0;
        foreach ($costs as $cost) {
            abort_unless(is_int($cost) && isset($book->costs[$cost]), 422, 'Check settlement');
            $linked = self::amount($linked + $book->costs[$cost]['amount']);
        }
        // Positive adjustment is additional money paid to the bank.
        $deductions = self::amount($fee + $linked);
        $budget = self::amount($net + $deductions - $adjustment, true);
        abort_unless($net > 0 || $deductions > 0 || $adjustment < 0 || isset($book->batches[$id]), 422, 'Check settlement');
        $targets = $slices = $collections = [];
        $selected = 0;
        foreach ($p['lines'] ?? [] as $line) {
            $key = $line['key'];
            $row = $shipments[$key];
            $amount = self::amount($line['amount'] ?? null);
            abort_unless($amount > 0 && ! isset($targets[$key]) && ! isset($book->blocked[$key])
                && array_diff(array_keys($line), ['key', 'finance', 'amount']) === [], 422, 'Check settlement');
            $targets[$key] = $amount;
            $collections[$key] = $row['collection'];
            $selected = self::amount($selected + $amount);
            $left = $amount;
            foreach ($available->available($key, $row) as $entry => $free) {
                $take = min($free, $left);
                $slices[$key][$entry] = $take;
                $left -= $take;
                if (! $left) {
                    break;
                }
            }
            abort_if($left > 0, 409, 'Review settlement');
        }
        $difference = self::amount($selected - $budget, true);
        $estimate = self::amount($p['estimate'] ?? 0);
        $acknowledged = $p['acknowledged'] ?? false;
        abort_unless(is_bool($acknowledged) && (! $estimate || ($acknowledged && $estimate <= $difference && $selected > 0)), 422, 'Check estimate');
        $exact = $selected > 0 && $difference === 0;
        $applied = $exact ? $net : 0;
        if (array_key_exists('apply', $p)) {
            $applied = self::amount($p['apply']);
            abort_unless($applied > 0 && $applied <= $net && $selected > 0
                && $selected === $applied + $deductions - $adjustment, 422, 'Check settlement');
        }
        $allocated = $exact || $applied > 0 ? $selected : 0;
        if (! $allocated) {
            $slices = [];
        }
        $status = $exact ? 'verified' : ($estimate ? 'estimated' : ($acknowledged ? 'reviewed' : 'open'));
        abort_if($status === 'verified' && $acknowledged, 422, 'Check estimate');

        return compact('net', 'fee', 'adjustment', 'costs', 'linked', 'targets', 'collections', 'slices', 'selected',
            'difference', 'estimate', 'acknowledged', 'applied', 'allocated', 'status');
    }
}
