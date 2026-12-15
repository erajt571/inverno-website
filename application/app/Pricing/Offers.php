<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Integrity\Operation;
use App\Orders\Channel;
use App\Orders\Quote;
use App\Orders\Zone;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class Offers
{
    private const LIMIT = 32;

    // All capacity-changing operations already hold the singleton owner FOR UPDATE
    // before their first consistent read. Public quotes share that lock before
    // policy and stock. The current sealed revision IS the order's entitlement:
    // no counter to drift, and cancellation releases it in the same UPDATE.
    public static function lock(): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        DB::table('users')->where('id', 1)->sharedLock()->value('id');
    }

    /** @return array<int,int> */
    private static function used(): array
    {
        return DB::table('orders as o')->join('order_revisions as r', fn ($j) => $j->on('r.order_id', 'o.id')->on('r.revision', 'o.revision'))
            ->whereIn('o.status', ['confirmed', 'packed', 'dispatched'])->whereNotNull('r.pricing')
            ->selectRaw("CAST(JSON_VALUE(r.pricing,'$.scenarios[0].campaign') AS UNSIGNED) AS campaign, COUNT(*) AS used")
            ->groupBy('campaign')->pluck('used', 'campaign')->all();
    }

    /** @return array<int,object> */
    private static function heads(bool $includeDraft = false): array
    {
        $latest = DB::table('offer_versions')->selectRaw('campaign, MAX(version) AS version')
            ->when(! $includeDraft, fn ($q) => $q->where('state', '<>', 'draft'))->groupBy('campaign');

        return DB::table('offer_versions as v')->joinSub($latest, 'h', fn ($j) => $j->on('h.campaign', 'v.campaign')->on('h.version', 'v.version'))
            ->orderBy('v.campaign')->get(['v.*'])->keyBy('campaign')->all();
    }

    /** @return array<string,mixed> */
    public static function rule(object $row): array
    {
        return ['campaign' => $row->campaign, 'version' => $row->version] + json_decode($row->definition, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string,mixed>> */
    public static function active(?int $held = null): array
    {
        $rows = array_filter(self::heads(), fn ($v) => $v->state === 'published');
        abort_if(count($rows) > self::LIMIT, 409, 'Review campaign count');
        $used = $rows ? self::used() : [];
        $rules = [];
        foreach ($rows as $id => $row) {
            if ($id === $held || $row->capacity === null || ($used[$id] ?? 0) < $row->capacity) {
                $rules[] = self::rule($row);
            }
        }

        return $rules;
    }

    public static function available(?int $campaign, ?int $held = null): void
    {
        if ($campaign === null || $held === $campaign) {
            return;
        }
        abort_if(self::full($campaign), 409, 'Offer limit reached. Contact the customer and agree new terms.');
    }

    public static function full(int $campaign): bool
    {
        $cap = DB::table('offer_versions')->where('campaign', $campaign)->where('version', 1)->sole()->capacity;

        return $cap !== null && (self::used()[$campaign] ?? 0) >= $cap;
    }

    /** @return list<array<string,mixed>> */
    public static function listing(): array
    {
        $live = self::heads();
        $used = self::used();
        $rows = [];
        foreach (self::heads(true) as $id => $row) {
            $rule = self::rule($row);
            $rule['coupon'] = $rule['coupon'] !== null;
            $rows[] = $rule + ['state' => $row->state, 'live' => $live[$id]->state ?? null, 'capacity' => $row->capacity, 'used' => $used[$id] ?? 0];
        }

        return array_reverse($rows);
    }

    /** @param array<string,mixed> $input */
    private static function current(array $input): object
    {
        $id = $input['campaign'] ?? null;
        abort_unless(is_int($id) && $id > 0, 422);
        $row = DB::table('offer_versions')->where('campaign', $id)->orderByDesc('version')->first();
        abort_unless($row && $row->state !== 'ended' && $row->version === ($input['version'] ?? null), 409, 'Refresh offers');

        return $row;
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function preview(Channel $owner, array $input): array
    {
        $owner->ownerEpoch();

        return DB::transaction(function () use ($owner, $input) {
            $owner->authorize();

            return self::review($owner, self::current($input), $input);
        }, 3);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private static function review(Channel $owner, object $row, array $input): array
    {
        abort_unless($row->state === 'draft' && is_array($input['items'] ?? null), 422);
        $draft = self::rule($row);
        $draft['version']++;
        $others = array_values(array_filter(self::active(), fn ($r) => $r['campaign'] !== $row->campaign));
        $zone = Zone::tryFrom(is_string($input['zone'] ?? null) ? $input['zone'] : '') ?? abort(422);
        $quote = Quote::locked($owner, $input['items'], $zone);
        $fees = $quote->price->fees();
        $lines = Agreement::scope($quote->lines);
        $time = max(now('UTC')->toDateTimeString(), $draft['start'] ?? '');
        abort_if($draft['end'] && $time >= $draft['end'], 422, 'Choose a future end');
        $sample = NetPrice::best($lines, $fees, [$draft], $time, $draft['coupon']);
        $used = self::used()[$row->campaign] ?? 0;
        $full = $row->capacity !== null && $used >= $row->capacity;
        $best = NetPrice::best($lines, $fees, $full ? $others : [$draft, ...$others], $time, $draft['coupon']);
        $summary = ['lines' => $quote->lines, 'sample' => $sample->data['scenarios'], 'best' => $best->data['scenarios'],
            'matches' => count($best->data['applicable']), 'used' => $used];
        $bytes = json_encode([$draft, $zone, $summary, $best->data['applicable']], JSON_THROW_ON_ERROR);

        return $summary + ['fingerprint' => hash_hmac('sha256', "offer\0".$bytes, Crypt::getKey())];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function change(Channel $owner, string $key, #[SensitiveParameter] array $input): array
    {
        $epoch = $owner->ownerEpoch();
        $body = json_encode($input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        abort_if(strlen($body) > 32768, 422);
        $result = (new Operation)->run($owner->actor(), 'offer.change', $key, $body, function (string $op) use ($input, $owner, $epoch) {
            $action = $input['action'] ?? null;
            $row = isset($input['campaign']) ? self::current($input) : null;
            $campaign = $row->campaign ?? ((int) DB::table('offer_versions')->max('campaign') + 1);
            $version = ($row->version ?? 0) + 1;
            $capacity = $row ? $row->capacity : ($input['capacity'] ?? null);
            abort_unless($capacity === null || (is_int($capacity) && $capacity > 0 && $capacity <= 2147483647), 422, 'Check redemption limit');
            $live = self::heads();
            $state = match (true) {
                $action === 'draft' => 'draft',
                $action === 'publish' && $row?->state === 'draft' => 'published',
                $action === 'pause' && ($live[$campaign]->state ?? null) === 'published' => 'paused',
                $action === 'resume' && $row?->state === 'paused' => 'published',
                $action === 'end' && $row !== null => 'ended',
                default => abort(422, 'Check offer status'),
            };
            if ($state === 'draft') {
                abort_unless(is_array($input['rule'] ?? null), 422);
                $definition = json_encode(Rule::make($input['rule']), JSON_THROW_ON_ERROR);
            } else {
                $definition = $state === 'paused' ? $live[$campaign]->definition : $row->definition;
            }
            if ($state === 'published') {
                unset($live[$campaign]);
                abort_if(count(array_filter($live, fn ($v) => $v->state === 'published')) >= self::LIMIT, 409, 'Pause another offer first');
                if ($action === 'publish') {
                    $review = self::review($owner, $row, $input);
                    abort_unless(($input['reviewed'] ?? false) === true && $review['fingerprint'] === ($input['fingerprint'] ?? null), 409, 'Review changes');
                }
            }
            DB::table('offer_versions')->insert(compact('campaign', 'version', 'state', 'capacity', 'definition', 'epoch') + ['operation_id' => $op]);

            return json_encode(compact('campaign', 'version', 'state'), JSON_THROW_ON_ERROR);
        }, $owner->authorize(...));

        return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
    }
}
