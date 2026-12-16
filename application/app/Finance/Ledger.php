<?php

declare(strict_types=1);

namespace App\Finance;

use App\Orders\Channel;
use App\Pricing\RetainedPricing;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Ledger
{
    private int $entry = 0;

    private int $revision = 0;

    private int $version = 0;

    private ?int $total = null;

    private ?string $dueSince = null;

    private ?string $closed = null;

    private Funds $funds;

    private ?Delivery $delivery = null;

    private ?CaseBook $book = null;

    private ?int $originalExpected = null;

    /** @var list<array<string,mixed>> */
    private array $reports = [];

    /** @var list<object> */
    private array $payments = [];

    private CorrectionJournal $corrections;

    /** @var array<int,array{case:int,deadline:string}> */
    private array $refundOrigins = [];

    /** @var array<int,array<int,int>> */
    private array $assigned = [];

    /** @var list<array{entry:int,kind:string,at:string,amount:?int,courier:bool,refundCorrection:bool,parcels:int,merchandise:int,fees:int,units:array<int,int>}> */
    private array $timeline = [];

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
        $stream = ($lock ? $query->lockForUpdate() : $query)->get();
        $reports = [];
        if ($order->status === 'dispatched') {
            $sources = DB::table('parcel_reports')->where('order_id', $order->id)->orderBy('entry');
            $reports = ($lock ? $sources->lockForUpdate() : $sources)->get()->keyBy('entry')->all();
        }
        $tasks = [];
        $origins = [];
        if ($stream->contains('kind', 'case')) {
            $progress = DB::table('case_tasks')->where('order_id', $order->id)->orderBy('entry')->orderBy('case_no');
            $tasks = ($lock ? $progress->lockForUpdate() : $progress)->get()->groupBy('entry')->all();
            if (Schema::hasTable('case_origins')) {
                $originQuery = DB::table('case_origins')->where('order_id', $order->id)->orderBy('case_no');
                $origins = ($lock ? $originQuery->lockForUpdate() : $originQuery)->get()->keyBy('case_no')->all();
            }
        }
        $ledger->corrections = new CorrectionJournal($order->id, $lock);
        $kinds = [];
        foreach ($stream as $row) {
            $kinds[$row->entry] = $row->kind;
            if (in_array($row->kind, ['terms', 'cancel', 'parcel'], true)) {
                $fact = array_shift($facts);
                abort_unless($fact !== null, 409, 'Payment review required');
                $expected = $ledger->obligation($fact, (bool) $row->exact_agreed);
            } elseif ($ledger->delivery !== null) {
                $report = $reports[$row->entry] ?? abort(409, 'Payment review required');
                unset($reports[$row->entry]);
                $decoded = json_decode($report->details, true, flags: JSON_THROW_ON_ERROR);
                [$expected, $source] = $ledger->post((array) $row, $decoded);
                self::check($source, $report);
                if ($ledger->book) {
                    if ($row->kind === 'case' && ($decoded['step'] ?? null) === 'request') {
                        $expectedOrigin = $ledger->book->originRecord((int) $row->entry, (string) $row->operation_id, (string) $report->details);
                        if ($expectedOrigin !== null) {
                            $savedOrigin = $origins[$row->entry] ?? abort(409, 'Payment review required');
                            self::check($expectedOrigin, $savedOrigin);
                            unset($origins[$row->entry]);
                        }
                    }
                    $records = $ledger->book->tasks($row->entry);
                    $saved = $tasks[$row->entry] ?? abort(409, 'Payment review required');
                    abort_unless($saved->count() === count($records), 409, 'Payment review required');
                    foreach ($records as $index => $record) {
                        self::check($record, $saved[$index]);
                    }
                    unset($tasks[$row->entry]);
                }
                if (in_array($row->kind, ['receipt', 'refund', 'reverse'], true)) {
                    $ledger->payments[] = $row;
                }
            } else {
                $modern = $row->kind === 'reverse' && (json_decode($row->allocation, true, flags: JSON_THROW_ON_ERROR)['version'] ?? null) === 6;
                $expected = $ledger->payment((array) $row, $modern);
                $ledger->payments[] = $row;
            }
            self::check($expected, $row);
            if ($row->kind === 'reverse' && json_decode($row->allocation, true, flags: JSON_THROW_ON_ERROR)['version'] === 6) {
                $ledger->corrections->verify($expected);
            }
            // Revised gross totals and replacement obligations are not cash flows.
            $allocation = json_decode($expected['allocation'], true, flags: JSON_THROW_ON_ERROR);
            $collection = $row->kind === 'collection' || ($row->kind === 'case' && $allocation['source']['step'] === 'collection');
            $amount = $collection ? array_sum($allocation['receipts']) : $row->amount;
            $ledger->timeline[] = ['entry' => (int) $row->entry, 'kind' => $collection ? 'collection' : (string) $row->kind,
                'at' => (string) $row->created_at, 'amount' => $amount, 'courier' => $collection, 'refundCorrection' => $row->kind === 'reverse' && $kinds[$row->original] === 'refund'] + $ledger->recognized();
        }
        $ledger->corrections->complete();
        if ($append !== null) {
            abort_unless($lock && count($facts) === 1 && $facts[0]['operation_id'] === $append, 409, 'Payment review required');
            $ledger->insert($ledger->obligation(array_shift($facts), $exact));
        }
        abort_unless($origins === [] && $tasks === [] && $reports === [] && $facts === [], 409, 'Payment review required');

        return $ledger;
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
            $this->delivery = new Delivery($this->id, $this->entry + 1);
        }

        return $this->event($fact, $fact['allocation'] ?? [], $exact);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function payment(array $input, bool $modern = false): array
    {
        $origin = $this->paymentOrigin($input, [], $modern);
        $parts = $this->applyPayment($input);
        if ($origin) {
            $this->dueSince = $origin['deadline'];
        }

        return $this->event($input, ['version' => $modern ? 6 : 1, 'receipts' => $parts], (bool) $input['exact_agreed']);
    }

    /**
     * Capture the clock before a refund can empty its bucket. A mistaken
     * refund cannot be repurposed to pay off a later debt.
     *
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $details
     * @return array{case:int,deadline:string}|null
     */
    private function paymentOrigin(array $input, array $details, bool $modern): ?array
    {
        if ($input['kind'] === 'refund') {
            $case = $details['case_no'] ?? 0;
            abort_unless(is_int($case), 422);
            $deadline = $this->book ? $this->book->refundDeadline($case) : $this->dueSince;
            if ($deadline !== null) {
                $this->refundOrigins[$this->entry + 1] = compact('case', 'deadline');
            }
        }
        if (! $modern) {
            return null;
        }
        abort_unless($input['kind'] === 'reverse', 409);
        abort_if($this->delivery && ! $this->delivery->outcome && $this->delivery->gross === null, 409, 'Verify the in-flight delivery first');
        $origin = $this->refundOrigins[$input['original']] ?? null;
        if ($origin) {
            abort_if($this->due() !== 0, 409, 'Check the later unpaid balance first');
            abort_if(! $this->book && $this->dueSince && $this->dueSince !== $origin['deadline'], 409, 'Separate refund deadlines need review');
        } elseif ($this->book && $this->refund()) {
            abort_if($this->funds->freeReceipt($input['original']) < min($this->refund(), $input['amount']), 409, 'Check which refund uses this receipt');
        }

        return $origin;
    }

    /** @param array<string,mixed> $input
     * @return array<int,int> */
    private function applyPayment(array $input): array
    {
        $amount = $input['amount'];
        $kind = $input['kind'];
        $original = $input['original'];
        $exact = (bool) $input['exact_agreed'];
        abort_unless($this->revision > 0 && $input['actor'] === 'owner:1'
            && $input['epoch'] > 0 && $amount > 0 && $amount <= Funds::MAX, 409, 'Payment review required');
        $next = $this->entry + 1;
        $parts = [];
        if ($kind === 'receipt') {
            abort_if($this->closed === 'cancel', 409, 'Payment review required');
            $this->funds->receive($next, $amount);
        } elseif ($kind === 'refund') {
            abort_if(($amount % 100 || $this->refund() % 100) && ! $exact, 422, 'Agree exact amount');
            $parts = $this->funds->refund($next, $amount, $this->refund());
        } else {
            abort_unless($kind === 'reverse' && is_int($original) && ! $this->delivery?->courierCredit($original) && ! $this->book?->courierCredit($original), 422);
            $parts = $this->funds->reverse($original, $amount);
        }
        $this->version++;

        return $parts;
    }

    private function expected(): int
    {
        if ($this->originalExpected !== null) {
            return $this->originalExpected;
        }
        $direct = 0;
        foreach ($this->funds->sources() as $entry => $amount) {
            if (! $this->delivery?->courierCredit($entry)) {
                $direct += $amount;
            }
        }

        return max(0, (int) $this->total - $direct);
    }

    /**
     * Replayed facts after each verified event, for event-dated insights.
     *
     * @return list<array{entry:int,kind:string,at:string,amount:?int,courier:bool,refundCorrection:bool,parcels:int,merchandise:int,fees:int,units:array<int,int>}>
     */
    public function timeline(): array
    {
        return $this->timeline;
    }

    public function reportedDay(): ?string
    {
        return $this->delivery?->status()['day'] ?? null;
    }

    /** @return array{parcels:int,merchandise:int,fees:int,units:array<int,int>} */
    public function recognized(): array
    {
        if ($this->book) {
            return $this->book->recognized();
        }
        if ($this->delivery === null || $this->delivery->outcome === null) {
            return ['parcels' => 0, 'merchandise' => 0, 'fees' => 0, 'units' => []];
        }

        return ['parcels' => (int) (array_sum($this->delivery->acceptedSkus()) > 0), 'merchandise' => $this->delivery->acceptedMerchandise(), 'fees' => (int) $this->delivery->status()['fee'],
            'units' => array_filter($this->delivery->acceptedSkus())];
    }

    /** @return array<string,mixed>|null */
    public function customerDelivery(): ?array
    {
        if (! $this->delivery) {
            return null;
        }
        $status = $this->delivery->status();
        $status = $this->book?->outstanding($status) ?? $status;
        $status['lines'] = array_map(fn ($line) => array_intersect_key($line, array_flip(['accepted', 'returning', 'missing', 'net', 'accounted'])), $status['lines']);

        $cases = $this->book?->display(true) ?? [];

        return $status + ['total' => $this->total, 'cases' => $cases,
            'verified' => $this->delivery->gross !== null && ! in_array(false, array_column($cases, 'verified'), true)];
    }

    /** @return array<string,array<string,mixed>> */
    public function receivables(): array
    {
        $rows = [];
        $original = $this->delivery ?? abort(409, 'Payment review required');
        foreach ([$original->receivable($this->expected()), ...($this->book?->receivables() ?? [])] as $row) {
            $rows[$this->id.'-'.$row['shipment']] = $row + ['order' => $this->id, 'finance' => $this->version];
        }

        return $rows;
    }

    /**
     * Each parcel adjustment releases only the previous live assignment and
     * reassigns against the revised debt. Refunds consume only the surplus.
     * Replay derives the split again and verifies both immutable records.
     *
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $details
     * @return array{array<string,mixed>,array<string,mixed>}
     */
    private function post(array $input, array $details): array
    {
        $delivery = $this->delivery ?? abort(409, 'Payment review required');
        $kind = $input['kind'];
        $next = $this->entry + 1;
        $before = $this->total;
        if ($kind === 'case' && ! $this->book) {
            abort_unless($this->total !== null && $delivery->outcome !== null, 409, 'Check case stage');
            $this->originalExpected = $this->expected();
            $this->book = new CaseBook($this->id, $delivery, $this->total);
            $this->book->beginRefund($this->refund(), $this->dueSince);
        }
        abort_if(! $this->book && isset($details['case_no']), 422);
        $modern = ($details['correction_version'] ?? null) === 6;
        $origin = $this->paymentOrigin($input, $details, $modern);
        $frozen = $this->book?->frozen() ?? [];
        $released = $kind === 'refund' ? [] : $this->funds->release();
        $review = ($details['settlement_review'] ?? false) === true;
        if ($review) {
            abort_unless($kind === 'collection' || ($kind === 'case' && $details['step'] === 'collection'), 409);
            if ($kind === 'case') {
                $this->book->reopen($details['case_no']);
            }
        }
        $parts = [];
        if ($kind === 'case') {
            $parts = $this->book->apply($details, $next, $input['created_at'], $this->funds, $review);
            $input['amount'] = $this->total = $this->book->total();
            $this->version++;
        } elseif ($kind === 'outcome') {
            abort_if($this->book?->committed(), 409, 'Case depends on outcome');
            abort_unless(is_bool($details['agreed'] ?? false), 422, 'Agree outcome first');
            $this->total = $input['amount'] = $delivery->outcome($details, $next, $input['created_at']);
            $this->book?->resetTotal($this->total);
            $this->originalExpected = null;
            $this->version++;
        } elseif ($kind === 'collection') {
            abort_if($this->book?->committed() && $delivery->collection !== null && ! $review, 409, 'Case depends on outcome');
            abort_unless(($details['withdraw'] ?? false) === ($input['amount'] === null), 422, 'Check gross collection');
            abort_if($review && $this->book?->committed() && $input['amount'] === null, 409, 'Outstanding case work');
            $parts = $delivery->collect($details, $next, $input['amount'], $this->funds, $input['created_at']);
            $this->version++;
        } else {
            if ($kind !== 'refund') {
                abort_unless(($details['reason'] ?? null) === ($kind === 'receipt' ? 'late' : 'correction'), 409, 'Check correction');
            }
            $parts = $this->applyPayment($input);
        }
        $assigned = $kind === 'refund' ? [] : ($this->book?->allocate($this->funds, $review, $modern) ?? $this->funds->allocate(min((int) $this->total, $this->funds->net())));
        if ($modern || ($kind === 'receipt' && ! isset($input['entry']))) {
            abort_if($frozen !== ($this->book?->frozen() ?? []), 409, 'Verify the in-flight replacement COD first');
            if ($modern) {
                foreach ($frozen as $number => $_) {
                    abort_if(($assigned[$number] ?? []) !== ($this->assigned[$number] ?? []), 409, 'Verify the in-flight replacement COD first');
                }
            }
        }
        if ($kind !== 'refund' && $this->book) {
            $this->assigned = $assigned;
        }
        $this->book?->reconcile($this->refund(), $next, $kind, $details, $input['original'], $input['created_at'], $origin['deadline'] ?? null);
        if ($origin && ! $this->book) {
            $this->dueSince = $origin['deadline'];
        }
        $allocation = ['version' => 2, 'parcel' => $delivery->handover, 'previous' => $next - 1,
            'released' => $released, 'receipts' => $parts, 'assigned' => $assigned, 'obligation' => $this->total,
            'adjustment' => $this->total - $before, 'source' => $details];
        if ($this->book) {
            $allocation['version'] = 3;
            $allocation['tasks'] = $this->book->tasks($next);
            if ($kind === 'case') {
                $no = $details['case_no'] ?? $next;
                $allocation['case'] = $this->book->cases[$no];
                $allocation['restock'] = $this->book->restock;
                if (CaseBook::isReplacementCase($this->book->cases[$no])) {
                    $allocation['version'] = 5;
                    $allocation['origin'] = $this->book->cases[$no]['origin'];
                    $allocation['source_liabilities'] = $this->book->sourceLiabilities();
                }
            } elseif ($kind === 'refund' && is_int($details['case_no'] ?? null)) {
                $targetCase = $this->book->cases[$details['case_no']] ?? null;
                if (is_array($targetCase) && CaseBook::isReplacementCase($targetCase)) {
                    $allocation['version'] = 5;
                    $allocation['source_liabilities'] = $this->book->sourceLiabilities();
                }
            }
        }
        $promotionAdjustment = null;
        if ($kind === 'outcome') {
            $allocation['accepted'] = $delivery->status()['lines'];
            $promotionAdjustment = $delivery->lastAdjustment();
        } elseif ($kind === 'case' && $this->book) {
            $promotionAdjustment = $this->book->lastAdjustment();
        }
        if ($promotionAdjustment !== null) {
            $allocation['version'] = 4;
            $allocation['promotion_adjustment'] = $promotionAdjustment;
        }
        if ($modern) {
            $allocation['version'] = 6;
            $allocation['source_liabilities'] = $this->book?->sourceLiabilities();
            $allocation['refund_origin'] = $origin;
        }
        $event = $this->event($input, $allocation, (bool) $input['exact_agreed']);
        $report = $delivery->report($event, $details, (int) $this->due(), $this->expected());
        if ($this->book) {
            $report['due'] = $this->book->originalDue;
            foreach ($this->book->processed() as $field => $count) {
                $report[$field] -= $count;
            }
        }
        if ($kind !== 'case') {
            $this->reports[] = ['entry' => $next, 'kind' => $kind, 'created_at' => $input['created_at'],
                'amount' => $input['amount'], 'details' => $details, 'state' => $delivery->state];
        }

        return [$event, $report];
    }

    /** @param array<string,mixed> $source
     * @param array<mixed> $allocation
     * @return array<string,mixed> */
    private function event(array $source, array $allocation, bool $exact): array
    {
        $due = $this->refund();
        $this->dueSince = $this->book ? $this->book->deadline() : ($due ? ($this->dueSince ?? $source['created_at']) : null);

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
        return ['total' => $this->total, 'paid' => $this->funds->paid, 'returned' => $this->funds->returned,
            'net' => $this->funds->net(), 'due' => $this->due(), 'refund' => $this->refund()];
    }

    /** @return array<string,mixed> */
    public function studio(): array
    {
        $history = [];
        foreach ($this->payments as $row) {
            $review = $this->corrections->open[$row->entry] ?? null;
            $proof = $row->proof === null ? null : Crypt::decryptString($row->proof);
            if ($row->kind === 'reverse' && $proof !== null && json_decode($row->allocation, true)['version'] === 6) {
                $proof = json_decode($proof, true, flags: JSON_THROW_ON_ERROR)['proof'];
            }
            $history[] = ['entry' => $row->entry, 'kind' => $row->kind, 'amount' => $row->amount, 'method' => $row->method,
                'proof' => $proof, 'original' => $row->original,
                'reviews' => $this->corrections->history($row->entry),
                'active' => $row->original === null ? $this->active($row) : 0,
                'review' => $review ? ['seq' => $review->seq, 'amount' => $review->amount, 'reason' => $review->reason,
                    'proof' => json_decode(Crypt::decryptString($review->proof), true, flags: JSON_THROW_ON_ERROR)['proof']] : null,
                'created_at' => $row->created_at, 'revision' => $row->revision,
                'available' => $this->funds->available($row->entry)];
        }

        $delivery = $this->delivery?->studio($this->expected());
        if ($this->book) {
            $delivery = $this->book->outstanding($delivery);
        }

        $cases = $this->book?->display(false) ?? [];
        foreach ($cases as &$case) {
            $case['payment_review'] = $this->needsReview($case['number']);
        }
        unset($case);

        return $this->summary() + ['cases' => $cases,
            'eligible' => $this->book?->eligible() ?? ($delivery ? array_column($delivery['lines'], null, 'line') : []),
            'eligible_replacements' => $this->book ? array_values($this->book->eligibleReplacements()) : [],
            'ordinaryRefund' => $this->book?->refundLimit(0) ?? $this->refund(),
            'dependent' => $this->book?->committed() ?? false, 'delivery' => $delivery, 'reports' => array_reverse($this->reports), 'history' => array_reverse($history), 'since' => $this->dueSince, 'version' => $this->version];
    }

    private function needsReview(int $number): bool
    {
        foreach ($this->corrections->open as $entry => $row) {
            if (($this->refundOrigins[$entry]['case'] ?? null) === $number || isset($this->assigned[$number][$entry])) {
                return true;
            }
            foreach ($this->payments as $payment) {
                if (($this->refundOrigins[$payment->entry]['case'] ?? null) === $number
                    && isset(json_decode($payment->allocation, true, flags: JSON_THROW_ON_ERROR)['receipts'][$entry])) {
                    return true;
                }
            }
        }

        return false;
    }

    // Latest immutable projection only. Partial refunds keep the opening deadline.
    public static function queue(): Builder
    {
        return DB::table('financial_events as f')->whereNotNull('f.due_since')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('financial_events as newer')
                ->whereColumn('newer.order_id', 'f.order_id')->whereColumn('newer.entry', '>', 'f.entry'));
    }

    /**
     * Authoritative server-side preview for recording or correcting a delivery outcome.
     * Binds the returned consent fingerprint to order version, revision, finance version, and exact calculation.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public static function previewOutcome(Channel $channel, #[SensitiveParameter] array $input): array
    {
        abort_unless(DB::transactionLevel() >= 1, 403);
        $channel->ownerEpoch();
        $channel->authorize();
        $order = DB::table('orders')->where('reference', $input['reference'])->lockForUpdate()->first();
        abort_unless($order && $order->version === $input['version'] && $order->revision === $input['revision'], 409, 'Stale order');
        abort_unless($order->payment_state === 'none', 409, 'Payment review required');
        $ledger = self::read($order, true);
        $ledger->current($input['finance'] ?? null);
        abort_unless($ledger->delivery !== null, 409, 'Invalid order state');
        abort_if($ledger->book?->committed(), 409, 'Case depends on outcome');
        $details = array_intersect_key($input, array_flip(['day', 'fee', 'lines', 'agreed', 'previous', 'reason']));
        $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');

        return $ledger->buildOutcomePreview($order, $details, $now);
    }

    /**
     * Authoritative server-side preview for approving a requested after-sales case.
     * Returns both original-net and safeguarded retained-basket options (when applicable),
     * each with its own consent fingerprint bound to order, finance, and case versions.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public static function previewCaseApproval(Channel $channel, #[SensitiveParameter] array $input): array
    {
        abort_unless(DB::transactionLevel() >= 1, 403);
        $channel->ownerEpoch();
        $channel->authorize();
        abort_unless(($input['step'] ?? null) === 'approve', 422);
        $stock = CaseStock::lock($input);
        $order = DB::table('orders')->where('reference', $input['reference'])->lockForUpdate()->first();
        abort_unless($order && $order->version === $input['version'] && $order->revision === $input['revision'], 409, 'Stale order');
        abort_unless($order->payment_state === 'none', 409, 'Payment review required');
        $ledger = self::read($order, true);
        $ledger->current($input['finance'] ?? null);
        abort_unless($ledger->delivery !== null && $ledger->book !== null, 409, 'Invalid order state');
        $details = $stock->prepare($input, preview: true);

        return $ledger->buildCaseApprovalPreview($order, $details, preview: true);
    }

    /**
     * @param  array<string,mixed>  $details
     * @return array<string,mixed>
     */
    private function buildOutcomePreview(object $order, array $details, string $now): array
    {
        $delivery = $this->delivery ?? abort(409, 'Invalid order state');
        $calc = $delivery->previewOutcome($details, $now);
        $total = (int) $calc['total'];
        $paidNet = $this->funds->net();
        $delta = $total - (int) $this->total;
        $fingerprint = self::consentFingerprint([
            'scope' => 'outcome',
            'reference' => (string) $order->reference,
            'version' => (int) $order->version,
            'revision' => (int) $order->revision,
            'finance' => $this->version,
            'previous' => $details['previous'] ?? null,
            'reason' => $details['reason'] ?? null,
            'day' => $calc['day'],
            'fee' => $calc['fee'],
            'state' => $calc['state'],
            'lines' => $calc['lines'],
            'total' => $total,
            'promotion_adjustment' => $calc['promotion_adjustment'],
        ]);

        return [
            'reference' => (string) $order->reference,
            'version' => (int) $order->version,
            'revision' => (int) $order->revision,
            'finance' => $this->version,
            'previous_total' => (int) $this->total,
            'delta' => $delta,
            'paid_net' => $paidNet,
            'due' => max(0, $total - $paidNet),
            'refund' => max(0, $paidNet - $total),
            'fingerprint' => $fingerprint,
        ] + $calc;
    }

    /**
     * @param  array<string,mixed>  $details
     * @return array<string,mixed>
     */
    private function buildCaseApprovalPreview(object $order, array $details, bool $preview): array
    {
        $book = $this->book ?? abort(409, 'Invalid order state');
        $caseNo = (int) $details['case_no'];
        $payload = $details['payload'];
        $calc = $book->previewApproval($caseNo, $payload, (int) $this->total, $this->funds->net(), $preview);
        $line = $payload['line'] ?? null;
        foreach (['original_net', 'retained_basket'] as $optKey) {
            $opt = $calc['options'][$optKey] ?? null;
            if (! is_array($opt)) {
                continue;
            }
            if ($opt['allowed'] === true) {
                $calc['options'][$optKey]['fingerprint'] = self::consentFingerprint([
                    'scope' => 'case_approve',
                    'reference' => (string) $order->reference,
                    'version' => (int) $order->version,
                    'revision' => (int) $order->revision,
                    'finance' => $this->version,
                    'case_no' => $caseNo,
                    'source' => $calc['source'],
                    'reason' => $calc['reason'],
                    'treatment' => $opt['treatment'],
                    'fee' => $calc['replacement_fee'],
                    'replacement_sku' => is_array($line) ? $line['sku_id'] : null,
                    'replacement_quantity' => is_array($line) ? $line['quantity'] : null,
                    'replacement_unit_price' => is_array($line) ? $line['unit_price'] : null,
                    'replacement_line_total' => is_array($line) ? $line['line_total'] : null,
                    'credit' => $opt['credit'],
                    'remaining_merchandise_liability' => $opt['remaining_merchandise_liability'],
                    'would_increase_liability' => $opt['would_increase_liability'],
                    'liability_increase_suppressed' => $opt['liability_increase_suppressed'],
                ] + (isset($calc['origin']) ? ['origin' => $calc['origin']] : []));
            } else {
                $calc['options'][$optKey]['fingerprint'] = null;
            }
        }

        return [
            'reference' => (string) $order->reference,
            'version' => (int) $order->version,
            'revision' => (int) $order->revision,
            'finance' => $this->version,
        ] + $calc;
    }

    /** @param array<mixed> $payload */
    private static function consentFingerprint(array $payload): string
    {
        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    private function active(object $target): int
    {
        $amount = $target->amount;
        foreach ($this->payments as $payment) {
            if ($payment->original === $target->entry) {
                $amount -= $payment->amount;
            }
        }

        return $amount;
    }

    /** @return array<string,mixed> */
    private function position(): array
    {
        $buckets = [['number' => 0, 'due' => $this->book->originalDue ?? $this->due(),
            'refund' => $this->book?->refundLimit(0) ?? $this->refund(),
            'deadline' => $this->book ? $this->book->refundDeadline(0) : $this->dueSince]];
        foreach ($this->book?->tasks($this->entry) ?? [] as $task) {
            $buckets[] = ['number' => $task['case_no'], 'stage' => $task['stage'], 'due' => $task['due'],
                'refund' => $task['refund'], 'deadline' => $task['deadline']];
        }

        return $this->summary() + ['obligations' => $buckets];
    }

    /**
     * One locked simulation for both preview and confirmation. Never reuse
     * tentative state after a blocked allocation.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public static function correction(Channel $channel, #[SensitiveParameter] array $input, ?string $op): array
    {
        abort_unless(DB::transactionLevel() === 1, 403);
        $epoch = $channel->ownerEpoch();
        $channel->authorize();
        if ($op !== null) {
            abort_unless(DB::table('operations')->where('id', $op)->where('action', 'order.change')
                ->whereNull('result')->lockForUpdate()->exists(), 403);
        }
        $order = DB::table('orders')->where('reference', $input['reference'])->lockForUpdate()->first();
        abort_unless($order && $order->version === $input['version'] && $order->revision === $input['revision']
            && $order->payment_state === 'none', 409, 'Stale order');
        $ledger = self::read($order, true);
        $ledger->current($input['finance'] ?? null);
        $anchor = $ledger->entry;
        $original = $input['original'] ?? null;
        abort_unless(is_int($original) && $original > 0, 422);
        $target = null;
        foreach ($ledger->payments as $payment) {
            if ($payment->entry === $original && in_array($payment->kind, ['receipt', 'refund'], true)) {
                $target = $payment;
            }
        }
        abort_if($target === null, $ledger->delivery?->courierCredit($original) ? 422 : 409, 'Choose a direct payment or refund');
        $active = $ledger->active($target);
        $amount = $input['amount'] ?? null;
        $proof = $input['proof'] ?? null;
        $actual = $input['actual'] ?? null;
        $pending = $ledger->corrections->open[$original] ?? null;
        $clear = $input['action'] === 'clear_review';
        abort_unless(is_int($amount) && $amount > 0 && $amount <= ($clear ? $target->amount : $active), 409, 'Correction exceeds balance');
        abort_unless(($input['verified'] ?? null) === true && is_string($proof) && trim($proof) !== ''
            && preg_match('/\A[\pL\pN._ \/-]{1,80}\z/u', $proof)
            && is_int($actual) && $actual >= 0 && $actual <= Funds::MAX, 409, 'Verify the transfer and reference first');
        $data = ['kind' => 'reverse', 'operation_id' => $op, 'epoch' => $epoch, 'actor' => $channel->actor(),
            'amount' => $amount, 'original' => $original, 'method' => null, 'exact_agreed' => false,
            'proof' => Crypt::encryptString(json_encode(compact('proof', 'actual'), JSON_THROW_ON_ERROR)),
            'created_at' => DB::scalar('SELECT UTC_TIMESTAMP(6)')];
        if ($clear) {
            abort_unless($op !== null && $pending && $pending->seq === ($input['review'] ?? null)
                && $amount === $pending->amount && $actual === $active, 409, 'Check the active recording first');
            $seq = $ledger->corrections->append($anchor, $data, 'cleared', null, null);
            DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'finance.review']);

            return ['reference' => $order->reference, 'finance' => $ledger->version, 'cleared' => $seq];
        }

        $before = $ledger->position();
        $available = $ledger->funds->available($original);
        $event = $report = $reason = null;
        try {
            abort_unless($actual === $active - $amount, 409, 'The verified transfer would change. Check the actual amount first.');
            abort_if($amount > $available, 409, 'This receipt funded a refund. Check that transfer first.');
            if ($ledger->delivery) {
                [$event, $report] = $ledger->post($data, ['reason' => 'correction', 'correction_version' => 6]);
            } else {
                $event = $ledger->payment($data, true);
            }
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }
            $reason = $exception->getMessage();
        }
        $result = ['entry' => $original, 'kind' => $target->kind, 'recorded' => $target->amount, 'active' => $active,
            'available' => $available, 'amount' => $amount, 'actual' => $actual, 'before' => $before,
            'after' => $reason === null ? $ledger->position() : $before, 'blocked' => $reason,
            'pending' => $pending?->seq];
        $fingerprint = self::consentFingerprint(['correction-v6', $channel->actor(), $epoch, $order->id,
            $order->reference, $order->version, $order->revision, $input['finance'], $ledger->corrections->version,
            $proof, $result, $event['allocation'] ?? null]);
        if ($op === null) {
            return $result + ['fingerprint' => $fingerprint];
        }
        abort_unless(is_string($input['fingerprint'] ?? null) && hash_equals($fingerprint, $input['fingerprint']), 409, 'Preview the correction again');
        $seq = $ledger->corrections->append($anchor, $data, $reason !== null ? 'blocked' : 'applied', $reason, $event);
        if ($event === null) {
            DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'finance.review']);

            return ['reference' => $order->reference, 'finance' => $input['finance'], 'blocked' => true, 'review' => $seq];
        }
        if ($report !== null) {
            DB::table('parcel_reports')->insert($report);
            self::check($report, DB::table('parcel_reports')->where('operation_id', $op)->lockForUpdate()->sole());
        }
        $ledger->insert($event);
        if ($report !== null) {
            DB::table('redx_snapshots')->insert(['operation_id' => $op, 'shipments' => json_encode($ledger->receivables(), JSON_THROW_ON_ERROR)]);
            if ($ledger->book) {
                DB::table('case_tasks')->insert($ledger->book->tasks($ledger->entry));
            }
        }
        DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'finance.reverse']);

        return ['reference' => $order->reference, 'finance' => $ledger->version, 'entry' => $ledger->entry] + $ledger->summary();
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function record(Channel $channel, #[SensitiveParameter] array $input, string $op): array
    {
        abort_unless(DB::transactionLevel() === 1 && DB::table('operations')->where('id', $op)
            ->where('action', 'order.change')->whereNull('result')->lockForUpdate()->exists(), 403);
        $channel->ownerEpoch();
        $channel->authorize();
        abort_unless(in_array($input['action'], ['receipt', 'refund', 'collection', 'case', 'outcome'], true), 409, 'Preview the correction first');
        $stock = $input['action'] === 'case' ? CaseStock::lock($input) : null;
        $order = DB::table('orders')->where('reference', $input['reference'])->lockForUpdate()->first();
        abort_unless($order && $order->version === $input['version'] && $order->revision === $input['revision'], 409, 'Stale order');
        abort_unless($order->payment_state === 'none', 409, 'Payment review required');
        $ledger = self::read($order, true);
        $ledger->current($input['finance'] ?? null);
        $kind = $input['action'];
        $amount = $input['amount'] ?? null;
        $proof = $input['proof'] ?? null;
        $method = $input['method'] ?? null;
        $delivery = in_array($kind, ['collection', 'outcome', 'case'], true);
        abort_if($delivery && ! $ledger->delivery, 409, 'Invalid order state');
        abort_unless(($input['verified'] ?? null) === true
            && ($kind === 'case' || $kind === 'outcome' || (is_int($amount) && $amount >= ($kind === 'collection' ? 0 : 1) && $amount <= Funds::MAX)
                || ($kind === 'collection' && ($input['withdraw'] ?? false) === true && $amount === null))
            && (is_null($proof) || (is_string($proof) && preg_match('/\\A[\\pL\\pN._ \\/-]{1,80}\\z/u', $proof) && trim($proof) !== ''))
            && ($delivery || in_array($method, ['bank', 'cash', 'bkash', 'other'], true)), 422, 'Check amount');
        $data = ['kind' => $kind, 'amount' => $amount, 'operation_id' => $op,
            'original' => $input['original'] ?? null, 'method' => $method, 'actor' => $channel->actor(),
            'epoch' => $channel->ownerEpoch(), 'proof' => $proof === null ? null : Crypt::encryptString($proof),
            'exact_agreed' => ($input['exact_agreed'] ?? false) === true, 'created_at' => DB::scalar('SELECT UTC_TIMESTAMP(6)')];
        $evidence = [];
        $prior = null;
        if ($ledger->delivery) {
            $details = $stock?->prepare($input) ?? array_intersect_key($input, array_flip(['day', 'fee', 'lines', 'agreed', 'previous', 'reason', 'withdraw', 'case_no']));
            if ($kind === 'case' && $details['step'] === 'resolve') {
                abort_if($ledger->needsReview($details['case_no']), 409, 'Check payment evidence first');
            }
            if ($kind === 'outcome') {
                $submittedFp = $input['fingerprint'] ?? null;
                abort_if($submittedFp !== null && (! is_string($submittedFp) || ! preg_match('/\A[a-f0-9]{64}\z/', $submittedFp)), 422);
                if ($ledger->delivery->hasAdvancedMerchandisePromo() || $submittedFp !== null) {
                    abort_if($ledger->book?->committed(), 409, 'Case depends on outcome');
                    $preview = $ledger->buildOutcomePreview($order, $details, (string) $data['created_at']);
                    if ($preview['fingerprint_required'] || $submittedFp !== null) {
                        abort_unless(is_string($submittedFp) && hash_equals((string) $preview['fingerprint'], $submittedFp), 409, 'Review changed terms');
                    }
                    if ($ledger->delivery->hasAdvancedMerchandisePromo()) {
                        $details['adjustment_version'] = RetainedPricing::ADJUSTMENT_VERSION;
                    }
                }
            } elseif ($kind === 'case' && ($details['step'] ?? null) === 'request' && array_key_exists('origin', $details['payload'])) {
                abort_unless($ledger->book !== null, 409, 'Check return source');
                $details['payload']['origin'] = $ledger->book->canonicalOrigin($details['payload']['origin']);
            } elseif ($kind === 'case' && ($details['step'] ?? null) === 'approve') {
                $submittedFp = $details['payload']['fingerprint'] ?? null;
                unset($details['payload']['fingerprint']);
                $caseNo = (int) $details['case_no'];
                $caseRow = $ledger->book?->cases[$caseNo] ?? null;
                if ($ledger->book !== null && $caseRow !== null && $caseRow['stage'] === 'requested'
                    && ((! CaseBook::isReplacementCase($caseRow) && $ledger->delivery->hasAdvancedMerchandisePromo() && $caseRow['source'] === 'accepted') || $submittedFp !== null)) {
                    $preview = $ledger->buildCaseApprovalPreview($order, $details, preview: false);
                    if ($preview['fingerprint_required']) {
                        $treatment = $details['payload']['treatment'] ?? null;
                        abort_unless(is_string($treatment) && isset($preview['options'][$treatment]), 422, 'Review promotional return treatment');
                        $option = $preview['options'][$treatment];
                        abort_unless($option['allowed'] === true, 422, $option['blocked_reason'] ?? 'Review rights');
                        abort_unless(is_string($submittedFp) && is_string($option['fingerprint'])
                            && hash_equals($option['fingerprint'], $submittedFp), 409, 'Review changed terms');
                        $details['payload']['adjustment_version'] = RetainedPricing::ADJUSTMENT_VERSION;
                    } elseif ($submittedFp !== null) {
                        $option = $preview['options']['original_net'] ?? null;
                        abort_unless(is_array($option) && is_string($option['fingerprint'])
                            && hash_equals($option['fingerprint'], $submittedFp), 409, 'Review changed terms');
                    }
                }
            }
            if ($kind === 'receipt' && $amount > $ledger->due()) {
                // Surplus on a new direct transfer is order-level, never
                // assigned to a previously resolved merchandise return.
                $details['surplus_source'] = 'direct';
            }
            $review = $input['settlement'] ?? null;
            $collection = $kind === 'collection' || ($kind === 'case' && $details['step'] === 'collection');
            $journal = null;
            if (($collection && (isset($input['previous']) || isset($details['payload']['previous']))) || $review !== null) {
                abort_unless($collection, 422);
                $source = $kind === 'case' ? $details['payload'] : $input;
                $previous = $source['previous'] ?? null;
                $rows = $ledger->receivables();
                $key = array_search($previous, array_map(fn ($row) => $row['collection'], $rows), true);
                abort_unless(is_int($previous) && is_string($key) && ($source['reason'] ?? null) === 'correction'
                    && $rows[$key]['case_no'] === ($input['case_no'] ?? null), 409, 'Check correction');
                $journal = RedxBook::read(true);
                if ($review === null) {
                    abort_if($journal->affected($key) || isset($journal->blocked[$key]), 409, 'Review settlement');
                    $journal = null;
                } else {
                    abort_unless($review === $journal->version, 409, 'Review settlement');
                    $details['settlement_review'] = true;
                    $evidence = ['key' => $key, 'previous' => $previous, 'amount' => $source['amount'] ?? null,
                        'released' => $journal->affected($key)];
                    $prior = $journal->blocked[$key]['seq'] ?? null;
                }
            }
            try {
                [$event, $report] = $ledger->post($data, $details);
            } catch (HttpException $e) {
                // post() is pure replay. Discard its tentative state on a
                // spent source and retain the evidence, never a fake reversal.
                if (! $journal || ! in_array($e->getMessage(), ['Correction exceeds balance', 'Outstanding case work'], true)) {
                    throw $e;
                }
                $seq = $journal->append($op, $channel->ownerEpoch(), 'blocked', $prior, $evidence + ['reason' => $e->getMessage()]);

                return ['blocked' => true, 'seq' => $seq];
            }
            DB::table('parcel_reports')->insert($report);
            self::check($report, DB::table('parcel_reports')->where('operation_id', $op)->lockForUpdate()->firstOrFail());
            if ($kind === 'case' && ($details['step'] ?? null) === 'request' && $ledger->book !== null) {
                $originRecord = $ledger->book->originRecord($ledger->entry, $op, (string) $report['details']);
                if ($originRecord !== null) {
                    DB::table('case_origins')->insert($originRecord);
                    self::check($originRecord, DB::table('case_origins')->where('order_id', $order->id)->where('case_no', $ledger->entry)->lockForUpdate()->firstOrFail());
                }
            }
        } else {
            abort_if(isset($input['reason']) || isset($input['case_no']), 422);
            $event = $ledger->payment($data);
        }
        $ledger->insert($event);
        if (isset($report)) {
            DB::table('redx_snapshots')->insert(['operation_id' => $op,
                'shipments' => json_encode($ledger->receivables(), JSON_THROW_ON_ERROR)]);
            if (isset($journal)) {
                $journal->append($op, $channel->ownerEpoch(), 'correct', $prior, $evidence + ['entry' => $ledger->entry]);
            }
        }
        if ($ledger->book) {
            if ($stock) {
                $no = $input['case_no'] ?? $ledger->entry;
                $stock->apply($input['step'], $ledger->book->cases[$no], $ledger->book->restock, $op, $channel->ownerEpoch());
            }
            DB::table('case_tasks')->insert($ledger->book->tasks($ledger->entry));
        }
        DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'finance.'.$input['action']]);

        return ['reference' => $order->reference, 'finance' => $ledger->version, 'entry' => $ledger->entry] + $ledger->summary();
    }
}
