<?php

declare(strict_types=1);

namespace App\Finance;

use App\Orders\Channel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class Ledger
{
    private int $entry = 0;

    private int $revision = 0;

    private int $version = 0;

    private ?int $total = null;

    private ?string $dueSince = null;

    private ?string $closed = null;

    private Funds $funds;

    /** @var list<object> */
    private array $payments = [];

    private function __construct(private readonly int $id)
    {
        $this->funds = new Funds;
    }

    // Rebuild from source events under the already locked order header. A new
    // agreement or terminal event may only be appended by its own operation.
    public static function read(object $order, bool $lock = false, ?string $append = null, bool $exact = false): self
    {
        $ledger = new self($order->id);
        $facts = Obligations::history($order);
        $query = DB::table('financial_events')->where('order_id', $order->id)->orderBy('entry');
        foreach (($lock ? $query->lockForUpdate() : $query)->get() as $row) {
            if (in_array($row->kind, ['terms', 'cancel', 'parcel'], true)) {
                $fact = array_shift($facts);
                abort_unless($fact !== null, 409, 'Payment review required');
                $expected = $ledger->obligation($fact, (bool) $row->exact_agreed);
            } else {
                $expected = $ledger->payment((array) $row);
                $ledger->payments[] = $row;
            }
            self::check($expected, $row);
        }
        if ($append !== null) {
            abort_unless($lock && count($facts) === 1 && $facts[0]['operation_id'] === $append, 409, 'Payment review required');
            $ledger->insert($ledger->obligation(array_shift($facts), $exact));
        }
        abort_unless($facts === [], 409, 'Payment review required');

        return $ledger;
    }

    // Offline P3 only. Replay a validated prefix after interrupted DDL/backfill.
    public static function upgrade(object $order, bool $exists, bool $write): void
    {
        abort_unless($order->payment_state === 'none' && $order->status !== 'building'
            && DB::table('order_revisions')->where('order_id', $order->id)->count() === $order->revision,
            409, 'Payment review required');
        $ledger = new self($order->id);
        $rows = $exists ? DB::table('financial_events')->where('order_id', $order->id)->orderBy('entry')->get()->all() : [];
        $facts = Obligations::history($order);
        abort_unless(count($rows) <= count($facts), 409, 'Payment review required');
        foreach ($facts as $i => $fact) {
            $expected = $ledger->obligation($fact, false);
            if (isset($rows[$i])) {
                self::check($expected, $rows[$i]);
            } elseif ($write) {
                $ledger->insert($expected);
            }
        }
    }

    /** @param array<string,mixed> $expected */
    private static function check(array $expected, object $actual): void
    {
        $stored = (array) $actual;
        ksort($expected);
        ksort($stored);
        abort_unless($expected === $stored, 409, 'Payment review required');
    }

    /** @param array<string,mixed> $event */
    private function insert(array $event): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        DB::table('financial_events')->insert($event);
        self::check($event, DB::table('financial_events')->where('order_id', $this->id)
            ->where('entry', $this->entry)->lockForUpdate()->firstOrFail());
    }

    /** @param array<string,mixed> $fact
     * @return array<string,mixed> */
    private function obligation(array $fact, bool $exact): array
    {
        $kind = $fact['kind'];
        if ($kind === 'terms') {
            $this->revision = $fact['revision'];
            $this->total = $fact['amount'];
        } elseif ($kind === 'cancel') {
            $this->total = 0;
            $this->closed = $kind;
        } else {
            $this->handover($exact);
            abort_unless($this->due() === $fact['amount'], 409, 'Payment review required');
            $fact['allocation'] = ['version' => 1, 'receipts' => $this->funds->allocate($this->funds->net())];
            $this->closed = $kind;
        }

        return $this->event($fact, $fact['allocation'] ?? [], $exact);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function payment(array $input): array
    {
        $amount = $input['amount'];
        $kind = $input['kind'];
        $original = $input['original'];
        $exact = (bool) $input['exact_agreed'];
        abort_unless($this->revision > 0 && $this->closed !== 'parcel' && $input['actor'] === 'owner:1'
            && $input['epoch'] > 0 && $amount > 0 && $amount <= Funds::MAX, 409, 'Payment review required');
        $next = $this->entry + 1;
        $parts = [];
        if ($kind === 'receipt') {
            abort_if($this->closed !== null, 409, 'Payment review required');
            $this->funds->receive($next, $amount);
        } elseif ($kind === 'refund') {
            abort_if(($amount % 100 || $this->refund() % 100) && ! $exact, 422, 'Agree exact amount');
            $parts = $this->funds->refund($next, $amount, $this->refund());
        } else {
            abort_unless($kind === 'reverse' && is_int($original), 422);
            $parts = $this->funds->reverse($original, $amount);
        }
        $this->version++;

        return $this->event($input, ['version' => 1, 'receipts' => $parts], $exact);
    }

    /** @param array<string,mixed> $source
     * @param array<mixed> $allocation
     * @return array<string,mixed> */
    private function event(array $source, array $allocation, bool $exact): array
    {
        $due = $this->refund();
        $this->dueSince = $due ? ($this->dueSince ?? $source['created_at']) : null;

        return ['order_id' => $this->id, 'entry' => ++$this->entry, 'revision' => $this->revision,
            'operation_id' => $source['operation_id'], 'kind' => $source['kind'], 'amount' => $source['amount'],
            'actor' => $source['actor'], 'epoch' => $source['epoch'], 'created_at' => $source['created_at'],
            'allocation' => json_encode($allocation, JSON_THROW_ON_ERROR), 'original' => $source['original'] ?? null,
            'method' => $source['method'] ?? null, 'proof' => $source['proof'] ?? null,
            'exact_agreed' => (int) $exact, 'refund_due' => $due, 'due_since' => $this->dueSince];
    }

    public function current(mixed $version): void
    {
        abort_unless($this->version === $version, 409, 'Stale payment');
    }

    public function handover(bool $exact, bool $preview = false): void
    {
        abort_if($this->total === null || $this->refund() > 0 || $this->closed !== null, 409, 'Review refund first');
        abort_if(! $preview && $this->due() % 100 && ! $exact, 422, 'Agree exact amount');
    }

    public function due(): ?int
    {
        return $this->total === null ? null : max(0, $this->total - $this->funds->net());
    }

    private function refund(): int
    {
        return $this->total === null ? 0 : max(0, $this->funds->net() - $this->total);
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        return ['paid' => $this->funds->paid, 'returned' => $this->funds->returned,
            'net' => $this->funds->net(), 'due' => $this->due(), 'refund' => $this->refund()];
    }

    /** @return array<string,mixed> */
    public function studio(): array
    {
        $history = [];
        foreach ($this->payments as $row) {
            $history[] = ['entry' => $row->entry, 'kind' => $row->kind, 'amount' => $row->amount, 'method' => $row->method,
                'proof' => $row->proof === null ? null : Crypt::decryptString($row->proof), 'original' => $row->original,
                'created_at' => $row->created_at, 'revision' => $row->revision,
                'available' => $this->closed === 'parcel' ? 0 : $this->funds->available($row->entry)];
        }

        return $this->summary() + ['history' => array_reverse($history), 'since' => $this->dueSince, 'version' => $this->version];
    }

    // Latest immutable projection only. Partial refunds keep the opening deadline.
    public static function queue(): Builder
    {
        return DB::table('financial_events as f')->whereNotNull('f.due_since')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('financial_events as newer')
                ->whereColumn('newer.order_id', 'f.order_id')->whereColumn('newer.entry', '>', 'f.entry'));
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function record(Channel $channel, #[SensitiveParameter] array $input, string $op): array
    {
        abort_unless(DB::transactionLevel() === 1 && DB::table('operations')->where('id', $op)
            ->where('action', 'order.change')->whereNull('result')->lockForUpdate()->exists(), 403);
        $channel->ownerEpoch();
        $channel->authorize();
        $order = DB::table('orders')->where('reference', $input['reference'])->lockForUpdate()->first();
        abort_unless($order && $order->version === $input['version'] && $order->revision === $input['revision'], 409, 'Stale order');
        abort_unless($order->payment_state === 'none' && $order->status !== 'dispatched', 409, 'Payment review required');
        $ledger = self::read($order, true);
        $ledger->current($input['finance'] ?? null);
        $amount = $input['amount'] ?? null;
        $proof = $input['proof'] ?? null;
        $method = $input['method'] ?? null;
        abort_unless(($input['verified'] ?? null) === true && is_int($amount) && $amount > 0 && $amount <= Funds::MAX
            && (is_null($proof) || (is_string($proof) && preg_match('/\A[\pL\pN._ \/-]{1,80}\z/u', $proof) && trim($proof) !== ''))
            && ($input['action'] === 'reverse' ? is_int($input['original'] ?? null)
                : in_array($method, ['bank', 'cash', 'bkash', 'other'], true)), 422, 'Check amount');
        $event = $ledger->payment(['kind' => $input['action'], 'amount' => $amount, 'operation_id' => $op,
            'original' => $input['original'] ?? null, 'method' => $method, 'actor' => $channel->actor(),
            'epoch' => $channel->ownerEpoch(), 'proof' => $proof === null ? null : Crypt::encryptString($proof),
            'exact_agreed' => ($input['exact_agreed'] ?? false) === true, 'created_at' => DB::scalar('SELECT UTC_TIMESTAMP(6)')]);
        $ledger->insert($event);
        DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'finance.'.$input['action']]);

        return ['reference' => $order->reference, 'finance' => $ledger->version, 'entry' => $ledger->entry] + $ledger->summary();
    }
}
