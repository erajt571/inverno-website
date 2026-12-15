<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Immutable validated mutual compatibility graph over promotion campaigns.
// Enforces symmetry, no self-compatibility, no dangling campaign IDs,
// no delivery+delivery reward reuse, and no overlapping NP-hard (fixed/spend) stacks.
final readonly class Compatibility
{
    /** @param array<int, list<int>> $adjacency Sorted unique neighbor campaign IDs keyed by campaign ID. */
    private function __construct(public array $adjacency) {}

    /** @param list<RuleDefinition> $rules */
    public static function none(array $rules): self
    {
        $map = [];
        foreach ($rules as $rule) {
            $map[$rule->campaign] = [];
        }
        ksort($map, SORT_NUMERIC);

        return new self($map);
    }

    /**
     * Build and validate from an explicit symmetric adjacency map (campaign => list<compatibleCampaign>).
     *
     * @param  array<int|string, mixed>  $rawMap
     * @param  list<RuleDefinition>  $rules
     */
    public static function fromAdjacency(array $rawMap, array $rules): self
    {
        $byId = self::indexRules($rules);
        $adjacency = [];
        foreach ($byId as $campaign => $_) {
            $adjacency[$campaign] = [];
        }

        foreach ($rawMap as $campaign => $peers) {
            if (! is_int($campaign) || ! isset($byId[$campaign])) {
                throw PricingException::invalid('compatibility_campaign', 'Compatibility references an unknown campaign.');
            }
            if (! is_array($peers) || ! array_is_list($peers)) {
                throw PricingException::invalid('compatibility_list', 'Compatibility peers must be a list of campaign IDs.');
            }
            $seen = [];
            foreach ($peers as $peer) {
                if (! is_int($peer) || ! isset($byId[$peer])) {
                    throw PricingException::invalid('compatibility_peer', 'Compatibility references an unknown peer campaign.');
                }
                if ($peer === $campaign) {
                    throw PricingException::invalid('compatibility_self', 'A campaign cannot be declared compatible with itself.');
                }
                if (isset($seen[$peer])) {
                    throw PricingException::invalid('compatibility_duplicate', 'Duplicate campaign in compatibility declaration.');
                }
                $seen[$peer] = true;
            }
            $list = array_keys($seen);
            sort($list, SORT_NUMERIC);
            $adjacency[$campaign] = $list;
        }

        // Enforce strict mutual symmetry and semantic compatibility rules.
        foreach ($adjacency as $a => $peers) {
            foreach ($peers as $b) {
                if (! in_array($a, $adjacency[$b], true)) {
                    throw PricingException::invalid('compatibility_asymmetric', "Compatibility between campaigns $a and $b must be mutual.");
                }
                if ($a < $b) {
                    self::validatePair($byId[$a], $byId[$b]);
                }
            }
        }

        ksort($adjacency, SORT_NUMERIC);

        return new self($adjacency);
    }

    /**
     * Build and validate from a list of undirected compatible campaign pairs [[a, b], ...].
     *
     * @param  list<mixed>  $pairs
     * @param  list<RuleDefinition>  $rules
     */
    public static function fromPairs(array $pairs, array $rules): self
    {
        $byId = self::indexRules($rules);
        $adjacency = [];
        foreach ($byId as $campaign => $_) {
            $adjacency[$campaign] = [];
        }
        $seenEdges = [];
        foreach ($pairs as $pair) {
            if (! is_array($pair) || ! array_is_list($pair) || count($pair) !== 2
                || ! is_int($pair[0]) || ! is_int($pair[1])) {
                throw PricingException::invalid('compatibility_pair', 'Each compatibility pair must contain two campaign IDs.');
            }
            [$a, $b] = $pair;
            if (! isset($byId[$a]) || ! isset($byId[$b])) {
                throw PricingException::invalid('compatibility_peer', 'Compatibility pair references an unknown campaign.');
            }
            if ($a === $b) {
                throw PricingException::invalid('compatibility_self', 'A campaign cannot be declared compatible with itself.');
            }
            $edge = $a < $b ? "$a:$b" : "$b:$a";
            if (isset($seenEdges[$edge])) {
                throw PricingException::invalid('compatibility_duplicate', 'Duplicate compatibility pair.');
            }
            $seenEdges[$edge] = true;
            self::validatePair($byId[$a], $byId[$b]);
            $adjacency[$a][] = $b;
            $adjacency[$b][] = $a;
        }
        foreach ($adjacency as &$peers) {
            sort($peers, SORT_NUMERIC);
        }
        unset($peers);
        ksort($adjacency, SORT_NUMERIC);

        return new self($adjacency);
    }

    public function areCompatible(int $a, int $b): bool
    {
        return $a !== $b && in_array($b, $this->adjacency[$a] ?? [], true);
    }

    /** @return list<int> */
    public function neighbors(int $campaign): array
    {
        return $this->adjacency[$campaign] ?? [];
    }

    /**
     * @param  list<RuleDefinition>  $rules
     * @return array<int, RuleDefinition>
     */
    private static function indexRules(array $rules): array
    {
        $byId = [];
        foreach ($rules as $rule) {
            if (isset($byId[$rule->campaign])) {
                throw PricingException::invalid('duplicate_campaign', "Duplicate campaign {$rule->campaign} in rule set.");
            }
            $byId[$rule->campaign] = $rule;
        }

        return $byId;
    }

    private static function validatePair(RuleDefinition $a, RuleDefinition $b): void
    {
        if ($a->isDelivery() && $b->isDelivery()) {
            throw PricingException::invalid(
                'delivery_delivery_conflict',
                'Two delivery promotions cannot be declared mutually compatible because delivery is a single reward target.',
            );
        }

        if ($a->isMerchandise() && $b->isMerchandise() && ! $a->staticallyDisjointFrom($b)) {
            if (! $a->isLinearForOverlap() || ! $b->isLinearForOverlap()) {
                throw PricingException::workload(
                    'overlapping_nonlinear_stack',
                    "Campaigns {$a->campaign} and {$b->campaign} have potentially overlapping scopes with a fixed-amount or minimum-spend merchandise condition, which cannot be stacked with exact polynomial guarantees.",
                );
            }
        }
    }
}
