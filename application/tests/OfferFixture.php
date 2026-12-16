<?php

declare(strict_types=1);

namespace Tests;

use App\Orders\Channel;
use App\Pricing\Offers;

final class OfferFixture
{
    /** @param array<string,mixed> $options
     * @param array<string,mixed> $prior
     * @return array<string,mixed> */
    public static function publish(Channel $owner, int $sku, array $options = [], ?int $limit = null, array $prior = []): array
    {
        $rule = $options + ['type' => 'fixed', 'value' => 100, 'name' => 'Fixture', 'skus' => [$sku]];
        $draft = Offers::change($owner, random_bytes(32), ['action' => 'draft', 'rule' => $rule, 'capacity' => $limit] + $prior);
        $sample = ['zone' => 'inside', 'items' => [['sku' => $sku, 'quantity' => 1]]] + $draft;
        $review = Offers::preview($owner, $sample);

        return Offers::change($owner, random_bytes(32), ['action' => 'publish', 'reviewed' => true, 'fingerprint' => $review['fingerprint']] + $sample);
    }
}
