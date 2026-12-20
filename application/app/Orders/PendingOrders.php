<?php

declare(strict_types=1);

namespace App\Orders;

use App\Finance\Ledger;
use App\Identity\GuestSecret;
use App\Integrity\Operation;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\OverrideRequest;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Agreement;
use App\Pricing\Offers;
use App\Pricing\Rule;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class PendingOrders
{
    private GuestSecret $secrets;

    // Inject from a separate secret store.
    public function __construct(#[SensitiveParameter] string $copyKey)
    {
        if (hash_equals(Crypt::getKey(), $copyKey)) {
            throw new InvalidArgumentException('A distinct guest key is required.');
        }
        $this->secrets = new GuestSecret($copyKey);
    }

    /**
     * @param  array<mixed>  $items
     * @param  Zone|array<mixed>  $zone
     */
    public function quote(
        Channel $channel,
        array $items,
        Zone|array $zone = Zone::Unknown,
        #[SensitiveParameter] mixed $coupon = '',
        #[SensitiveParameter] mixed $override = null,
    ): Quote {
        $overrideReq = null;
        if ($override !== null) {
            abort_unless($channel->source === 'instagram' && Offers::overrideEnabled(), 403, 'Promotional overrides unavailable');
            try {
                $overrideReq = OverrideRequest::fromInput($override, requireCommitConsent: false, allowAutomatic: true);
            } catch (PricingException $e) {
                abort($e->httpStatus, $e->getMessage());
            }
        }

        return DB::transaction(function () use ($channel, $items, $zone, $coupon, $overrideReq) {
            $channel->authorize();

            return Quote::locked($channel, $items, $zone, $coupon, $overrideReq);
        }, 3);
    }

    /**
     * Studio quotation transaction returning the authoritative quote alongside locked P4E2B2
     * override eligibility options when Instagram overrides are enabled.
     *
     * @param  array<mixed>  $items
     * @return array<string,mixed>
     */
    public function studioQuote(
        Channel $channel,
        array $items,
        Zone $zone = Zone::Unknown,
        #[SensitiveParameter] mixed $coupon = '',
        #[SensitiveParameter] mixed $override = null,
    ): array {
        $overrideReq = null;
        if ($override !== null) {
            abort_unless($channel->source === 'instagram' && Offers::overrideEnabled(), 403, 'Promotional overrides unavailable');
            try {
                $overrideReq = OverrideRequest::fromInput($override, requireCommitConsent: false, allowAutomatic: true);
            } catch (PricingException $e) {
                abort($e->httpStatus, $e->getMessage());
            }
        }

        return DB::transaction(function () use ($channel, $items, $zone, $coupon, $overrideReq) {
            $channel->authorize();
            $quote = Quote::locked($channel, $items, $zone, $coupon, $overrideReq);
            $options = null;
            if ($channel->source === 'instagram' && Offers::overrideEnabled()) {
                $options = Agreement::studioOverrideOptions(
                    Agreement::scope($quote->lines),
                    $quote->price->fees(),
                    [],
                    Rule::coupon($coupon),
                );
            }

            return $quote->studioPayload($options);
        }, 3);
    }

    /**
     * Keep exact request bytes for the digest. Zone is a server decision, outside the
     * request, so a committed retry survives changes to classification and policy.
     * A Requote rolls back the claim. Only a new affirmative request may accept it.
     */
    public function submit(
        Channel $channel,
        #[SensitiveParameter] string $key,
        #[SensitiveParameter] string $request,
        ?Zone $zone = Zone::Unknown,
        ?\Closure $beforeCreate = null,
    ): Receipt {
        return $this->place($channel, $key, $request, $zone, false, $beforeCreate);
    }

    public function createConfirmed(
        Channel $channel,
        #[SensitiveParameter] string $key,
        #[SensitiveParameter] string $request,
        Zone $zone,
    ): Receipt {
        $channel->ownerEpoch();

        return $this->place($channel, $key, $request, $zone, true);
    }

    private function place(Channel $channel, #[SensitiveParameter] string $key, #[SensitiveParameter] string $request, ?Zone $zone, bool $confirm, ?\Closure $beforeCreate = null): Receipt
    {
        $this->commitOrder($channel, $key, $request, $zone, $confirm, $beforeCreate);

        // Only an encrypted reference is replayed by Operation. Never copy the bearer
        // into its result or let a retry recover a replacement credential.
        return (new GuestAccess($this->secrets))->receipt($channel, $key, $confirm) ?? abort(403);
    }

    // Studio never needs a bearer to learn the committed order identity.
    // Even a subsequent link revocation must not turn a saved order into a failed retry.
    public function studio(Channel $channel, #[SensitiveParameter] string $key, #[SensitiveParameter] string $request, Zone $zone, bool $confirm): string
    {
        $channel->ownerEpoch();

        return $this->commitOrder($channel, $key, $request, $zone, $confirm, null, "studio\0".$zone->value."\0");
    }

    private function commitOrder(Channel $channel, #[SensitiveParameter] string $key, #[SensitiveParameter] string $request, ?Zone $zone, bool $confirm, ?\Closure $beforeCreate, string $scope = ''): string
    {
        abort_if(strlen($request) > 32768, 422);

        return (new Operation)->run($channel->actor(), 'order.pending', $key, $scope.($confirm ? "confirm\0".$request : $request),
            function (string $op) use ($channel, $request, $zone, $confirm, $beforeCreate): string {
                Offers::lock();
                if ($beforeCreate !== null) {
                    $beforeCreate();
                }
                abort_if($confirm && $zone === Zone::Unknown, 409, 'Agree delivery first');
                $input = json_decode($request, true, 12);
                abort_unless(is_array($input), 422);
                if (array_key_exists('bagRevision', $input)) {
                    abort_unless($channel->source === 'website' && is_string($input['bagRevision']) && Str::isUuid($input['bagRevision'], 4), 422);
                }
                $overrideReq = null;
                if (array_key_exists('override', $input)) {
                    abort_unless($channel->source === 'instagram' && Offers::overrideEnabled(), 403, 'Promotional overrides unavailable');
                    try {
                        $overrideReq = OverrideRequest::fromInput($input['override'], requireCommitConsent: false, allowAutomatic: false);
                    } catch (PricingException $e) {
                        abort($e->httpStatus, $e->getMessage());
                    }
                }
                abort_unless(count($input) === (isset($input['bagRevision']) ? 5 : 4) + (int) array_key_exists('coupon', $input) + (int) array_key_exists('override', $input)
                    && ($input['agreed'] ?? null) === true
                    && is_array($input['items'] ?? null) && is_array($input['contact'] ?? null)
                    && is_string($input['fingerprint'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $input['fingerprint']), 422);
                // Public submissions classify the address under the same policy lock as the quote.
                $zones = $zone === null ? Checkout::zones(lock: true) : null;
                $contact = self::contact($input['contact'], $zones);
                $quote = Quote::locked($channel, $input['items'], $zone ?? Checkout::zone($contact, $zones), $input['coupon'] ?? '', $overrideReq);
                if (! hash_equals($quote->fingerprint, $input['fingerprint'])) {
                    throw new Requote($quote);
                }
                if ($overrideReq !== null && $quote->price instanceof OverridePrice) {
                    try {
                        $overrideReq->assertCommitConsent($quote->price->hasHigherPayable(), $quote->price->removesDeliveryBenefit());
                    } catch (PricingException $e) {
                        abort($e->httpStatus, $e->getMessage());
                    }
                }

                return $this->persist($op, $channel, $quote, $contact, $confirm, $input['bagRevision'] ?? null);
            }, $channel->authorize(...));
    }

    /** @param array<string,string> $contact */
    private function persist(string $op, Channel $channel, Quote $quote, #[SensitiveParameter] array $contact, bool $confirm, ?string $bagRevision): string
    {
        $protected = Snapshot::protect($contact);
        $duplicateKey = Snapshot::duplicateKey($protected['phone_index'], $quote->lines);
        // Matching baskets already serialize on their SKUs. Use a current read after
        // those locks, even if discovery established an older repeatable-read view.
        // The shared state lock fixes which lookup generation is active until commit.
        $active = Lookup::writing()['active'];
        $duplicate = ($active === null
            ? DB::table('orders as o')->where('o.duplicate_key', $duplicateKey)
            : DB::table('order_duplicates as u')->join('orders as o', 'o.id', 'u.order_id')->where('u.generation', $active['version'])
                ->where('u.digest', Lookup::duplicate($active['key'], $contact['phone'], $quote->lines)))
            ->where('o.status', 'pending')->whereRaw('o.created_at >= UTC_TIMESTAMP(6) - INTERVAL 24 HOUR')->sharedLock()->first(['o.id']);
        $reference = bin2hex(random_bytes(16));
        $id = DB::table('orders')->insertGetId([
            'reference' => $reference, 'source' => $channel->source, 'revision' => null, 'status' => 'building',
            'duplicate_key' => $duplicateKey, 'possible_duplicate' => $duplicate !== null,
        ]);
        $extra = ['bag_revision' => $bagRevision];
        if ($quote->price instanceof OverridePrice) {
            $recordedAt = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $extra['agreed_at'] = $recordedAt;
            $extra['pricing'] = $quote->price->withRecordedAt($recordedAt)->encode();
        } else {
            $extra['pricing'] = $quote->price->encode();
        }
        Snapshot::append($id, 1, $op, $quote->terms + $protected + $extra, $quote->lines, $quote->fingerprint);
        DB::table('orders')->where('id', $id)->update(['status' => 'pending', 'revision' => 1]);
        Ledger::read(DB::table('orders')->find($id), true, $op);
        DB::table('guest_credentials')->insert(['order_id' => $id, 'epoch' => 1, 'restore_epoch' => GuestAccess::restoreEpoch()] + $this->secrets->issue('order:'.$reference.':1'));
        if ($confirm) {
            Lifecycle::confirmNew($channel, $op, $reference);
        } else {
            DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'order.pending']);
        }

        return $reference;
    }

    /**
     * @param  array<mixed>  $input
     * @param  ?array<mixed>  $zones
     * @return array<string,string>
     */
    public static function contact(#[SensitiveParameter] array $input, ?array $zones = null): array
    {
        $limits = ['name' => 100, 'phone' => 32, 'district' => 80, 'area' => 120, 'address' => 500, 'note' => 500];
        abort_if(array_diff(array_keys($input), array_keys($limits)) !== [], 422);
        $result = [];
        foreach ($limits as $field => $limit) {
            $value = $input[$field] ?? null;
            if ($field === 'note' && $value === null) {
                continue;
            }
            abort_unless(is_string($value) && mb_strlen($value) <= $limit && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value), 422);
            $value = trim((string) preg_replace('/\s+/u', ' ', $value));
            abort_if($value === '' && $field !== 'note' && ! ($field === 'area' && Checkout::whole($result['district'], $zones)), 422);
            $result[$field] = $value;
        }
        $result['phone'] = self::phone($result['phone']);

        return $result;
    }

    public static function phone(string $phone): string
    {
        $digits = str_replace([' ', '-', '(', ')'], '', $phone);
        abort_unless(preg_match('/\A(?:\+880|0)(1[3-9][0-9]{8})\z/', $digits, $match) === 1, 422);

        return '+880'.$match[1];
    }
}
