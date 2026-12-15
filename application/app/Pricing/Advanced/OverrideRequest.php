<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Immutable validated D3 promotional override request for authenticated Instagram orders.
// Supports two canonical override modes:
//   - alternative: explicitly select another genuinely eligible offer (or mutually compatible stack)
//   - discretionary: fixed whole-taka merchandise discount replacing automatic promotional selection
// Plus an explicit `automatic` sentinel (returned as null by fromInput) to clear an override on edit.
final readonly class OverrideRequest
{
    public const MODE_AUTOMATIC = 'automatic';

    public const MODE_ALTERNATIVE = 'alternative';

    public const MODE_DISCRETIONARY = 'discretionary';

    public const REASON_CODES = [
        'customer_request',
        'loyalty_goodwill',
        'price_match',
        'bundle_adjustment',
        'service_recovery',
        'other',
    ];

    public const MAX_REASON_DETAIL_LENGTH = 240;

    public const MIN_OTHER_DETAIL_LENGTH = 3;

    public const ATTESTATION_KIND = 'owner_attested_customer_agreement';

    public const ATTESTATION_NOTICE = 'Owner attestation records that the owner disclosed these terms and obtained customer agreement; it is not independently verified customer consent.';

    /**
     * @param  list<int>  $campaigns
     */
    private function __construct(
        public string $mode,
        public array $campaigns,
        public ?int $discretionaryDiscount,
        public string $reasonCode,
        public ?string $reasonDetail,
        public bool $customerAgreed,
        public bool $higherPayableAgreed,
        public bool $deliveryBenefitLossAgreed,
    ) {}

    /**
     * Construct a validated alternative-offer override request.
     *
     * @param  array<mixed>  $campaigns
     */
    public static function alternative(
        array $campaigns,
        string $reasonCode,
        ?string $reasonDetail = null,
        bool $customerAgreed = false,
        bool $higherPayableAgreed = false,
        bool $deliveryBenefitLossAgreed = false,
    ): self {
        $normalizedCampaigns = self::normalizeCampaigns($campaigns);
        [$code, $detail] = self::normalizeReason($reasonCode, $reasonDetail);

        return new self(
            mode: self::MODE_ALTERNATIVE,
            campaigns: $normalizedCampaigns,
            discretionaryDiscount: null,
            reasonCode: $code,
            reasonDetail: $detail,
            customerAgreed: $customerAgreed,
            higherPayableAgreed: $higherPayableAgreed,
            deliveryBenefitLossAgreed: $deliveryBenefitLossAgreed,
        );
    }

    /**
     * Construct a validated fixed whole-taka discretionary merchandise discount request.
     */
    public static function discretionary(
        int $discountPoisha,
        string $reasonCode,
        ?string $reasonDetail = null,
        bool $customerAgreed = false,
        bool $higherPayableAgreed = false,
        bool $deliveryBenefitLossAgreed = false,
    ): self {
        self::validateDiscountAmount($discountPoisha);
        [$code, $detail] = self::normalizeReason($reasonCode, $reasonDetail);

        return new self(
            mode: self::MODE_DISCRETIONARY,
            campaigns: [],
            discretionaryDiscount: $discountPoisha,
            reasonCode: $code,
            reasonDetail: $detail,
            customerAgreed: $customerAgreed,
            higherPayableAgreed: $higherPayableAgreed,
            deliveryBenefitLossAgreed: $deliveryBenefitLossAgreed,
        );
    }

    /**
     * Parse and strictly validate an untrusted preview or commit override payload.
     * Returns null ONLY when `mode === 'automatic'` (explicit override removal, when allowed).
     *
     * @param  array<mixed>  $input
     */
    public static function fromInput(array $input, bool $requireCommitConsent, bool $allowAutomatic = false): ?self
    {
        $mode = $input['mode'] ?? null;
        if (! is_string($mode)) {
            throw PricingException::invalid('override_mode', 'Promotional override mode is required.');
        }

        if ($mode === self::MODE_AUTOMATIC) {
            if (! $allowAutomatic) {
                throw PricingException::invalid('override_mode', 'Automatic mode is not valid as an override.');
            }
            if (array_keys($input) !== ['mode']) {
                throw PricingException::invalid('override_keys', 'Automatic mode must not include override parameters.');
            }

            return null;
        }

        if ($mode === self::MODE_ALTERNATIVE) {
            $allowed = ['mode', 'campaigns', 'reason_code', 'reason_detail', 'customer_agreed', 'higher_payable_agreed', 'delivery_benefit_loss_agreed'];
            if (array_diff(array_keys($input), $allowed) !== []) {
                throw PricingException::invalid('override_keys', 'Unexpected field in alternative offer override.');
            }
            $campaigns = $input['campaigns'] ?? null;
            if (! is_array($campaigns)) {
                throw PricingException::invalid('override_campaigns', 'Alternative offer selection requires a campaign list.');
            }
            [$customerAgreed, $higherAgreed, $deliveryLossAgreed] = self::parseConsentFlags($input, $requireCommitConsent);
            $reasonCode = $input['reason_code'] ?? null;
            $reasonDetail = $input['reason_detail'] ?? null;
            if (! is_string($reasonCode) || ($reasonDetail !== null && ! is_string($reasonDetail))) {
                throw PricingException::invalid('override_reason', 'Override reason is invalid.');
            }

            return self::alternative($campaigns, $reasonCode, $reasonDetail, $customerAgreed, $higherAgreed, $deliveryLossAgreed);
        }

        if ($mode === self::MODE_DISCRETIONARY) {
            $allowed = ['mode', 'discount', 'reason_code', 'reason_detail', 'customer_agreed', 'higher_payable_agreed', 'delivery_benefit_loss_agreed'];
            if (array_diff(array_keys($input), $allowed) !== []) {
                throw PricingException::invalid('override_keys', 'Unexpected field in discretionary discount override.');
            }
            $discount = $input['discount'] ?? null;
            if (! is_int($discount)) {
                throw PricingException::invalid('override_discount_bounds', 'Discretionary discount must be a whole-taka integer in poisha.');
            }
            [$customerAgreed, $higherAgreed, $deliveryLossAgreed] = self::parseConsentFlags($input, $requireCommitConsent);
            $reasonCode = $input['reason_code'] ?? null;
            $reasonDetail = $input['reason_detail'] ?? null;
            if (! is_string($reasonCode) || ($reasonDetail !== null && ! is_string($reasonDetail))) {
                throw PricingException::invalid('override_reason', 'Override reason is invalid.');
            }

            return self::discretionary($discount, $reasonCode, $reasonDetail, $customerAgreed, $higherAgreed, $deliveryLossAgreed);
        }

        throw PricingException::invalid('override_mode', 'Unsupported promotional override mode.');
    }

    /**
     * Reconstruct an OverrideRequest from a persisted bdt-net-v4 `$.override` block for canonical replay.
     *
     * @param  array<string, mixed>  $overrideData
     */
    public static function fromStoredData(array $overrideData): self
    {
        $mode = $overrideData['mode'] ?? null;
        $reasonCode = $overrideData['reason_code'] ?? null;
        $reasonDetail = $overrideData['reason_detail'] ?? null;
        $attestation = $overrideData['attestation'] ?? null;

        if (! is_string($mode) || ! is_string($reasonCode) || ($reasonDetail !== null && ! is_string($reasonDetail))
            || ! is_array($attestation) || ! is_bool($attestation['customer_agreed'] ?? null)
            || ! is_bool($attestation['higher_payable_agreed'] ?? null)
            || ! is_bool($attestation['delivery_benefit_loss_agreed'] ?? null)) {
            throw PricingException::invariant('Malformed stored promotional override metadata.');
        }

        if ($mode === self::MODE_ALTERNATIVE) {
            if (($overrideData['discretionary_discount'] ?? null) !== null || ! is_array($overrideData['campaigns'] ?? null)) {
                throw PricingException::invariant('Malformed stored alternative override parameters.');
            }

            return self::alternative(
                $overrideData['campaigns'],
                $reasonCode,
                $reasonDetail,
                $attestation['customer_agreed'],
                $attestation['higher_payable_agreed'],
                $attestation['delivery_benefit_loss_agreed'],
            );
        }

        if ($mode === self::MODE_DISCRETIONARY) {
            if (($overrideData['campaigns'] ?? null) !== [] || ! is_int($overrideData['discretionary_discount'] ?? null)) {
                throw PricingException::invariant('Malformed stored discretionary override parameters.');
            }

            return self::discretionary(
                $overrideData['discretionary_discount'],
                $reasonCode,
                $reasonDetail,
                $attestation['customer_agreed'],
                $attestation['higher_payable_agreed'],
                $attestation['delivery_benefit_loss_agreed'],
            );
        }

        throw PricingException::invariant('Unknown stored promotional override mode.');
    }

    /**
     * Enforce explicit owner attestation of customer agreement before persisting an override.
     */
    public function assertCommitConsent(bool $higherPayable, bool $removesDeliveryBenefit): void
    {
        if (! $this->customerAgreed) {
            throw PricingException::invalid('override_consent_required', 'Customer agreement to promotional override is required.');
        }
        if ($higherPayable && ! $this->higherPayableAgreed) {
            throw PricingException::invalid('override_higher_payable_consent_required', 'Explicit customer agreement to the higher payable amount is required.');
        }
        if ($removesDeliveryBenefit && ! $this->deliveryBenefitLossAgreed) {
            throw PricingException::invalid('override_delivery_loss_consent_required', 'Explicit customer agreement to delivery benefit removal is required.');
        }
    }

    public function isAlternative(): bool
    {
        return $this->mode === self::MODE_ALTERNATIVE;
    }

    public function isDiscretionary(): bool
    {
        return $this->mode === self::MODE_DISCRETIONARY;
    }

    /**
     * @param  array<mixed>  $campaigns
     * @return list<int>
     */
    private static function normalizeCampaigns(array $campaigns): array
    {
        if (! array_is_list($campaigns) || $campaigns === [] || count($campaigns) > Workload::MAX_STACK_MERCHANDISE_RULES + 1) {
            throw PricingException::invalid('override_campaigns', 'Select between 1 and '.(Workload::MAX_STACK_MERCHANDISE_RULES + 1).' eligible campaigns.');
        }
        $seen = [];
        $out = [];
        foreach ($campaigns as $cid) {
            if (! is_int($cid) || $cid <= 0 || $cid > ExactMath::MAX_AMOUNT || isset($seen[$cid])) {
                throw PricingException::invalid('override_campaigns', 'Alternative campaign identifiers must be unique positive integers.');
            }
            $seen[$cid] = true;
            $out[] = $cid;
        }
        sort($out, SORT_NUMERIC);

        return $out;
    }

    private static function validateDiscountAmount(int $discountPoisha): void
    {
        if ($discountPoisha < 0 || $discountPoisha > ExactMath::MAX_AMOUNT || $discountPoisha % ExactMath::POISHA_PER_TAKA !== 0) {
            throw PricingException::invalid('override_discount_bounds', 'Discretionary discount must be a nonnegative whole-taka amount.');
        }
    }

    /**
     * @return array{string, ?string}
     */
    private static function normalizeReason(string $reasonCode, ?string $reasonDetail): array
    {
        if (! in_array($reasonCode, self::REASON_CODES, true)) {
            throw PricingException::invalid('override_reason', 'Select a valid promotional override reason.');
        }
        $normalized = null;
        if ($reasonDetail !== null) {
            if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $reasonDetail) === 1) {
                throw PricingException::invalid('override_reason_detail', 'Override reason detail contains invalid control characters.');
            }
            $trimmed = trim((string) preg_replace('/\s+/u', ' ', $reasonDetail));
            if ($trimmed !== '') {
                if (mb_strlen($trimmed) > self::MAX_REASON_DETAIL_LENGTH) {
                    throw PricingException::invalid('override_reason_detail', 'Override reason detail must not exceed '.self::MAX_REASON_DETAIL_LENGTH.' characters.');
                }
                $normalized = $trimmed;
            }
        }
        if ($reasonCode === 'other' && ($normalized === null || mb_strlen($normalized) < self::MIN_OTHER_DETAIL_LENGTH)) {
            throw PricingException::invalid('override_reason_detail', 'Brief detail is required when selecting Other as the override reason.');
        }

        return [$reasonCode, $normalized];
    }

    /**
     * @param  array<mixed>  $input
     * @return array{bool, bool, bool}
     */
    private static function parseConsentFlags(array $input, bool $requireCommitConsent): array
    {
        $flags = [];
        foreach (['customer_agreed', 'higher_payable_agreed', 'delivery_benefit_loss_agreed'] as $key) {
            if (! array_key_exists($key, $input)) {
                $flags[$key] = false;

                continue;
            }
            if (! is_bool($input[$key])) {
                throw PricingException::invalid('override_consent_invalid', 'Consent attestation fields must be booleans.');
            }
            $flags[$key] = $input[$key];
        }
        if ($requireCommitConsent && ! $flags['customer_agreed']) {
            throw PricingException::invalid('override_consent_required', 'Customer agreement to promotional override is required.');
        }

        return [$flags['customer_agreed'], $flags['higher_payable_agreed'], $flags['delivery_benefit_loss_agreed']];
    }
}
