<?php

declare(strict_types=1);

namespace App\Orders;

use App\Finance\Ledger;
use App\Integrity\Operation;
use App\Inventory\Inventory;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\PreservedOverridePrice;
use App\Pricing\Agreement;
use App\Pricing\Offers;
use App\Pricing\Rule;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Lifecycle
{
    private const ACTIONS = [
        'confirm' => [],
        'edit' => ['coupon', 'reprice', 'override', 'compare_live_automatic', 'items', 'zone', 'contact', 'agreed', 'fingerprint'],
        'pack' => ['checked'],
        'cancel' => [],
        'dispatch' => ['handed_over', 'tracking', 'exception', 'exception_verified', 'exact_agreed'],
        'receipt' => ['amount', 'method', 'proof', 'verified', 'reason'],
        'outcome' => ['lines', 'day', 'fee', 'agreed', 'verified', 'reason', 'previous', 'fingerprint'],
        'collection' => ['amount', 'verified', 'reason', 'previous', 'withdraw', 'settlement'],
        'refund' => ['amount', 'method', 'proof', 'verified', 'exact_agreed', 'case_no'],
        'case' => ['step', 'case_no', 'payload', 'verified', 'settlement'],
        'reverse' => ['amount', 'original', 'verified', 'actual', 'proof', 'fingerprint', 'reason'],
        'clear_review' => ['amount', 'original', 'verified', 'actual', 'proof', 'review'],
        'correct_tracking' => ['tracking'],
    ];

    /**
     * @param  array<string,mixed>  $command
     * @return array<string,mixed>
     */
    public function perform(Channel $channel, #[SensitiveParameter] string $key, #[SensitiveParameter] array $command): array
    {
        $channel->ownerEpoch();
        abort_unless(DB::transactionLevel() === 0 && strlen($key) === 32, 422);
        $bytes = json_encode($command, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $result = (new Operation)->run($channel->actor(), 'order.change', $key, $bytes,
            fn (string $op) => json_encode(self::transition($channel, $command, $op), JSON_THROW_ON_ERROR),
            $channel->authorize(...));

        return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
    }

    // Only inside the creating Instagram operation. No nested operation or pending commit.
    public static function confirmNew(Channel $channel, string $op, string $reference): void
    {
        $channel->ownerEpoch();
        abort_unless(DB::transactionLevel() === 1 && DB::table('order_revisions as r')
            ->join('orders as o', 'o.id', 'r.order_id')->join('operations as p', 'p.id', 'r.operation_id')
            ->where('o.source', 'instagram')->where('o.reference', $reference)->where('p.id', $op)
            ->where('p.action', 'order.pending')->whereNull('p.result')->exists(), 403);
        self::transition($channel, ['action' => 'confirm', 'reference' => $reference, 'revision' => 1, 'version' => 1], $op);
    }

    /**
     * @param  array<string,mixed>  $command
     * @return array<string,mixed>
     */
    public function preview(Channel $channel, #[SensitiveParameter] array $command): array
    {
        $channel->ownerEpoch();

        return DB::transaction(function () use ($channel, $command) {
            $channel->authorize();

            return self::transition($channel, $command, null);
        }, 3);
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private static function transition(Channel $channel, #[SensitiveParameter] array $input, ?string $op): array
    {
        $action = $input['action'] ?? null;
        $reference = $input['reference'] ?? null;
        abort_unless(is_string($action) && isset(self::ACTIONS[$action])
            && is_string($reference) && preg_match('/\A[a-f0-9]{32}\z/', $reference)
            && is_int($input['version'] ?? null) && is_int($input['revision'] ?? null)
            && array_diff(array_keys($input), ['action', 'reference', 'revision', 'version', 'finance'], self::ACTIONS[$action]) === [], 422);

        if ($action === 'reverse' || $action === 'clear_review') {
            abort_unless(($input['reason'] ?? 'correction') === 'correction', 422);

            return Ledger::correction($channel, $input, $op);
        }
        if (in_array($action, ['receipt', 'refund', 'outcome', 'collection', 'case'], true)) {
            if ($op === null) {
                if ($action === 'outcome') {
                    return Ledger::previewOutcome($channel, $input);
                }
                if ($action === 'case' && ($input['step'] ?? null) === 'approve') {
                    return Ledger::previewCaseApproval($channel, $input);
                }
                abort(422);
            }

            return Ledger::record($channel, $input, $op);
        }

        if (in_array($action, ['confirm', 'edit', 'cancel'], true)) {
            Offers::lock();
        }
        // Discover immutable lines without holding an order lock across a stock wait.
        $order = DB::table('orders')->where('reference', $reference)->first();
        abort_unless($order && $order->version === $input['version'] && $order->revision === $input['revision'], 409, 'Stale order');
        $revision = DB::table('order_revisions')->where('order_id', $order->id)->where('revision', $order->revision)->firstOrFail();
        $lines = Snapshot::lines($revision->id);
        $basket = Snapshot::quantities($lines);
        $target = $basket;
        $policy = null;
        if ($action === 'edit') {
            abort_unless(is_array($input['items'] ?? null), 422);
            $target = Quote::basket($input['items']);
            $policy = DB::table('order_policy')->where('id', 1)->sharedLock()->first();
        }
        $selection = Selection::lock(array_keys($basket + $target));
        $current = DB::table('orders')->where('id', $order->id)->lockForUpdate()->firstOrFail();
        abort_if($current->version !== $order->version || $current->revision !== $order->revision
            || $current->status !== $order->status, 409, 'Stale order');
        $allocation = Allocation::verify($current, $selection, $basket);
        if (in_array($action, ['confirm', 'pack', 'dispatch'], true)) {
            $selection->verifyIdentity($lines);
        }
        $from = $current->status;
        $next = match (true) {
            $action === 'confirm' && $from === 'pending' => 'confirmed',
            $action === 'pack' && $from === 'confirmed' => 'packed',
            $action === 'dispatch' && $from === 'packed', $action === 'correct_tracking' && $from === 'dispatched' => 'dispatched',
            $action === 'cancel' && in_array($from, ['pending', 'confirmed', 'packed'], true) => 'cancelled',
            $action === 'edit' && in_array($from, ['pending', 'confirmed', 'packed'], true) => $from === 'pending' ? 'pending' : 'confirmed',
            default => abort(409, 'Invalid order state'),
        };
        // The legacy flag remains a hard stop for unrecognized history. Money
        // lives in its own append-only stream, locked after stock and order.
        abort_if($current->payment_state !== 'none' && $action !== 'correct_tracking', 409, 'Payment review required');
        $ledger = Ledger::read($current, true);
        $ledger->current($input['finance'] ?? 0);
        $exact = ($input['exact_agreed'] ?? false) === true;
        if ($action === 'dispatch') {
            $bare = $op === null && ! array_intersect(array_keys($input), self::ACTIONS['dispatch']);
            $ledger->handover($exact, $bare);
        }
        $proposal = null;
        $tracking = null;
        $exception = null;
        if ($action === 'edit') {
            if (array_key_exists('compare_live_automatic', $input)) {
                abort_unless($op === null && is_bool($input['compare_live_automatic']), 422);
            }
            $proposal = Amendment::propose($current, $revision, $lines, $target, $selection, $policy, $input, $channel);
            abort_if(! $proposal->terms['delivery_agreed'] && $ledger->summary()['net'] > 0, 409, 'Agree delivery first');
        } elseif ($action === 'confirm') {
            abort_unless($revision->delivery_agreed, 409, 'Agree delivery first');
            if ($op === null) {
                foreach ($basket as $sku => $quantity) {
                    $selection->sale($sku, $quantity, price: false);
                }
            }
        } elseif ($action === 'pack' || $action === 'dispatch') {
            $allocation->packable();
            abort_unless($revision->delivery_agreed, 409, 'Agree delivery first');
        }
        $price = Agreement::display($revision, studio: true);
        if ($next === 'confirmed') {
            $nextCampaigns = $proposal ? Agreement::priceCampaigns($proposal->price, 0) : Agreement::selectedCampaigns($revision, 0);
            $heldCampaigns = $from === 'pending' ? [] : Agreement::selectedCampaigns($revision, 0);
            Offers::availableAll($nextCampaigns, $heldCampaigns);
        }
        if ($op === null) {
            // A bare preview checks readiness. Supplied final fields must pass the write guards.
            if ($action === 'dispatch' && array_intersect(array_keys($input), self::ACTIONS['dispatch'])) {
                self::tracking($input);
                abort_unless(($input['handed_over'] ?? null) === true, 422, 'Confirm actual handover');
            }
            if ($action === 'pack' && array_key_exists('checked', $input)) {
                abort_unless($input['checked'] === true, 422, 'Check packed items');
            }
            $preview = ['reference' => $reference, 'version' => $order->version, 'revision' => $order->revision, 'balance' => $ledger->summary(),
                'status' => $from, 'price' => $price, 'lines' => $lines, 'total_min' => $revision->total_min, 'total_max' => $revision->total_max];
            $currentOverride = Agreement::overrideSummary($revision);
            if ($currentOverride !== null) {
                $preview['override'] = $currentOverride;
            }
            if ($proposal) {
                $proposalData = [
                    'price' => Agreement::displayPrice($proposal->price, studio: true),
                    'lines' => $proposal->lines,
                    'terms' => $proposal->terms,
                    'fingerprint' => $proposal->fingerprint,
                    'pricing_basis' => $proposal->basis,
                ];
                if ($proposal->price instanceof OverridePrice || $proposal->price instanceof PreservedOverridePrice) {
                    $proposalData['selection_mode'] = $proposal->price->selectionMode();
                    $proposalData['override'] = $proposal->price instanceof OverridePrice
                        ? OverridePrice::studioSummary($proposal->price->data)
                        : PreservedOverridePrice::studioSummary($proposal->price->data);
                }
                if ($current->source === 'instagram' && Offers::overrideEnabled()) {
                    $revData = Agreement::data($revision);
                    $proposalCoupon = array_key_exists('coupon', $input) ? Rule::coupon($input['coupon']) : ($revData['coupon'] ?? null);
                    $proposalData['selection_mode'] ??= 'automatic';
                    if (! array_key_exists('override', $proposalData)) {
                        $proposalData['override'] = null;
                    }
                    $proposalData['override_options'] = Agreement::studioOverrideOptions(
                        Agreement::scope($proposal->lines),
                        $proposal->price->fees(),
                        $from === 'pending' ? [] : Agreement::selectedCampaigns($revision, 0),
                        $proposalCoupon,
                    );
                }
                if (($input['compare_live_automatic'] ?? false) === true) {
                    $revData = Agreement::data($revision);
                    $proposalCoupon = array_key_exists('coupon', $input) ? Rule::coupon($input['coupon']) : ($revData['coupon'] ?? null);
                    $proposalData['live_automatic_alternative'] = Agreement::liveAutomaticComparison(
                        Agreement::scope($proposal->lines),
                        $proposal->price->fees(),
                        $from === 'pending' ? [] : Agreement::selectedCampaigns($revision, 0),
                        $proposalCoupon,
                        $proposal->price,
                    );
                }
                $preview['proposal'] = $proposalData;
            }

            return $preview;
        }

        $number = $order->revision;
        $changes = [];
        if ($proposal) {
            $changes['duplicate_key'] = $proposal->agree($current, $op, $input);
            $number++;
        }
        if ($action === 'confirm' || ($action === 'edit' && $next === 'confirmed')) {
            $allocation->replace($target, $number);
        } elseif ($action === 'cancel') {
            $allocation->release();
        } elseif ($action === 'pack') {
            abort_unless(($input['checked'] ?? null) === true, 422, 'Check packed items');
        } elseif ($action === 'dispatch' || $action === 'correct_tracking') {
            [$tracking, $exception] = self::tracking($input);
            if ($action === 'dispatch') {
                abort_unless(($input['handed_over'] ?? null) === true, 422, 'Confirm actual handover');
                $allocation->dispatch($op, $channel->ownerEpoch());
            }
        }

        $version = $order->version + 1;
        $updated = DB::table('orders')->where('id', $order->id)->where('version', $order->version)
            ->update($changes + ['revision' => $number, 'version' => $version, 'status' => $next]);
        abort_unless($updated === 1, 409, 'Stale order');
        DB::table('order_events')->insert([
            'order_id' => $order->id, 'revision' => $number, 'version' => $version, 'operation_id' => $op,
            'actor' => $channel->actor(), 'epoch' => $channel->ownerEpoch(), 'action' => $action,
            'previous' => $from, 'status' => $next, 'tracking' => $tracking,
        ]);
        if ($action === 'dispatch') {
            DB::table('parcels')->insert(['order_id' => $order->id, 'revision' => $number, 'operation_id' => $op,
                'cod' => $ledger->due(), 'exception' => $exception]);
        }
        if (in_array($action, ['edit', 'cancel', 'dispatch'], true)) {
            Ledger::read(DB::table('orders')->find($order->id), true, $op, $exact);
        }
        DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'order.'.$action]);

        return ['reference' => $reference, 'version' => $version, 'revision' => $number, 'status' => $next];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{?string,?string}
     */
    private static function tracking(#[SensitiveParameter] array $input): array
    {
        if (isset($input['tracking'])) {
            abort_unless(! isset($input['exception']) && ! isset($input['exception_verified']) && is_string($input['tracking'])
                && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/', $input['tracking']), 422, 'Check tracking identifier');

            return [Crypt::encryptString($input['tracking']), null];
        }
        $note = $input['exception'] ?? null;
        abort_unless($input['action'] === 'dispatch' && ($input['exception_verified'] ?? null) === true
            && is_string($note) && mb_strlen(trim($note)) >= 8 && mb_strlen($note) <= 255
            && ! preg_match('/\p{C}/u', $note) && preg_match('/\p{L}/u', $note), 422, 'Tracking or verified exception required');

        return [null, Crypt::encryptString(trim($note))];
    }

    /**
     * Each row has its own random retry key. A failed row cannot roll back another.
     *
     * @param  array<mixed>  $rows
     * @return list<array<string,mixed>>
     */
    public function batch(Channel $channel, string $action, #[SensitiveParameter] array $rows, bool $preview = false): array
    {
        $channel->ownerEpoch();
        abort_unless(in_array($action, ['pack', 'dispatch'], true) && array_is_list($rows)
            && count($rows) <= 100 && DB::transactionLevel() === 0, 422);
        $results = [];
        foreach ($rows as $row) {
            try {
                $command = $row['command'] ?? null;
                abort_unless(is_array($command) && ($command['action'] ?? null) === $action && is_string($row['key'] ?? null), 422);
                $result = $preview ? $this->preview($channel, $command) : $this->perform($channel, $row['key'], $command);
                $results[] = ['ok' => true, 'result' => $result];
            } catch (HttpException $error) {
                $results[] = ['ok' => false, 'code' => $error->getStatusCode(), 'reason' => $error->getMessage() ?: 'Request declined'];
            } catch (DomainException) {
                $results[] = ['ok' => false, 'code' => 409, 'reason' => 'Retry key conflict'];
            } catch (QueryException) {
                $results[] = ['ok' => false, 'code' => 503, 'reason' => 'Retry this row with its original key'];
            }
        }

        return $results;
    }

    /** @return list<array{sku:int,shortage:?int,reference:string,quantity:int}> */
    public function shortages(Channel $channel): array
    {
        $channel->ownerEpoch();

        return DB::transaction(function () use ($channel) {
            $channel->authorize();
            $rows = DB::table('reservations as r')->join('orders as o', 'o.id', 'r.order_id')
                ->orderBy('r.sku_id')->orderBy('r.order_id')->get(['r.sku_id', 'r.quantity', 'o.reference']);
            $rows = $rows->concat(DB::table('replacement_holds as r')->join('orders as o', 'o.id', 'r.order_id')
                ->orderBy('r.sku_id')->orderBy('r.order_id')->get(['r.sku_id', 'r.quantity', 'o.reference']));
            $balances = Inventory::balances($rows->pluck('sku_id')->unique()->values()->all());
            $affected = [];
            foreach ($rows as $row) {
                $shortage = $balances[$row->sku_id]->shortage ?? null;
                if ($shortage === null || $shortage > 0) {
                    $affected[] = ['sku' => $row->sku_id, 'shortage' => $shortage, 'reference' => $row->reference, 'quantity' => $row->quantity];
                }
            }

            return $affected;
        }, 3);
    }
}
