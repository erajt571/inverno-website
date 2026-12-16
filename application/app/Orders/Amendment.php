<?php

declare(strict_types=1);

namespace App\Orders;

use App\Integrity\Poisha;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\OverrideRequest;
use App\Pricing\Advanced\PreservedOverridePrice;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Agreement;
use App\Pricing\NetPrice;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final readonly class Amendment
{
    /**
     * @param  list<array<string,mixed>>  $lines
     * @param  array<string,mixed>  $terms
     * @param  array<string,string>  $protected
     * @param  array{
     *     mode: string,
     *     explicit_reprice_available: bool,
     *     preserved_campaigns: list<int>,
     *     unpriced_added_skus: list<int>
     * }  $basis
     */
    private function __construct(
        public array $lines,
        public array $terms,
        public string $fingerprint,
        private array $protected,
        public NetPrice|AdvancedPrice|OverridePrice|PreservedOverridePrice $price,
        public array $basis,
    ) {}

    /**
     * Keep the oldest agreed units first. Only additional units take today's edition.
     *
     * @param  list<array<string,mixed>>  $old
     * @param  array<int,int>  $target
     * @param  array<string,mixed>  $input
     */
    public static function propose(object $order, object $revision, array $old, array $target, Selection $selection,
        ?object $policy, #[SensitiveParameter] array $input, ?Channel $channel = null): self
    {
        $remaining = $target;
        $lines = [];
        foreach ($old as $line) {
            $id = $line['sku_id'];
            $keep = min($line['quantity'], $remaining[$id] ?? 0);
            if ($keep > 0) {
                $remaining[$id] -= $keep;
                $line['quantity'] = $keep;
                $lines[$id][$line['edition_id']] = $line;
            }
        }
        foreach ($target as $id => $quantity) {
            $extra = $remaining[$id];
            if ($order->status === 'pending') {
                $selection->sale($id, $quantity, price: false);
            }
            if ($extra > 0) {
                $line = $selection->sale($id, $extra);
                $edition = $line['edition_id'];
                $line['quantity'] += $lines[$id][$edition]['quantity'] ?? 0;
                $lines[$id][$edition] = $line;
            }
        }
        $result = [];
        foreach ($target as $id => $quantity) {
            foreach ($lines[$id] as $line) {
                $amount = (new Poisha($line['unit_price']))->times($line['quantity']);
                $line['line_total'] = $amount->value;
                $result[] = $line;
            }
        }

        $original = json_decode(Crypt::decryptString($revision->contact), true, flags: JSON_THROW_ON_ERROR);
        $contact = $original;
        if (array_key_exists('contact', $input)) {
            abort_unless(is_array($input['contact']), 422);
            $contact = PendingOrders::contact($input['contact']);
        }
        $moved = array_intersect_key($original, array_flip(['district', 'area', 'address']))
            !== array_intersect_key($contact, array_flip(['district', 'area', 'address']));
        abort_if($moved && ! isset($input['zone']), 422, 'Check delivery zone');
        $zone = $input['zone'] ?? $revision->zone;
        abort_unless(in_array($zone, ['inside', 'outside', 'unknown'], true), 422);
        abort_if($zone === 'unknown' && $order->status !== 'pending', 409, 'Agree delivery first');
        $fees = Agreement::grossFees($revision);
        $version = $revision->policy_version;
        $text = $revision->terms;
        if ($zone !== $revision->zone || $moved) {
            abort_unless($policy !== null && trim($policy->terms) !== '', 409, 'Delivery terms unavailable');
            $version = $policy->version;
            $text = $policy->terms;
            $fees = $zone === 'unknown' ? [$policy->inside, $policy->outside] : [$policy->$zone];
        }
        $amended = Agreement::amendWithBasis($order, $revision, $old, $result, $fees, $input, $channel);
        $price = $amended['price'];
        $terms = ['policy_version' => $version, 'terms' => $text, 'zone' => $zone, 'delivery_agreed' => $zone !== 'unknown'] + $price->totals();
        $priceMaterial = match (true) {
            $price instanceof OverridePrice => ['override_edit', $channel?->actor(), $channel?->ownerEpoch(), $price->proposalSeal()],
            $price instanceof PreservedOverridePrice => ['preserved_override_edit', $channel?->actor(), $channel?->ownerEpoch(), $price->proposalSeal()],
            $price instanceof AdvancedPrice => $price->seal(),
            default => $price->data,
        };
        $bytes = json_encode([$order->reference, $order->version, $order->revision, $input['finance'] ?? 0, $result, $terms, $priceMaterial, $contact], JSON_THROW_ON_ERROR);

        return new self($result, $terms, hash_hmac('sha256', "edit\0".$bytes, Crypt::getKey()), Snapshot::protect($contact), $price, $amended['basis']);
    }

    /** @param array<string,mixed> $input */
    public function agree(object $order, string $op, #[SensitiveParameter] array $input): string
    {
        abort_unless(($input['agreed'] ?? null) === true && is_string($input['fingerprint'] ?? null)
            && hash_equals($this->fingerprint, $input['fingerprint']), 409, 'Review changed terms');
        if ($this->price instanceof OverridePrice && array_key_exists('override', $input)) {
            try {
                $req = OverrideRequest::fromInput($input['override'], requireCommitConsent: false, allowAutomatic: false);
                abort_unless($req !== null, 422);
                $req->assertCommitConsent($this->price->hasHigherPayable(), $this->price->removesDeliveryBenefit());
            } catch (PricingException $e) {
                abort($e->httpStatus, $e->getMessage());
            }
        }
        $extra = [];
        if ($this->price instanceof OverridePrice || $this->price instanceof PreservedOverridePrice) {
            $recordedAt = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $extra['agreed_at'] = $recordedAt;
            $extra['pricing'] = $this->price->withRecordedAt($recordedAt)->encode();
        } else {
            $extra['pricing'] = $this->price->encode();
        }
        Snapshot::append($order->id, $order->revision + 1, $op, $this->terms + $this->protected + $extra, $this->lines, $this->fingerprint);

        return Snapshot::duplicateKey($this->protected['phone_index'], $this->lines);
    }
}
