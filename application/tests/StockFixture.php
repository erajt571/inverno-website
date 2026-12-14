<?php

namespace Tests;

use App\Inventory\Inventory;
use App\Models\User;

final class StockFixture
{
    /** @return array<string,mixed> */
    public static function opening(int $product, int $sku, int $quantity): array
    {
        return ['action' => 'initialize', 'product' => $product, 'product_revision' => 1, 'sku' => $sku,
            'revision' => 0, 'quantity' => $quantity, 'verified' => true, 'independent' => true, 'pool' => 'sample-'.$sku];
    }

    public static function initialize(int $product, int $sku, int $quantity): void
    {
        $user = User::query()->findOrFail(1);
        (new Inventory)->record($user, $user->getAttribute('epoch'), hash('sha256', 'opening-'.$sku, true), self::opening($product, $sku, $quantity));
    }
}
