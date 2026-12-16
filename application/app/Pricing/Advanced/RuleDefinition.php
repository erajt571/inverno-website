<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

use Carbon\CarbonImmutable;

// Immutable validated promotion definition for P4E1 (bdt-net-v3).
// Supports all P4D simple types (percent, fixed, delivery) plus advanced
// bxgy (with separate qualifier/reward scopes and exclusions) and mix_match.
final readonly class RuleDefinition
{
    public const MAX_PRIORITY = 9999;

    public const MAX_NAME_LENGTH = 60;

    public const MAX_VERSION = 2147483647;

    public const SIMPLE_TYPES = ['percent', 'fixed', 'delivery'];

    public const ALL_TYPES = ['percent', 'fixed', 'delivery', 'bxgy', 'mix_match'];

    private const SCOPE_KEYS = [
        'products',
        'skus',
        'collections',
        'exclude_products',
        'exclude_skus',
        'exclude_collections',
    ];

    private function __construct(
        public int $campaign,
        public int $version,
        public string $name,
        public string $type,
        public string $rewardType,
        public int $value,
        public int $spend,
        public int $quantity,
        public int $buyQuantity,
        public int $getQuantity,
        public int $bundleQuantity,
        public int $maxRepetitions,
        public int $priority,
        public ?string $coupon,
        public ?string $start,
        public ?string $end,
        public Scope $qualifier,
        public Scope $reward,
    ) {}

    // Convert an Asia/Dhaka local datetime ("Y-m-d\TH:i") to canonical UTC ("Y-m-d H:i:s"),
    // matching P4D Rule::date semantics (start inclusive, end exclusive).
    public static function dhakaToUtc(?string $local): ?string
    {
        if ($local === null || $local === '') {
            return null;
        }
        if (preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d\z/', $local) !== 1) {
            throw PricingException::invalid('schedule_date', 'Invalid Asia/Dhaka schedule timestamp.');
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $local, 'Asia/Dhaka');
        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d\TH:i') !== $local) {
            throw PricingException::invalid('schedule_date', 'Invalid Asia/Dhaka calendar date.');
        }

        return $date->utc()->toDateTimeString();
    }

    /**
     * Validate a P4D simple rule array (as produced by App\Pricing\Offers::rule / Rule::make).
     *
     * @param  array<string, mixed>  $p4dRule
     */
    public static function fromP4d(array $p4dRule): self
    {
        $type = $p4dRule['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::SIMPLE_TYPES, true)) {
            throw PricingException::invalid('p4d_type', 'Expected a P4D simple rule type.');
        }

        return self::fromArray($p4dRule);
    }

    /** @param array<string, mixed> $input */
    public static function fromArray(array $input): self
    {
        $type = $input['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::ALL_TYPES, true)) {
            throw PricingException::invalid('rule_type', 'Unsupported promotion rule type.');
        }

        $allowedKeys = match ($type) {
            'percent', 'fixed', 'delivery' => [
                'campaign', 'version', 'name', 'type', 'value', 'spend', 'quantity',
                'priority', 'coupon', 'start', 'end', ...self::SCOPE_KEYS,
            ],
            'bxgy' => [
                'campaign', 'version', 'name', 'type', 'reward_type', 'value',
                'buy_quantity', 'get_quantity', 'max_repetitions', 'spend',
                'priority', 'coupon', 'start', 'end', 'qualifier', 'reward',
            ],
            'mix_match' => [
                'campaign', 'version', 'name', 'type', 'reward_type', 'value',
                'bundle_quantity', 'max_repetitions', 'spend',
                'priority', 'coupon', 'start', 'end', ...self::SCOPE_KEYS,
            ],
        };

        if (array_diff(array_keys($input), $allowedKeys) !== []) {
            throw PricingException::invalid('rule_keys', 'Unexpected field in promotion rule definition.');
        }

        $campaign = $input['campaign'] ?? null;
        $version = $input['version'] ?? null;
        $name = $input['name'] ?? null;
        if (! is_int($campaign) || $campaign <= 0 || $campaign > ExactMath::MAX_AMOUNT) {
            throw PricingException::invalid('campaign', 'Invalid campaign identifier.');
        }
        if (! is_int($version) || $version <= 0 || $version > self::MAX_VERSION) {
            throw PricingException::invalid('version', 'Invalid rule version.');
        }
        if (! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > self::MAX_NAME_LENGTH
            || preg_match('/\p{C}/u', $name) === 1) {
            throw PricingException::invalid('name', 'Invalid promotion name.');
        }

        $priority = $input['priority'] ?? 0;
        if (! is_int($priority) || $priority < 0 || $priority > self::MAX_PRIORITY) {
            throw PricingException::invalid('priority', 'Priority must be between 0 and 9999.');
        }

        $coupon = self::validateCouponDigest($input['coupon'] ?? null);
        $start = self::validateUtcTimestamp($input['start'] ?? null, 'start');
        $end = self::validateUtcTimestamp($input['end'] ?? null, 'end');
        if ($start !== null && $end !== null && $end <= $start) {
            throw PricingException::invalid('schedule', 'End timestamp must strictly follow start timestamp.');
        }

        $spend = $input['spend'] ?? 0;
        if (! is_int($spend) || $spend < 0 || $spend > ExactMath::MAX_AMOUNT || $spend % ExactMath::POISHA_PER_TAKA !== 0) {
            throw PricingException::invalid('spend', 'Minimum spend must be a nonnegative whole-taka poisha amount.');
        }

        if (in_array($type, self::SIMPLE_TYPES, true)) {
            $rewardType = $type === 'percent' ? 'percent' : 'fixed';
            $value = self::validateBenefitValue($input['value'] ?? null, $rewardType);
            $quantity = $input['quantity'] ?? 0;
            if (! is_int($quantity) || $quantity < 0 || $quantity > BasketLine::MAX_UNITS) {
                throw PricingException::invalid('quantity', 'Minimum quantity must be between 0 and 9999.');
            }
            $scope = Scope::fromArray(array_intersect_key($input, array_flip(self::SCOPE_KEYS)));

            return new self(
                campaign: $campaign,
                version: $version,
                name: trim($name),
                type: $type,
                rewardType: $rewardType,
                value: $value,
                spend: $spend,
                quantity: $quantity,
                buyQuantity: 0,
                getQuantity: 0,
                bundleQuantity: 0,
                maxRepetitions: 1,
                priority: $priority,
                coupon: $coupon,
                start: $start,
                end: $end,
                qualifier: $scope,
                reward: $scope,
            );
        }

        $rewardType = $input['reward_type'] ?? null;
        if (! is_string($rewardType) || ! in_array($rewardType, ['percent', 'fixed'], true)) {
            throw PricingException::invalid('reward_type', 'Reward type must be percent or fixed.');
        }
        $value = self::validateBenefitValue($input['value'] ?? null, $rewardType);

        if ($type === 'bxgy') {
            $buyQuantity = $input['buy_quantity'] ?? null;
            $getQuantity = $input['get_quantity'] ?? null;
            if (! is_int($buyQuantity) || $buyQuantity < 1 || ! is_int($getQuantity) || $getQuantity < 1
                || $buyQuantity > BasketLine::MAX_UNITS - $getQuantity) {
                throw PricingException::invalid('bxgy_quantities', 'Invalid Buy X Get Y quantities.');
            }
            $maxPossibleReps = intdiv(BasketLine::MAX_UNITS, $buyQuantity + $getQuantity);
            $maxReps = $input['max_repetitions'] ?? null;
            if (! is_int($maxReps) || $maxReps < 1 || $maxReps > $maxPossibleReps) {
                throw PricingException::invalid('max_repetitions', "max_repetitions must be between 1 and $maxPossibleReps.");
            }
            $qualifierRaw = $input['qualifier'] ?? [];
            $rewardRaw = $input['reward'] ?? [];
            if (! is_array($qualifierRaw) || ! is_array($rewardRaw)) {
                throw PricingException::invalid('bxgy_scope', 'Qualifier and reward scopes must be arrays.');
            }
            $qualifier = Scope::fromArray($qualifierRaw);
            $reward = Scope::fromArray($rewardRaw);

            return new self(
                campaign: $campaign,
                version: $version,
                name: trim($name),
                type: 'bxgy',
                rewardType: $rewardType,
                value: $value,
                spend: $spend,
                quantity: 0,
                buyQuantity: $buyQuantity,
                getQuantity: $getQuantity,
                bundleQuantity: 0,
                maxRepetitions: $maxReps,
                priority: $priority,
                coupon: $coupon,
                start: $start,
                end: $end,
                qualifier: $qualifier,
                reward: $reward,
            );
        }

        // mix_match
        $bundleQuantity = $input['bundle_quantity'] ?? null;
        if (! is_int($bundleQuantity) || $bundleQuantity < 2 || $bundleQuantity > BasketLine::MAX_UNITS) {
            throw PricingException::invalid('bundle_quantity', 'Mix-and-match bundle_quantity must be between 2 and 9999.');
        }
        $maxPossibleReps = intdiv(BasketLine::MAX_UNITS, $bundleQuantity);
        $maxReps = $input['max_repetitions'] ?? null;
        if (! is_int($maxReps) || $maxReps < 1 || $maxReps > $maxPossibleReps) {
            throw PricingException::invalid('max_repetitions', "max_repetitions must be between 1 and $maxPossibleReps.");
        }
        $scope = Scope::fromArray(array_intersect_key($input, array_flip(self::SCOPE_KEYS)));

        return new self(
            campaign: $campaign,
            version: $version,
            name: trim($name),
            type: 'mix_match',
            rewardType: $rewardType,
            value: $value,
            spend: $spend,
            quantity: 0,
            buyQuantity: 0,
            getQuantity: 0,
            bundleQuantity: $bundleQuantity,
            maxRepetitions: $maxReps,
            priority: $priority,
            coupon: $coupon,
            start: $start,
            end: $end,
            qualifier: $scope,
            reward: $scope,
        );
    }

    public function isDelivery(): bool
    {
        return $this->type === 'delivery';
    }

    public function isMerchandise(): bool
    {
        return $this->type !== 'delivery';
    }

    public function isRepeatable(): bool
    {
        return $this->type === 'bxgy' || $this->type === 'mix_match';
    }

    // Whether this merchandise rule can participate in an overlapping compatible stack
    // while maintaining exact polynomial-time total-unimodular flow optimization.
    public function isLinearForOverlap(): bool
    {
        if (! $this->isMerchandise() || $this->spend > 0) {
            return false;
        }

        return $this->type === 'percent'
            || $this->type === 'bxgy'
            || ($this->type === 'mix_match' && $this->rewardType === 'percent');
    }

    public function minUnitsPerRepetition(): int
    {
        return match ($this->type) {
            'bxgy' => $this->buyQuantity + $this->getQuantity,
            'mix_match' => $this->bundleQuantity,
            default => max(1, $this->quantity),
        };
    }

    public function staticallyDisjointFrom(self $other): bool
    {
        return $this->qualifier->staticallyDisjointFrom($other->qualifier)
            && $this->qualifier->staticallyDisjointFrom($other->reward)
            && $this->reward->staticallyDisjointFrom($other->qualifier)
            && $this->reward->staticallyDisjointFrom($other->reward);
    }

    public function isActiveAt(string $nowUtc): bool
    {
        if ($this->start !== null && $nowUtc < $this->start) {
            return false;
        }
        if ($this->end !== null && $nowUtc >= $this->end) {
            return false;
        }

        return true;
    }

    public function matchesCoupon(?string $couponDigest): bool
    {
        if ($this->coupon === null) {
            return true;
        }

        return $couponDigest !== null && hash_equals($this->coupon, $couponDigest);
    }

    // Exact rational benefit in taka-bps (1/10,000 taka) for one rewarded unit of a linear-reward rule.
    public function unitRewardBenefitBps(BasketLine $line): int
    {
        if ($this->rewardType === 'percent') {
            return ExactMath::takaBps($line->unitPriceTaka, $this->value);
        }

        // bxgy fixed reward is per reward unit, capped at the unit's price.
        $benefitTaka = min($line->unitPriceTaka, intdiv($this->value, ExactMath::POISHA_PER_TAKA));

        return ExactMath::takaBps($benefitTaka, ExactMath::BPS_SCALE);
    }

    /**
     * Canonical normalized array representation of this immutable rule definition
     * (used for compatibility version/definition binding and historical replay).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $base = [
            'campaign' => $this->campaign,
            'version' => $this->version,
            'name' => $this->name,
            'type' => $this->type,
            'priority' => $this->priority,
            'coupon' => $this->coupon,
            'start' => $this->start,
            'end' => $this->end,
            'spend' => $this->spend,
        ];

        if (in_array($this->type, self::SIMPLE_TYPES, true)) {
            return $base + [
                'value' => $this->value,
                'quantity' => $this->quantity,
            ] + $this->qualifier->toArray();
        }

        if ($this->type === 'bxgy') {
            return $base + [
                'reward_type' => $this->rewardType,
                'value' => $this->value,
                'buy_quantity' => $this->buyQuantity,
                'get_quantity' => $this->getQuantity,
                'max_repetitions' => $this->maxRepetitions,
                'qualifier' => $this->qualifier->toArray(),
                'reward' => $this->reward->toArray(),
            ];
        }

        return $base + [
            'reward_type' => $this->rewardType,
            'value' => $this->value,
            'bundle_quantity' => $this->bundleQuantity,
            'max_repetitions' => $this->maxRepetitions,
        ] + $this->qualifier->toArray();
    }

    /**
     * Canonical SHA-256 digest binding campaign identity, immutable rule version,
     * and every semantic field of this rule definition.
     */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->toArray(), JSON_THROW_ON_ERROR));
    }

    private static function validateBenefitValue(mixed $value, string $rewardType): int
    {
        if ($rewardType === 'percent') {
            if (! is_int($value) || $value < 1 || $value > ExactMath::BPS_SCALE) {
                throw PricingException::invalid('value', 'Percentage value must be between 1 and 10000 basis points.');
            }

            return $value;
        }
        if (! is_int($value) || $value < ExactMath::POISHA_PER_TAKA || $value > ExactMath::MAX_AMOUNT
            || $value % ExactMath::POISHA_PER_TAKA !== 0) {
            throw PricingException::invalid('value', 'Fixed benefit must be a positive whole-taka poisha amount.');
        }

        return $value;
    }

    private static function validateCouponDigest(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || preg_match('/\A[0-9a-f]{64}\z/', $value) !== 1) {
            throw PricingException::invalid('coupon', 'Coupon must be null or a 64-character lowercase hex HMAC digest.');
        }

        return $value;
    }

    private static function validateUtcTimestamp(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $value) !== 1) {
            throw PricingException::invalid($field, "Invalid UTC $field timestamp.");
        }
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $value, 'UTC');
        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d H:i:s') !== $value) {
            throw PricingException::invalid($field, "Invalid UTC calendar $field timestamp.");
        }

        return $value;
    }
}
