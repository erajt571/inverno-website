<?php

declare(strict_types=1);

namespace App\Orders;

use App\Identity\GuestSecret;
use App\Integrity\Operation;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

final readonly class PendingOrders
{
    private GuestSecret $secrets;

    // Inject from a separate secret store. There is no default or live binding.
    public function __construct(#[SensitiveParameter] string $copyKey)
    {
        if (hash_equals(Crypt::getKey(), $copyKey)) {
            throw new InvalidArgumentException('A distinct guest key is required.');
        }
        $this->secrets = new GuestSecret($copyKey);
    }

    /** @param array<mixed> $items */
    public function quote(Channel $channel, array $items, Zone $zone = Zone::Unknown): Quote
    {
        return DB::transaction(function () use ($channel, $items, $zone) {
            $channel->authorize();

            return Quote::locked($channel, $items, $zone);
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
        Zone $zone = Zone::Unknown,
    ): Receipt {
        return $this->place($channel, $key, $request, $zone, false);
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

    private function place(Channel $channel, #[SensitiveParameter] string $key, #[SensitiveParameter] string $request, Zone $zone, bool $confirm): Receipt
    {
        abort_if(strlen($request) > 32768, 422);
        $reference = (new Operation)->run($channel->actor(), 'order.pending', $key, $confirm ? "confirm\0".$request : $request,
            function (string $op) use ($channel, $request, $zone, $confirm): string {
                abort_if($confirm && $zone === Zone::Unknown, 409, 'Agree delivery first');
                $input = json_decode($request, true, 12);
                abort_unless(is_array($input) && count($input) === 4 && ($input['agreed'] ?? null) === true
                    && is_array($input['items'] ?? null) && is_array($input['contact'] ?? null)
                    && is_string($input['fingerprint'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $input['fingerprint']), 422);
                $contact = self::contact($input['contact']);
                $quote = Quote::locked($channel, $input['items'], $zone);
                if (! hash_equals($quote->fingerprint, $input['fingerprint'])) {
                    throw new Requote($quote);
                }

                return $this->persist($op, $channel, $quote, $contact, $confirm);
            }, $channel->authorize(...));

        // Only an encrypted reference is replayed by Operation. Never copy the bearer
        // into its result or let a retry recover a replacement credential.
        $row = DB::table('orders as o')->join('order_revisions as r', 'r.order_id', 'o.id')
            ->join('guest_credentials as g', 'g.order_id', 'o.id')
            ->where('o.reference', $reference)->where('r.revision', 1)->where('g.epoch', 1)
            ->first(['r.total_min', 'r.total_max', 'r.delivery_agreed', 'g.sealed', 'g.verifier']);
        abort_unless($row !== null, 403);

        return new Receipt($reference, $row->total_min, $row->total_max, (bool) $row->delivery_agreed,
            $this->secrets->recover('order:'.$reference.':1', $row->sealed, $row->verifier), $confirm ? 'confirmed' : 'pending');
    }

    /** @param array<string,string> $contact */
    private function persist(string $op, Channel $channel, Quote $quote, #[SensitiveParameter] array $contact, bool $confirm): string
    {
        $protected = Snapshot::protect($contact);
        $duplicateKey = Snapshot::duplicateKey($protected['phone_index'], $quote->lines);
        // Matching baskets already serialize on their SKUs. Use a current read after
        // those locks, even if discovery established an older repeatable-read view.
        $duplicate = DB::table('orders')->where('duplicate_key', $duplicateKey)->where('status', 'pending')
            ->whereRaw('created_at >= UTC_TIMESTAMP(6) - INTERVAL 24 HOUR')->sharedLock()->first(['id']);
        $reference = bin2hex(random_bytes(16));
        $id = DB::table('orders')->insertGetId([
            'reference' => $reference, 'source' => $channel->source, 'revision' => null, 'status' => 'building',
            'duplicate_key' => $duplicateKey, 'possible_duplicate' => $duplicate !== null,
        ]);
        Snapshot::append($id, 1, $op, $quote->terms + $protected, $quote->lines, $quote->fingerprint);
        DB::table('orders')->where('id', $id)->update(['status' => 'pending', 'revision' => 1]);
        DB::table('guest_credentials')->insert(['order_id' => $id, 'epoch' => 1] + $this->secrets->issue('order:'.$reference.':1'));
        if ($confirm) {
            Lifecycle::confirmNew($channel, $op, $reference);
        } else {
            DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'order.pending']);
        }

        return $reference;
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string,string>
     */
    public static function contact(#[SensitiveParameter] array $input): array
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
            abort_if($value === '' && $field !== 'note', 422);
            $result[$field] = $value;
        }
        $digits = str_replace([' ', '-', '(', ')'], '', $result['phone']);
        abort_unless(preg_match('/\A(?:\+880|0)(1[3-9][0-9]{8})\z/', $digits, $match) === 1, 422);
        $result['phone'] = '+880'.$match[1];

        return $result;
    }
}
