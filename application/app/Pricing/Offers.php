<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Integrity\Operation;
use App\Orders\Channel;
use App\Orders\Quote;
use App\Orders\Zone;
use App\Pricing\Advanced\AdvancedEvaluator;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\BasketLine;
use App\Pricing\Advanced\Compatibility;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\PreservedOverridePrice;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Advanced\RuleDefinition;
use App\Pricing\Advanced\Scope;
use App\Pricing\Advanced\Workload;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SensitiveParameter;

final class Offers
{
    private const LIMIT = 32;

    // Isolated test-only gate matching Checkout::open(). Keeps advanced authoring
    // and public activation inactive until P4E2B is reviewed and authorized.
    public static function advancedEnabled(): bool
    {
        return config('commerce.advanced_promotions') === true
            && app()->environment('testing')
            && DB::connection()->getDatabaseName() === 'inverno_testing'
            && config('database.connections.mariadb.host') === 'sql';
    }

    // D3 Instagram promotional overrides share the guarded activation gate until P4E2B2 approval.
    public static function overrideEnabled(): bool
    {
        return self::advancedEnabled();
    }

    // All capacity-changing operations already hold the singleton owner FOR UPDATE
    // before their first consistent read. Public quotes share that lock before
    // policy and stock. The current sealed revision IS the order's entitlement:
    // no counter to drift, and cancellation releases it in the same UPDATE.
    public static function lock(): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        DB::table('users')->where('id', 1)->sharedLock()->value('id');
    }

    /**
     * D2 multi-campaign usage across confirmed, packed, and dispatched current sealed revisions.
     * Includes historical bdt-net-v2, bdt-net-v3, and bdt-net-v4 records, counting at most one
     * redemption per order per stable campaign identity regardless of repetitions or rule versions.
     * Discretionary bdt-net-v4 overrides have empty scenarios[0].campaigns and consume zero capacity.
     *
     * @return array<int,int>
     */
    private static function used(): array
    {
        $rows = DB::select(<<<'SQL'
SELECT cid AS campaign, COUNT(DISTINCT order_id) AS used
FROM (
    SELECT o.id AS order_id, CAST(JSON_VALUE(r.pricing, '$.scenarios[0].campaign') AS UNSIGNED) AS cid
    FROM orders AS o
    JOIN order_revisions AS r ON r.order_id = o.id AND r.revision = o.revision
    WHERE o.status IN ('confirmed', 'packed', 'dispatched')
      AND BINARY r.pricing_version = 'bdt-net-v2'
      AND r.pricing IS NOT NULL
      AND JSON_VALUE(r.pricing, '$.scenarios[0].campaign') IS NOT NULL
    UNION ALL
    SELECT o.id AS order_id, j.cid AS cid
    FROM orders AS o
    JOIN order_revisions AS r ON r.order_id = o.id AND r.revision = o.revision
    JOIN JSON_TABLE(r.pricing, '$.scenarios[0].campaigns[*]' COLUMNS(cid BIGINT UNSIGNED PATH '$')) AS j
    WHERE o.status IN ('confirmed', 'packed', 'dispatched')
      AND BINARY r.pricing_version IN ('bdt-net-v3', 'bdt-net-v4', 'bdt-net-v5')
      AND r.pricing IS NOT NULL
) AS usage_rows
WHERE cid > 0
GROUP BY cid
SQL);

        $used = [];
        foreach ($rows as $row) {
            $used[(int) $row->campaign] = (int) $row->used;
        }

        return $used;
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
        return ['campaign' => (int) $row->campaign, 'version' => (int) $row->version]
            + json_decode($row->definition, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function currentCompatibility(): ?object
    {
        if (! Schema::hasTable('offer_compatibilities')) {
            return null;
        }

        return DB::table('offer_compatibilities')->orderByDesc('version')->first();
    }

    /** @return array{version: ?int, pairs: list<array{int,int}>, declared: list<array{int,int}>} */
    public static function compatibilityListing(): array
    {
        $row = self::currentCompatibility();
        if ($row === null) {
            return ['version' => null, 'pairs' => [], 'declared' => []];
        }

        return [
            'version' => (int) $row->version,
            'pairs' => json_decode($row->pairs, true, flags: JSON_THROW_ON_ERROR),
            'declared' => json_decode($row->declared, true, flags: JSON_THROW_ON_ERROR),
        ];
    }

    public static function compatibilitySnapshot(int $version): object
    {
        $row = DB::table('offer_compatibilities')->where('version', $version)->first();
        abort_unless($row !== null, 409, 'Check offer compatibility history');
        $expectedDigest = hash('sha256', $row->pairs.':'.$row->rules);
        abort_unless(hash_equals($expectedDigest, (string) $row->digest), 409, 'Check offer compatibility seal');

        return $row;
    }

    /**
     * Authoritative locked active offer set for live quote and amendment evaluation.
     * Always supplies a concrete availability map (never unrestricted null availability).
     *
     * @param  list<int>  $held
     * @return array{
     *     is_advanced: bool,
     *     rules: list<RuleDefinition>,
     *     simple_rules: list<array<string,mixed>>,
     *     compatibility: Compatibility,
     *     compatibility_version: ?int,
     *     availability: array<int, bool>
     * }
     */
    public static function activeSet(array $held = []): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $rows = array_filter(self::heads(), fn ($v) => $v->state === 'published');
        abort_if(count($rows) > self::LIMIT, 409, 'Review campaign count');
        $used = $rows ? self::used() : [];

        $defs = [];
        $simpleRules = [];
        $availability = [];
        $expectedRefs = [];
        $hasAdvancedType = false;

        foreach ($rows as $id => $row) {
            $cid = (int) $id;
            $raw = self::rule($row);
            try {
                $def = RuleDefinition::fromArray($raw);
            } catch (PricingException) {
                abort(409, 'Check offer history');
            }
            $defs[] = $def;
            $expectedRefs[] = ['campaign' => $def->campaign, 'version' => $def->version];
            if (! in_array($def->type, RuleDefinition::SIMPLE_TYPES, true)) {
                $hasAdvancedType = true;
            }
            $isAvailable = in_array($cid, $held, true) || $row->capacity === null || ($used[$cid] ?? 0) < $row->capacity;
            $availability[$cid] = $isAvailable;
            if ($isAvailable && in_array($def->type, RuleDefinition::SIMPLE_TYPES, true)) {
                $simpleRules[] = $raw;
            }
        }

        $compatRow = self::currentCompatibility();
        $compatVersion = null;
        $snapPairs = [];
        if ($compatRow !== null) {
            $expectedDigest = hash('sha256', $compatRow->pairs.':'.$compatRow->rules);
            abort_unless(hash_equals($expectedDigest, (string) $compatRow->digest), 409, 'Check offer compatibility seal');
            $snapPairs = json_decode($compatRow->pairs, true, flags: JSON_THROW_ON_ERROR);
            $snapRules = json_decode($compatRow->rules, true, flags: JSON_THROW_ON_ERROR);
            abort_unless($snapRules === $expectedRefs, 409, 'Check offer compatibility binding');
            $compatVersion = (int) $compatRow->version;
        }

        $isAdvanced = $hasAdvancedType || $snapPairs !== [];
        abort_if($isAdvanced && $compatVersion === null, 409, 'Missing offer compatibility snapshot');

        try {
            $compatibility = $snapPairs === [] ? Compatibility::none($defs) : Compatibility::fromPairs($snapPairs, $defs);
            Workload::assertValid($defs, $compatibility);
        } catch (PricingException) {
            abort(409, 'Check offer compatibility workload');
        }

        return [
            'is_advanced' => $isAdvanced,
            'rules' => $defs,
            'simple_rules' => $simpleRules,
            'compatibility' => $compatibility,
            'compatibility_version' => $compatVersion,
            'availability' => $availability,
        ];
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
        self::availableAll($campaign === null ? [] : [$campaign], $held === null ? [] : [$held]);
    }

    /**
     * Atomically validate redemption capacity for all newly consumed campaigns in a locked transaction.
     * Prevents partial success when an order requires multiple campaigns and any one lacks capacity.
     *
     * @param  list<int>  $campaigns
     * @param  list<int>  $held
     */
    public static function availableAll(array $campaigns, array $held = []): void
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $needed = array_values(array_unique(array_diff($campaigns, $held)));
        if ($needed === []) {
            return;
        }
        $caps = DB::table('offer_versions')->whereIn('campaign', $needed)->where('version', 1)
            ->pluck('capacity', 'campaign')->all();
        abort_unless(count($caps) === count($needed), 409, 'Check offer history');
        $used = self::used();
        foreach ($needed as $cid) {
            $cap = $caps[$cid];
            abort_if($cap !== null && ($used[$cid] ?? 0) >= $cap, 409, 'Offer limit reached. Contact the customer and agree new terms.');
        }
    }

    public static function full(int $campaign): bool
    {
        $cap = DB::table('offer_versions')->where('campaign', $campaign)->where('version', 1)->sole()->capacity;

        return $cap !== null && (self::used()[$campaign] ?? 0) >= $cap;
    }

    /** @param list<int> $campaigns */
    public static function anyFull(array $campaigns): bool
    {
        $ids = array_values(array_unique($campaigns));
        if ($ids === []) {
            return false;
        }
        $caps = DB::table('offer_versions')->whereIn('campaign', $ids)->where('version', 1)
            ->pluck('capacity', 'campaign')->all();
        $used = self::used();
        foreach ($ids as $cid) {
            $cap = $caps[$cid] ?? null;
            if ($cap !== null && ($used[$cid] ?? 0) >= $cap) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string,mixed>> */
    public static function listing(): array
    {
        $live = self::heads();
        $used = self::used();
        $now = now('UTC')->toDateTimeString();
        $rows = [];
        foreach (self::heads(true) as $id => $row) {
            $rule = self::rule($row);
            $rule['coupon'] = $rule['coupon'] !== null;
            $count = $used[$id] ?? 0;
            $effective = match ($row->state) {
                'draft' => 'draft',
                'paused' => 'paused',
                'ended' => 'ended',
                default => match (true) {
                    $row->capacity !== null && $count >= $row->capacity => 'exhausted',
                    $rule['end'] !== null && $now >= $rule['end'] => 'ended',
                    $rule['start'] !== null && $now < $rule['start'] => 'scheduled',
                    default => 'active',
                },
            };
            $rows[] = $rule + [
                'state' => $row->state,
                'effective_state' => $effective,
                'live' => $live[$id]->state ?? null,
                'capacity' => $row->capacity,
                'used' => $count,
            ];
        }

        return array_reverse($rows);
    }

    /**
     * Customer-safe active public (non-coupon) automatic offers eligible for storefront display,
     * indexed by product ID. Excludes drafts, paused, ended, scheduled, exhausted, private coupon,
     * and gated advanced rules when advanced promotions are disabled.
     *
     * @param  iterable<array<string,mixed>>  $pieces
     * @return array<int, list<array{label:string,conditional:bool,terms:string,kind:string}>>
     */
    public static function publicOffersIndex(iterable $pieces): array
    {
        $defs = self::activePublicRules();
        if ($defs === []) {
            return [];
        }
        $out = [];
        foreach ($pieces as $piece) {
            $productId = (int) ($piece['id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $collection = isset($piece['collection']) && is_string($piece['collection']) && trim($piece['collection']) !== ''
                ? trim($piece['collection'])
                : null;
            $skus = [];
            foreach ($piece['variants'] ?? [] as $v) {
                if (isset($v['id']) && is_int($v['id']) && ($v['status'] ?? '') === 'Available') {
                    $skus[] = $v['id'];
                }
            }
            if ($skus === []) {
                continue;
            }
            $matched = [];
            foreach ($defs as $def) {
                $qualMatches = false;
                $rewMatches = false;
                foreach ($skus as $skuId) {
                    if (self::scopeMatchesPiece($def->qualifier, $productId, $skuId, $collection)) {
                        $qualMatches = true;
                    }
                    if (self::scopeMatchesPiece($def->reward, $productId, $skuId, $collection)) {
                        $rewMatches = true;
                    }
                }
                if (! $qualMatches && ! $rewMatches) {
                    continue;
                }
                $matched[] = self::describePublicOffer($def);
            }
            if ($matched !== []) {
                $out[$productId] = $matched;
            }
        }

        return $out;
    }

    /**
     * Calm, factual, non-manipulative qualifying guidance for active public non-coupon offers
     * that partially match the customer's current basket without having qualified yet.
     * Never exposes coupon rules, capacity numbers, or internal campaign identifiers.
     *
     * @param  list<array<string,mixed>>  $lines
     * @return list<string>
     */
    public static function basketGuidance(array $lines, NetPrice|AdvancedPrice|OverridePrice|PreservedOverridePrice $price): array
    {
        if ($lines === []) {
            return [];
        }
        $defs = self::activePublicRules();
        if ($defs === []) {
            return [];
        }
        $won = Agreement::priceCampaigns($price);
        $scoped = Agreement::scope($lines);
        $bLines = BasketLine::normalizeAll($scoped)['lines'];
        $hints = [];

        foreach ($defs as $def) {
            if (in_array($def->campaign, $won, true)) {
                continue;
            }
            $qualQty = 0;
            $qualSpend = 0;
            $rewQty = 0;
            $unionQty = 0;
            foreach ($bLines as $bLine) {
                $q = $def->qualifier->matches($bLine);
                $r = $def->reward->matches($bLine);
                if ($q) {
                    $qualQty += $bLine->quantity;
                    $qualSpend += $bLine->lineTotal;
                }
                if ($r) {
                    $rewQty += $bLine->quantity;
                }
                if ($q || $r) {
                    $unionQty += $bLine->quantity;
                }
            }
            if ($qualQty === 0 && $rewQty === 0) {
                continue;
            }
            $summary = self::describePublicOffer($def)['label'];
            if ($def->type === 'bxgy') {
                $need = ($def->buyQuantity + $def->getQuantity) - $unionQty;
                if ($need > 0 && $unionQty > 0) {
                    $hints[] = 'Add '.$need.' more eligible '.($need === 1 ? 'piece' : 'pieces').' to qualify for '.$summary.'.';
                } elseif ($qualQty >= $def->buyQuantity && $rewQty < $def->getQuantity) {
                    $needRew = $def->getQuantity - $rewQty;
                    $hints[] = 'Add '.$needRew.' eligible reward '.($needRew === 1 ? 'piece' : 'pieces').' to qualify for '.$summary.'.';
                } elseif ($def->spend > 0 && $qualSpend < $def->spend) {
                    $hints[] = 'Add '.self::formatTaka($def->spend - $qualSpend).' more in eligible pieces to qualify for '.$summary.'.';
                }
            } elseif ($def->type === 'mix_match') {
                $need = $def->bundleQuantity - $qualQty;
                if ($need > 0) {
                    $hints[] = 'Add '.$need.' more eligible '.($need === 1 ? 'piece' : 'pieces').' to qualify for '.$summary.'.';
                } elseif ($def->spend > 0 && $qualSpend < $def->spend) {
                    $hints[] = 'Add '.self::formatTaka($def->spend - $qualSpend).' more in eligible pieces to qualify for '.$summary.'.';
                }
            } else {
                if ($def->quantity > 0 && $qualQty < $def->quantity) {
                    $need = $def->quantity - $qualQty;
                    $hints[] = 'Add '.$need.' more eligible '.($need === 1 ? 'piece' : 'pieces').' to qualify for '.$summary.'.';
                } elseif ($def->spend > 0 && $qualSpend < $def->spend) {
                    $hints[] = 'Add '.self::formatTaka($def->spend - $qualSpend).' more in eligible pieces to qualify for '.$summary.'.';
                }
            }
            if (count($hints) >= 2) {
                break;
            }
        }

        return array_values(array_unique($hints));
    }

    /** @return list<RuleDefinition> */
    private static function activePublicRules(): array
    {
        if (! Schema::hasTable('offer_versions')) {
            return [];
        }
        $rows = array_filter(self::heads(), static fn ($v): bool => $v->state === 'published');
        if ($rows === []) {
            return [];
        }
        $used = self::used();
        $now = now('UTC')->toDateTimeString();
        $advanced = self::advancedEnabled();
        $defs = [];
        foreach ($rows as $id => $row) {
            $cid = (int) $id;
            if ($row->capacity !== null && ($used[$cid] ?? 0) >= $row->capacity) {
                continue;
            }
            try {
                $def = RuleDefinition::fromArray(self::rule($row));
            } catch (PricingException) {
                continue;
            }
            if ($def->coupon !== null || ! $def->isActiveAt($now)) {
                continue;
            }
            if (! $advanced && ! in_array($def->type, RuleDefinition::SIMPLE_TYPES, true)) {
                continue;
            }
            $defs[] = $def;
        }

        return $defs;
    }

    private static function scopeMatchesPiece(Scope $scope, int $productId, int $skuId, ?string $collection): bool
    {
        if (in_array($productId, $scope->excludeProducts, true)
            || in_array($skuId, $scope->excludeSkus, true)
            || ($collection !== null && in_array($collection, $scope->excludeCollections, true))) {
            return false;
        }
        if ($scope->products === [] && $scope->skus === [] && $scope->collections === []) {
            return true;
        }

        return in_array($productId, $scope->products, true)
            || in_array($skuId, $scope->skus, true)
            || ($collection !== null && in_array($collection, $scope->collections, true));
    }

    /** @return array{label:string,conditional:bool,terms:string,kind:string} */
    private static function describePublicOffer(RuleDefinition $def): array
    {
        $pct = static function (int $bps): string {
            $whole = intdiv($bps, 100);
            $rem = $bps % 100;

            return $whole.($rem > 0 ? '.'.rtrim(str_pad((string) $rem, 2, '0', STR_PAD_LEFT), '0') : '').'%';
        };
        $spendSuffix = $def->spend > 0 ? ' Minimum eligible spend '.self::formatTaka($def->spend).'.' : '';
        $qtySuffix = $def->quantity > 1 ? ' Minimum '.$def->quantity.' eligible pieces.' : '';

        if ($def->type === 'bxgy') {
            $benefit = $def->rewardType === 'percent' ? $pct($def->value).' off' : self::formatTaka($def->value).' off';
            $label = 'Buy '.$def->buyQuantity.', get '.$def->getQuantity.' at '.$benefit;
            $terms = 'Applies automatically in your bag when qualifying and reward pieces are added together.'
                .($def->maxRepetitions > 1 ? ' Up to '.$def->maxRepetitions.' times per order.' : ' Once per order.')
                .$spendSuffix.' Final savings are calculated at checkout.';

            return ['label' => $label, 'conditional' => true, 'terms' => $terms, 'kind' => 'merchandise'];
        }
        if ($def->type === 'mix_match') {
            $benefit = $def->rewardType === 'percent' ? $pct($def->value).' off' : self::formatTaka($def->value).' off';
            $label = 'Mix & match · any '.$def->bundleQuantity.' for '.$benefit;
            $terms = 'Applies automatically in your bag per group of '.$def->bundleQuantity.' eligible pieces.'
                .($def->maxRepetitions > 1 ? ' Up to '.$def->maxRepetitions.' groups per order.' : ' One group per order.')
                .$spendSuffix.' Final savings are calculated at checkout.';

            return ['label' => $label, 'conditional' => true, 'terms' => $terms, 'kind' => 'merchandise'];
        }
        if ($def->type === 'delivery') {
            $label = 'Up to '.self::formatTaka($def->value).' off delivery';
            $terms = 'Delivery saving applies automatically at checkout on eligible orders.'.$qtySuffix.$spendSuffix;

            return ['label' => $label, 'conditional' => true, 'terms' => $terms, 'kind' => 'delivery'];
        }
        if ($def->type === 'percent') {
            $conditional = $def->spend > 0 || $def->quantity > 1;
            $label = $pct($def->value).' off';
            $terms = ($conditional
                ? 'Applies automatically in your bag once basket conditions are met.'
                : 'Applies automatically in your bag.')
                .$qtySuffix.$spendSuffix.' Savings round up to the nearest taka at checkout.';

            return ['label' => $label, 'conditional' => $conditional, 'terms' => $terms, 'kind' => 'merchandise'];
        }
        $conditional = $def->spend > 0 || $def->quantity > 1;
        $label = self::formatTaka($def->value).' off';
        $terms = ($conditional
            ? 'Applies automatically in your bag once basket conditions are met.'
            : 'Applies automatically in your bag.')
            .$qtySuffix.$spendSuffix.' Final price is calculated at checkout.';

        return ['label' => $label, 'conditional' => $conditional, 'terms' => $terms, 'kind' => 'merchandise'];
    }

    private static function formatTaka(int $poisha): string
    {
        $taka = intdiv($poisha, 100);
        $rem = $poisha % 100;

        return '৳'.number_format($taka).($rem > 0 ? '.'.str_pad((string) $rem, 2, '0', STR_PAD_LEFT) : '');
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

        $live = self::heads();
        $published = array_filter($live, fn ($v) => $v->state === 'published');
        $published[(int) $row->campaign] = (object) [
            'campaign' => (int) $row->campaign,
            'version' => (int) $draft['version'],
            'capacity' => $row->capacity,
            'definition' => $row->definition,
        ];
        ksort($published, SORT_NUMERIC);

        $latestCompat = self::currentCompatibility();
        $declared = $latestCompat ? json_decode($latestCompat->declared, true, flags: JSON_THROW_ON_ERROR) : [];
        [$defs, $compat, $hasAdvancedType] = self::validatePublishedSet($published, $declared);
        $isAdvanced = $hasAdvancedType || $compat->pairs() !== [];

        $zone = Zone::tryFrom(is_string($input['zone'] ?? null) ? $input['zone'] : '') ?? abort(422);
        $quote = Quote::locked($owner, $input['items'], $zone);
        $fees = $quote->price->fees();
        $lines = Agreement::scope($quote->lines);
        $time = max(now('UTC')->toDateTimeString(), $draft['start'] ?? '');
        abort_if($draft['end'] && $time >= $draft['end'], 422, 'Choose a future end');
        $usedMap = self::used();
        $used = $usedMap[(int) $row->campaign] ?? 0;
        $full = $row->capacity !== null && $used >= $row->capacity;

        if (! $isAdvanced) {
            $others = array_values(array_filter(self::active(), fn ($r) => $r['campaign'] !== $row->campaign));
            $sample = NetPrice::best($lines, $fees, [$draft], $time, $draft['coupon']);
            $best = NetPrice::best($lines, $fees, $full ? $others : [$draft, ...$others], $time, $draft['coupon']);
            $explanation = self::explainPreview(
                RuleDefinition::fromArray($draft),
                $lines,
                $sample->data['scenarios'][0],
                $best->data['scenarios'][0],
                $used,
                $row->capacity,
                $full,
                isAdvanced: false,
            );
            $summary = ['lines' => $quote->lines, 'sample' => $sample->data['scenarios'], 'best' => $best->data['scenarios'],
                'matches' => count($best->data['applicable']), 'used' => $used, 'explanation' => $explanation];
            $bytes = json_encode([$draft, $zone, $summary, $best->data['applicable']], JSON_THROW_ON_ERROR);

            return $summary + ['fingerprint' => hash_hmac('sha256', "offer\0".$bytes, Crypt::getKey())];
        }

        abort_unless(self::advancedEnabled(), 403);
        $draftDef = RuleDefinition::fromArray($draft);
        $sample = AdvancedEvaluator::evaluate(
            $lines,
            $fees,
            [$draftDef],
            Compatibility::none([$draftDef]),
            $time,
            $draft['coupon'],
            [$draftDef->campaign => true],
        );
        $availability = [];
        foreach ($published as $cid => $pRow) {
            $availability[$cid] = $cid === (int) $row->campaign
                ? ! $full
                : ($pRow->capacity === null || ($usedMap[$cid] ?? 0) < $pRow->capacity);
        }
        $best = AdvancedEvaluator::evaluate($lines, $fees, $defs, $compat, $time, $draft['coupon'], $availability);
        $names = [];
        foreach ($defs as $def) {
            $names[$def->campaign.':'.$def->version] = $def->name;
        }
        $sampleScenarios = AdvancedPrice::studioScenarios($sample->data, $names);
        $bestScenarios = AdvancedPrice::studioScenarios($best->data, $names);
        $explanation = self::explainPreview(
            $draftDef,
            $lines,
            $sampleScenarios[0],
            $bestScenarios[0],
            $used,
            $row->capacity,
            $full,
            isAdvanced: true,
        );
        $summary = [
            'lines' => $quote->lines,
            'sample' => $sampleScenarios,
            'best' => $bestScenarios,
            'matches' => count($best->data['applicable']),
            'used' => $used,
            'explanation' => $explanation,
        ];
        $bytes = json_encode([$draft, $zone, $summary, $best->data['applicable'], $best->data['compatibility']], JSON_THROW_ON_ERROR);

        return $summary + ['fingerprint' => hash_hmac('sha256', "offer\0".$bytes, Crypt::getKey())];
    }

    /**
     * Authoritative plain-language explanation of why a sample basket did or did not qualify.
     *
     * @param  list<array<string,mixed>>  $scopedLines
     * @param  array<string,mixed>  $sampleScenario
     * @param  array<string,mixed>  $bestScenario
     * @return array{qualified:bool,reason:string,best_note:string,is_advanced:bool}
     */
    private static function explainPreview(
        RuleDefinition $rule,
        array $scopedLines,
        array $sampleScenario,
        array $bestScenario,
        int $used,
        ?int $capacity,
        bool $full,
        bool $isAdvanced,
    ): array {
        $saving = (int) ($sampleScenario['discount'] ?? 0) + (int) ($sampleScenario['delivery'] ?? 0);
        $sampleCampaigns = $sampleScenario['campaigns'] ?? (($sampleScenario['campaign'] ?? null) !== null ? [(int) $sampleScenario['campaign']] : []);
        $bestCampaigns = $bestScenario['campaigns'] ?? (($bestScenario['campaign'] ?? null) !== null ? [(int) $bestScenario['campaign']] : []);
        $qualified = $saving > 0 && in_array($rule->campaign, $sampleCampaigns, true);

        $formatTaka = static function (int $poisha): string {
            $taka = intdiv($poisha, 100);
            $rem = $poisha % 100;

            return '৳'.number_format($taka).($rem > 0 ? '.'.str_pad((string) $rem, 2, '0', STR_PAD_LEFT) : '');
        };

        if ($qualified) {
            $reps = 1;
            foreach ($sampleScenario['selected'] ?? [] as $sel) {
                if ((int) ($sel['campaign'] ?? 0) === $rule->campaign) {
                    $reps = (int) ($sel['repetitions'] ?? 1);
                    break;
                }
            }
            $reason = match ($rule->type) {
                'delivery' => 'Qualifies for '.$formatTaka((int) $sampleScenario['delivery']).' off delivery on this sample basket.',
                'bxgy' => 'Qualifies '.$reps.'× (Buy '.$rule->buyQuantity.' Get '.$rule->getQuantity.'), saving '.$formatTaka($saving).' on merchandise.',
                'mix_match' => 'Qualifies '.$reps.'× ('.$rule->bundleQuantity.'-piece group), saving '.$formatTaka($saving).' across eligible pieces.',
                default => 'Qualifies on this sample basket, saving '.$formatTaka($saving).' on merchandise.',
            };
        } else {
            $qualQty = 0;
            $qualSpend = 0;
            $rewardQty = 0;
            $unionQty = 0;
            foreach (BasketLine::normalizeAll($scopedLines)['lines'] as $bLine) {
                $isQual = $rule->qualifier->matches($bLine);
                $isRew = $rule->reward->matches($bLine);
                if ($isQual) {
                    $qualQty += $bLine->quantity;
                    $qualSpend += $bLine->lineTotal;
                }
                if ($isRew) {
                    $rewardQty += $bLine->quantity;
                }
                if ($isQual || $isRew) {
                    $unionQty += $bLine->quantity;
                }
            }
            if ($qualQty === 0) {
                $reason = 'None of the pieces in this sample basket match this offer’s eligible selection (or they are excluded).';
            } elseif ($rule->type === 'bxgy' && $rewardQty === 0) {
                $reason = 'Sample has qualifying pieces, but none match the reward selection for this Buy X Get Y offer.';
            } elseif ($rule->type === 'bxgy' && ($qualQty < $rule->buyQuantity || $rewardQty < $rule->getQuantity || $unionQty < $rule->buyQuantity + $rule->getQuantity)) {
                $reason = 'Needs at least '.$rule->buyQuantity.' qualifying and '.$rule->getQuantity.' reward piece(s) in the basket.';
            } elseif ($rule->type === 'mix_match' && $qualQty < $rule->bundleQuantity) {
                $reason = 'Needs at least '.$rule->bundleQuantity.' eligible pieces to form one mix-and-match group (currently '.$qualQty.').';
            } elseif ($rule->quantity > 0 && $qualQty < $rule->quantity) {
                $reason = 'Needs at least '.$rule->quantity.' eligible pieces (currently '.$qualQty.').';
            } elseif ($rule->spend > 0 && $qualSpend < $rule->spend) {
                $reason = 'Needs at least '.$formatTaka($rule->spend).' in eligible pieces (currently '.$formatTaka($qualSpend).').';
            } else {
                $reason = 'This sample basket does not earn a saving under the draft conditions.';
            }
        }

        if ($full && $capacity !== null) {
            $bestNote = 'Confirmed order limit reached ('.$used.' of '.$capacity.' used). It will not apply to new orders.';
        } elseif (! $qualified) {
            $bestNote = $bestCampaigns === []
                ? 'No other published offer applies to this sample basket either.'
                : 'Other published offer(s) apply to this sample basket (customer pays '.$formatTaka((int) $bestScenario['total']).').';
        } elseif (in_array($rule->campaign, $bestCampaigns, true)) {
            $bestNote = count($bestCampaigns) > 1
                ? 'Combines automatically with '.(count($bestCampaigns) - 1).' compatible published offer(s) for the best customer price of '.$formatTaka((int) $bestScenario['total']).'.'
                : 'Wins the best automatic customer price ('.$formatTaka((int) $bestScenario['total']).') on this sample basket.';
        } else {
            $bestNote = 'Another published offer currently beats this draft on this sample basket (customer pays '.$formatTaka((int) $bestScenario['total']).').';
        }

        return [
            'qualified' => $qualified,
            'reason' => $reason,
            'best_note' => $bestNote,
            'is_advanced' => $isAdvanced,
        ];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function change(Channel $owner, string $key, #[SensitiveParameter] array $input): array
    {
        return self::mutate($owner, $key, $input, allowAdvanced: false);
    }

    /**
     * Domain-only P4E2A advanced offer mutation (supports bxgy/mix_match).
     * Never exposed on public or Studio HTTP routes until P4E2B authorization.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public static function changeAdvanced(Channel $owner, string $key, #[SensitiveParameter] array $input): array
    {
        abort_unless(self::advancedEnabled(), 403);

        return self::mutate($owner, $key, $input, allowAdvanced: true);
    }

    /**
     * Domain-only P4E2A compatibility graph update bound to exact published rule versions and Workload guards.
     *
     * @param  array<mixed>  $pairs
     * @return array<string,mixed>
     */
    public static function setCompatibility(Channel $owner, string $key, array $pairs): array
    {
        abort_unless(self::advancedEnabled(), 403);
        $epoch = $owner->ownerEpoch();
        $body = json_encode(['action' => 'compatibility', 'pairs' => $pairs], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        abort_if(strlen($body) > 32768, 422);

        $result = (new Operation)->run($owner->actor(), 'offer.change', $key, $body, function (string $op) use ($pairs, $epoch) {
            abort_unless(array_is_list($pairs), 422, 'Compatibility pairs must be a list.');
            $published = array_filter(self::heads(), fn ($v) => $v->state === 'published');
            abort_if(count($published) > self::LIMIT, 409, 'Review campaign count');

            $defs = [];
            foreach ($published as $row) {
                try {
                    $defs[] = RuleDefinition::fromArray(self::rule($row));
                } catch (PricingException $e) {
                    abort(422, $e->getMessage());
                }
            }

            try {
                $compat = Compatibility::fromPairs($pairs, $defs);
                $report = Workload::assertValid($defs, $compat);
            } catch (PricingException $e) {
                abort(422, $e->getMessage());
            }

            $activePairs = $compat->pairs();
            $version = self::recordCompatibility($defs, $activePairs, $activePairs, $op, $epoch);

            return json_encode([
                'version' => $version,
                'pairs' => $activePairs,
                'workload' => [
                    'published_campaigns' => $report->publishedCampaigns,
                    'compatible_combinations' => $report->compatibleCombinations,
                    'max_stack_merchandise' => $report->maxStackMerchandise,
                    'estimated_flow_solves' => $report->estimatedFlowSolves,
                    'standalone_spend_scans' => $report->standaloneSpendScans,
                ],
            ], JSON_THROW_ON_ERROR);
        }, $owner->authorize(...));

        return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private static function mutate(Channel $owner, string $key, #[SensitiveParameter] array $input, bool $allowAdvanced): array
    {
        $epoch = $owner->ownerEpoch();
        $body = json_encode($input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        abort_if(strlen($body) > 32768, 422);
        $result = (new Operation)->run($owner->actor(), 'offer.change', $key, $body, function (string $op) use ($input, $owner, $epoch, $allowAdvanced) {
            $action = $input['action'] ?? null;
            $row = isset($input['campaign']) ? self::current($input) : null;
            $campaign = $row ? (int) $row->campaign : ((int) DB::table('offer_versions')->max('campaign') + 1);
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
                $made = $allowAdvanced ? Rule::makeAdvanced($input['rule']) : Rule::make($input['rule']);
                try {
                    $singleDef = RuleDefinition::fromArray(['campaign' => $campaign, 'version' => $version] + $made);
                    Workload::assertValid([$singleDef], Compatibility::none([$singleDef]));
                } catch (PricingException $e) {
                    abort(422, $e->getMessage());
                }
                $definition = json_encode($made, JSON_THROW_ON_ERROR);
            } else {
                $definition = $state === 'paused' ? $live[$campaign]->definition : $row->definition;
                if (! $allowAdvanced) {
                    $defType = json_decode($definition, true, flags: JSON_THROW_ON_ERROR)['type'] ?? null;
                    abort_unless(in_array($defType, RuleDefinition::SIMPLE_TYPES, true), 403);
                }
            }

            $latestCompat = self::currentCompatibility();
            $declared = $latestCompat ? json_decode($latestCompat->declared, true, flags: JSON_THROW_ON_ERROR) : [];
            $compatUpdate = null;

            if ($state === 'published') {
                $othersPublished = array_filter($live, fn ($v) => $v->state === 'published' && (int) $v->campaign !== $campaign);
                abort_if(count($othersPublished) >= self::LIMIT, 409, 'Pause another offer first');
                $nextPublished = $othersPublished;
                $nextPublished[$campaign] = (object) [
                    'campaign' => $campaign,
                    'version' => $version,
                    'capacity' => $capacity,
                    'definition' => $definition,
                ];
                ksort($nextPublished, SORT_NUMERIC);
                [$defs, $compat, $hasAdvancedType] = self::validatePublishedSet($nextPublished, $declared);
                if ($action === 'publish') {
                    $review = self::review($owner, $row, $input);
                    abort_unless(($input['reviewed'] ?? false) === true && $review['fingerprint'] === ($input['fingerprint'] ?? null), 409, 'Review changes');
                }
                if ($latestCompat !== null || $hasAdvancedType || $compat->pairs() !== []) {
                    $compatUpdate = [$defs, $compat->pairs(), $declared];
                }
            } elseif ($state === 'paused' || $state === 'ended') {
                $wasPublished = ($live[$campaign]->state ?? null) === 'published';
                $nextDeclared = $declared;
                if ($state === 'ended') {
                    $nextDeclared = array_values(array_filter(
                        $declared,
                        static fn (array $pair): bool => $pair[0] !== $campaign && $pair[1] !== $campaign,
                    ));
                }
                if ($latestCompat !== null && ($wasPublished || $nextDeclared !== $declared)) {
                    $nextPublished = array_filter($live, fn ($v) => $v->state === 'published' && (int) $v->campaign !== $campaign);
                    ksort($nextPublished, SORT_NUMERIC);
                    [$defs, $compat] = self::validatePublishedSet($nextPublished, $nextDeclared);
                    $compatUpdate = [$defs, $compat->pairs(), $nextDeclared];
                }
            }

            DB::table('offer_versions')->insert(compact('campaign', 'version', 'state', 'capacity', 'definition', 'epoch') + ['operation_id' => $op]);
            if ($compatUpdate !== null) {
                self::recordCompatibility($compatUpdate[0], $compatUpdate[1], $compatUpdate[2], $op, $epoch);
            }

            return json_encode(compact('campaign', 'version', 'state'), JSON_THROW_ON_ERROR);
        }, $owner->authorize(...));

        return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Validate a candidate published rule set against declared compatibility pairs and Workload bounds.
     *
     * @param  array<int,object>  $published
     * @param  list<array{int,int}>  $declared
     * @return array{list<RuleDefinition>, Compatibility, bool}
     */
    private static function validatePublishedSet(array $published, array $declared): array
    {
        $defs = [];
        $hasAdvancedType = false;
        foreach ($published as $row) {
            try {
                $def = RuleDefinition::fromArray(self::rule($row));
            } catch (PricingException $e) {
                abort(422, $e->getMessage());
            }
            if (! in_array($def->type, RuleDefinition::SIMPLE_TYPES, true)) {
                $hasAdvancedType = true;
            }
            $defs[] = $def;
        }
        $activePairs = array_values(array_filter(
            $declared,
            static fn (array $pair): bool => isset($published[$pair[0]], $published[$pair[1]]),
        ));
        try {
            $compat = $activePairs === [] ? Compatibility::none($defs) : Compatibility::fromPairs($activePairs, $defs);
            Workload::assertValid($defs, $compat);
        } catch (PricingException $e) {
            abort(422, $e->getMessage());
        }

        return [$defs, $compat, $hasAdvancedType];
    }

    /**
     * Append a new immutable offer_compatibilities snapshot bound to exact published rule versions.
     *
     * @param  list<RuleDefinition>  $defs
     * @param  list<array{int,int}>  $activePairs
     * @param  list<array{int,int}>  $declaredPairs
     */
    private static function recordCompatibility(array $defs, array $activePairs, array $declaredPairs, string $op, int $epoch): int
    {
        $version = (int) (DB::table('offer_compatibilities')->max('version') ?? 0) + 1;
        $rules = array_map(static fn (RuleDefinition $d): array => ['campaign' => $d->campaign, 'version' => $d->version], $defs);
        $pairsJson = json_encode($activePairs, JSON_THROW_ON_ERROR);
        $declaredJson = json_encode($declaredPairs, JSON_THROW_ON_ERROR);
        $rulesJson = json_encode($rules, JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $pairsJson.':'.$rulesJson);

        DB::table('offer_compatibilities')->insert([
            'version' => $version,
            'pairs' => $pairsJson,
            'declared' => $declaredJson,
            'rules' => $rulesJson,
            'digest' => $digest,
            'operation_id' => $op,
            'epoch' => $epoch,
        ]);

        return $version;
    }
}
