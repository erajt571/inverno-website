<?php

declare(strict_types=1);

namespace App\Orders;

use App\Integrity\Poisha;
use Illuminate\Support\Facades\Crypt;
use SensitiveParameter;

final readonly class Amendment
{
    /**
     * @param  list<array<string,mixed>>  $lines
     * @param  array<string,mixed>  $terms
     * @param  array<string,string>  $protected
     */
    private function __construct(
        public array $lines,
        public array $terms,
        public string $fingerprint,
        private array $protected,
    ) {}

    /**
     * Keep the oldest agreed units first. Only additional units take today's edition.
     *
     * @param  list<array<string,mixed>>  $old
     * @param  array<int,int>  $target
     * @param  array<string,mixed>  $input
     */
    public static function propose(object $order, object $revision, array $old, array $target, Selection $selection,
        ?object $policy, #[SensitiveParameter] array $input): self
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
        $subtotal = new Poisha(0);
        $result = [];
        foreach ($target as $id => $quantity) {
            foreach ($lines[$id] as $line) {
                $amount = (new Poisha($line['unit_price']))->times($line['quantity']);
                $line['line_total'] = $amount->value;
                $subtotal = $subtotal->plus($amount);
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
        $fees = [$revision->fee_min, $revision->fee_max];
        $version = $revision->policy_version;
        $text = $revision->terms;
        if ($zone !== $revision->zone || $moved) {
            abort_unless($policy !== null && trim($policy->terms) !== '', 409, 'Delivery terms unavailable');
            $version = $policy->version;
            $text = $policy->terms;
            $fees = $zone === 'unknown' ? [$policy->inside, $policy->outside] : [$policy->$zone];
        }
        $terms = [
            'policy_version' => $version, 'terms' => $text, 'pricing_version' => $revision->pricing_version,
            'zone' => $zone, 'delivery_agreed' => $zone !== 'unknown', 'subtotal' => $subtotal->value,
            'fee_min' => min($fees), 'fee_max' => max($fees),
            'total_min' => $subtotal->plus(new Poisha(min($fees)))->value,
            'total_max' => $subtotal->plus(new Poisha(max($fees)))->value,
        ];
        $bytes = json_encode([$order->reference, $order->version, $order->revision, $input['finance'] ?? 0, $result, $terms, $contact], JSON_THROW_ON_ERROR);

        return new self($result, $terms, hash_hmac('sha256', "edit\0".$bytes, Crypt::getKey()), Snapshot::protect($contact));
    }

    /** @param array<string,mixed> $input */
    public function agree(object $order, string $op, #[SensitiveParameter] array $input): string
    {
        abort_unless(($input['agreed'] ?? null) === true && is_string($input['fingerprint'] ?? null)
            && hash_equals($this->fingerprint, $input['fingerprint']), 409, 'Review changed terms');
        Snapshot::append($order->id, $order->revision + 1, $op, $this->terms + $this->protected, $this->lines, $this->fingerprint);

        return Snapshot::duplicateKey($this->protected['phone_index'], $this->lines);
    }
}
