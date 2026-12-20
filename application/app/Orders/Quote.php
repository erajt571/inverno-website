<?php

declare(strict_types=1);

namespace App\Orders;

use App\Integrity\Poisha;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\OverrideRequest;
use App\Pricing\Agreement;
use App\Pricing\NetPrice;
use App\Pricing\Offers;
use App\Pricing\Rule;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class Quote
{
    // Defensive input and arithmetic bounds for the domain service.
    private const MAX_ROWS = 100;

    private const MAX_UNITS = 9999;

    /**
     * @param  list<array<string,mixed>>  $lines
     * @param  array<string,mixed>  $terms
     */
    private function __construct(public array $lines, public array $terms, public string $fingerprint, public NetPrice|AdvancedPrice|OverridePrice $price) {}

    /**
     * Both preview and submission take the same current reads inside their transaction.
     * Lock order after operation and optional owner: policy, products, editions, SKUs, stock.
     *
     * @param  array<mixed>  $items
     * @param  Zone|array<mixed>  $zone
     */
    public static function locked(
        Channel $channel,
        array $items,
        Zone|array $zone,
        #[\SensitiveParameter] mixed $coupon = '',
        #[\SensitiveParameter] ?OverrideRequest $override = null,
    ): self {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A quotation requires a transaction.');
        }
        if ($override !== null) {
            abort_unless($channel->source === 'instagram' && Offers::overrideEnabled(), 403, 'Promotional overrides unavailable');
        }
        $basket = self::basket($items);
        Offers::lock();
        $policy = DB::table('order_policy')->where('id', 1)->sharedLock()->first();
        abort_unless($policy && trim($policy->terms) !== '', 409);
        if (is_array($zone)) {
            $zone = Checkout::zone($zone, Checkout::configuredZones($policy->zones) ?? []);
        }

        $selection = Selection::lock(array_keys($basket));
        $lines = [];
        foreach ($basket as $id => $quantity) {
            $line = $selection->sale($id, $quantity);
            $lines[] = $line;
        }

        $fees = match ($zone) {
            Zone::Inside => [$policy->inside],
            Zone::Outside => [$policy->outside],
            Zone::Unknown => [$policy->inside, $policy->outside],
        };
        $gross = new Poisha(0);
        foreach ($lines as $row) {
            $gross = $gross->plus(new Poisha($row['line_total']));
        }
        $gross->plus(new Poisha(max($fees)));
        $scoped = Agreement::scope($lines);
        $couponDigest = Rule::coupon($coupon);

        if ($override !== null) {
            $epoch = $channel->ownerEpoch();
            $price = Agreement::evaluateLiveOverride($scoped, $fees, [], $couponDigest, $override, $channel->actor(), $epoch);
            $terms = ['policy_version' => $policy->version, 'terms' => $policy->terms,
                'zone' => $zone->value, 'delivery_agreed' => $zone !== Zone::Unknown] + $price->totals();
            $bytes = json_encode(['override_quote', $channel->actor(), $epoch, $zone->value, $lines, $terms, $price->proposalSeal()], JSON_THROW_ON_ERROR);

            return new self($lines, $terms, hash_hmac('sha256', "quote\0".$bytes, Crypt::getKey()), $price);
        }

        $price = Agreement::evaluateLive($scoped, $fees, [], $couponDigest);
        $terms = ['policy_version' => $policy->version, 'terms' => $policy->terms,
            'zone' => $zone->value, 'delivery_agreed' => $zone !== Zone::Unknown] + $price->totals();
        $priceMaterial = $price instanceof AdvancedPrice ? $price->seal() : $price->data;
        $bytes = json_encode([$channel->actor(), $lines, $terms, $priceMaterial], JSON_THROW_ON_ERROR);

        return new self($lines, $terms, hash_hmac('sha256', "quote\0".$bytes, Crypt::getKey()), $price);
    }

    /**
     * Studio-safe quotation payload for P4E2B2 presentation contracts.
     *
     * @param  ?array<string,mixed>  $overrideOptions
     * @return array<string,mixed>
     */
    public function studioPayload(?array $overrideOptions = null): array
    {
        $payload = [
            'lines' => $this->lines,
            'terms' => $this->terms,
            'fingerprint' => $this->fingerprint,
            'price' => Agreement::displayPrice($this->price, studio: true),
        ];
        if ($this->price instanceof OverridePrice || $overrideOptions !== null) {
            $payload['selection_mode'] = $this->price instanceof OverridePrice ? $this->price->selectionMode() : 'automatic';
            $payload['override'] = $this->price instanceof OverridePrice ? OverridePrice::studioSummary($this->price->data) : null;
        }
        if ($overrideOptions !== null) {
            $payload['override_options'] = $overrideOptions;
        }

        return $payload;
    }

    /**
     * @param  array<mixed>  $items
     * @return array<int,int>
     */
    public static function basket(array $items): array
    {
        abort_unless(array_is_list($items) && $items !== [] && count($items) <= self::MAX_ROWS, 422);
        $remaining = self::MAX_UNITS;
        $basket = [];
        foreach ($items as $item) {
            abort_unless(is_array($item) && count($item) === 2 && is_int($item['sku'] ?? null) && $item['sku'] > 0
                && is_int($item['quantity'] ?? null) && $item['quantity'] > 0 && $item['quantity'] <= $remaining, 422);
            $remaining -= $item['quantity'];
            $basket[$item['sku']] = ($basket[$item['sku']] ?? 0) + $item['quantity'];
        }
        ksort($basket, SORT_NUMERIC);

        return $basket;
    }
}
