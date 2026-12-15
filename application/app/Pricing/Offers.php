<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Integrity\Operation;
use App\Orders\Channel;
use App\Orders\Quote;
use App\Orders\Zone;
use App\Pricing\Advanced\AdvancedEvaluator;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\Compatibility;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Advanced\RuleDefinition;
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
            $summary = ['lines' => $quote->lines, 'sample' => $sample->data['scenarios'], 'best' => $best->data['scenarios'],
                'matches' => count($best->data['applicable']), 'used' => $used];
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
        $summary = [
            'lines' => $quote->lines,
            'sample' => AdvancedPrice::studioScenarios($sample->data),
            'best' => AdvancedPrice::studioScenarios($best->data),
            'matches' => count($best->data['applicable']),
            'used' => $used,
        ];
        $bytes = json_encode([$draft, $zone, $summary, $best->data['applicable'], $best->data['compatibility']], JSON_THROW_ON_ERROR);

        return $summary + ['fingerprint' => hash_hmac('sha256', "offer\0".$bytes, Crypt::getKey())];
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
