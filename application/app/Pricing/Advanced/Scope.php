<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Immutable eligibility scope matching P4D Rule::includes semantics:
// exclusions always take precedence; empty inclusions match all items.
final readonly class Scope
{
    public const MAX_ENTRIES = 100;

    public const MAX_COLLECTION_LENGTH = 50;

    private const KEYS = [
        'products',
        'skus',
        'collections',
        'exclude_products',
        'exclude_skus',
        'exclude_collections',
    ];

    /**
     * @param  list<int>  $products
     * @param  list<int>  $skus
     * @param  list<string>  $collections
     * @param  list<int>  $excludeProducts
     * @param  list<int>  $excludeSkus
     * @param  list<string>  $excludeCollections
     */
    private function __construct(
        public array $products,
        public array $skus,
        public array $collections,
        public array $excludeProducts,
        public array $excludeSkus,
        public array $excludeCollections,
    ) {}

    public static function all(): self
    {
        return new self([], [], [], [], [], []);
    }

    /** @param array<string, mixed> $input */
    public static function fromArray(array $input): self
    {
        if (array_diff(array_keys($input), self::KEYS) !== []) {
            throw PricingException::invalid('scope_keys', 'Unexpected scope field.');
        }

        return new self(
            products: self::intList($input['products'] ?? [], 'products'),
            skus: self::intList($input['skus'] ?? [], 'skus'),
            collections: self::stringList($input['collections'] ?? [], 'collections'),
            excludeProducts: self::intList($input['exclude_products'] ?? [], 'exclude_products'),
            excludeSkus: self::intList($input['exclude_skus'] ?? [], 'exclude_skus'),
            excludeCollections: self::stringList($input['exclude_collections'] ?? [], 'exclude_collections'),
        );
    }

    public function matches(BasketLine $line): bool
    {
        $excluded = in_array($line->skuId, $this->excludeSkus, true)
            || in_array($line->productId, $this->excludeProducts, true)
            || ($line->collection !== null && in_array($line->collection, $this->excludeCollections, true));

        if ($excluded) {
            return false;
        }

        if ($this->products === [] && $this->skus === [] && $this->collections === []) {
            return true;
        }

        return in_array($line->skuId, $this->skus, true)
            || in_array($line->productId, $this->products, true)
            || ($line->collection !== null && in_array($line->collection, $this->collections, true));
    }

    // Sound static disjointness check (without requiring catalogue metadata):
    // returns true only when no possible BasketLine can simultaneously satisfy both scopes.
    public function staticallyDisjointFrom(self $other): bool
    {
        if ($this->isProductsOnly() && $other->isProductsOnly()
            && array_intersect($this->products, $other->products) === []) {
            return true;
        }
        if ($this->isSkusOnly() && $other->isSkusOnly()
            && array_intersect($this->skus, $other->skus) === []) {
            return true;
        }
        if ($this->isCollectionsOnly() && $other->isCollectionsOnly()
            && array_intersect($this->collections, $other->collections) === []) {
            return true;
        }
        if ($this->isProductsOnly() && array_diff($this->products, $other->excludeProducts) === []) {
            return true;
        }
        if ($other->isProductsOnly() && array_diff($other->products, $this->excludeProducts) === []) {
            return true;
        }
        if ($this->isSkusOnly() && array_diff($this->skus, $other->excludeSkus) === []) {
            return true;
        }
        if ($other->isSkusOnly() && array_diff($other->skus, $this->excludeSkus) === []) {
            return true;
        }
        if ($this->isCollectionsOnly() && array_diff($this->collections, $other->excludeCollections) === []) {
            return true;
        }
        if ($other->isCollectionsOnly() && array_diff($other->collections, $this->excludeCollections) === []) {
            return true;
        }

        return false;
    }

    /** @return array<string, list<int>|list<string>> */
    public function toArray(): array
    {
        return [
            'products' => $this->products,
            'skus' => $this->skus,
            'collections' => $this->collections,
            'exclude_products' => $this->excludeProducts,
            'exclude_skus' => $this->excludeSkus,
            'exclude_collections' => $this->excludeCollections,
        ];
    }

    private function isProductsOnly(): bool
    {
        return $this->products !== [] && $this->skus === [] && $this->collections === [];
    }

    private function isSkusOnly(): bool
    {
        return $this->skus !== [] && $this->products === [] && $this->collections === [];
    }

    private function isCollectionsOnly(): bool
    {
        return $this->collections !== [] && $this->products === [] && $this->skus === [];
    }

    /** @return list<int> */
    private static function intList(mixed $values, string $field): array
    {
        if (! is_array($values) || ! array_is_list($values) || count($values) > self::MAX_ENTRIES) {
            throw PricingException::invalid('scope_value', "Invalid $field selection.");
        }
        $normalized = [];
        foreach ($values as $value) {
            if (! is_int($value) || $value <= 0 || $value > ExactMath::MAX_AMOUNT) {
                throw PricingException::invalid('scope_value', "Invalid identifier in $field.");
            }
            $normalized[] = $value;
        }
        sort($normalized, SORT_NUMERIC);

        return array_values(array_unique($normalized, SORT_NUMERIC));
    }

    /** @return list<string> */
    private static function stringList(mixed $values, string $field): array
    {
        if (! is_array($values) || ! array_is_list($values) || count($values) > self::MAX_ENTRIES) {
            throw PricingException::invalid('scope_value', "Invalid $field selection.");
        }
        $normalized = [];
        foreach ($values as $value) {
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > self::MAX_COLLECTION_LENGTH
                || preg_match('/\p{C}/u', $value) === 1) {
                throw PricingException::invalid('scope_value', "Invalid collection name in $field.");
            }
            $normalized[] = $value;
        }
        sort($normalized, SORT_STRING);

        return array_values(array_unique($normalized, SORT_STRING));
    }
}
