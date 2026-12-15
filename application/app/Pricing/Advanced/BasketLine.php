<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Immutable validated basket line matching P4D Agreement::scope / NetPrice line shape.
final readonly class BasketLine
{
    public const MAX_ROWS = 100;

    public const MAX_UNITS = 9999;

    public int $unitPriceTaka;

    private function __construct(
        public int $skuId,
        public int $editionId,
        public int $productId,
        public ?string $collection,
        public int $quantity,
        public int $unitPrice,
        public int $lineTotal,
    ) {
        $this->unitPriceTaka = intdiv($unitPrice, ExactMath::POISHA_PER_TAKA);
    }

    /**
     * Validate and canonically sort basket lines by (sku_id ASC, edition_id ASC).
     *
     * @param  array<mixed>  $rawLines
     * @return array{lines: list<self>, gross: int, totalUnits: int}
     */
    public static function normalizeAll(array $rawLines): array
    {
        if ($rawLines === [] || ! array_is_list($rawLines) || count($rawLines) > self::MAX_ROWS) {
            throw PricingException::invalid('basket_rows', 'Basket must contain between 1 and 100 lines.');
        }

        $parsed = [];
        $totalUnits = 0;
        $gross = 0;

        foreach ($rawLines as $raw) {
            if (! is_array($raw)) {
                throw PricingException::invalid('basket_line', 'Invalid basket line.');
            }
            $sku = $raw['sku_id'] ?? null;
            $edition = $raw['edition_id'] ?? null;
            $product = $raw['product_id'] ?? null;
            $collection = $raw['collection'] ?? null;
            $quantity = $raw['quantity'] ?? null;
            $unitPrice = $raw['unit_price'] ?? null;
            $lineTotal = $raw['line_total'] ?? null;

            if (! is_int($sku) || $sku <= 0 || $sku > ExactMath::MAX_AMOUNT
                || ! is_int($edition) || $edition <= 0 || $edition > ExactMath::MAX_AMOUNT
                || ! is_int($product) || $product <= 0 || $product > ExactMath::MAX_AMOUNT) {
                throw PricingException::invalid('basket_identity', 'Invalid SKU, edition or product identity.');
            }
            if ($collection !== null && (! is_string($collection) || trim($collection) === ''
                || mb_strlen($collection) > Scope::MAX_COLLECTION_LENGTH || preg_match('/\p{C}/u', $collection) === 1)) {
                throw PricingException::invalid('basket_collection', 'Invalid basket collection.');
            }
            if (! is_int($quantity) || $quantity <= 0 || $quantity > self::MAX_UNITS - $totalUnits) {
                throw PricingException::invalid('basket_quantity', 'Basket quantity exceeds allowed unit limit.');
            }
            if (! is_int($unitPrice) || $unitPrice <= 0 || $unitPrice > ExactMath::MAX_AMOUNT
                || $unitPrice % ExactMath::POISHA_PER_TAKA !== 0) {
                throw PricingException::invalid('basket_price', 'Unit price must be a positive whole-taka poisha amount.');
            }
            $expectedTotal = ExactMath::checkedMul($unitPrice, $quantity, ExactMath::MAX_AMOUNT);
            if (! is_int($lineTotal) || $lineTotal !== $expectedTotal) {
                throw PricingException::invalid('basket_total', 'Line total does not match unit price times quantity.');
            }

            $gross = ExactMath::checkedAdd($gross, $expectedTotal, ExactMath::MAX_AMOUNT);
            $totalUnits += $quantity;
            $parsed[] = new self($sku, $edition, $product, $collection, $quantity, $unitPrice, $expectedTotal);
        }

        usort($parsed, static fn (self $a, self $b): int => [$a->skuId, $a->editionId] <=> [$b->skuId, $b->editionId]);

        $previous = null;
        foreach ($parsed as $line) {
            $key = [$line->skuId, $line->editionId];
            if ($previous === $key) {
                throw PricingException::invalid('duplicate_line', 'Duplicate (sku_id, edition_id) line in basket.');
            }
            $previous = $key;
        }

        return ['lines' => $parsed, 'gross' => $gross, 'totalUnits' => $totalUnits];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'sku_id' => $this->skuId,
            'edition_id' => $this->editionId,
            'product_id' => $this->productId,
            'collection' => $this->collection,
            'quantity' => $this->quantity,
            'unit_price' => $this->unitPrice,
            'line_total' => $this->lineTotal,
        ];
    }
}
