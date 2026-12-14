<?php

declare(strict_types=1);

namespace App\Orders;

use App\Catalogue\Piece;
use App\Integrity\Poisha;
use App\Inventory\Balance;
use App\Inventory\Inventory;
use Illuminate\Support\Facades\DB;
use LogicException;

// Global order: operation, owner (when applicable), policy (if needed), sorted
// products, editions, SKUs, stock, reservations, then order headers. Discovery
// reads only identify the set to lock. Recheck identities and versions under lock.
final readonly class Selection
{
    /**
     * @param  array<int,object>  $products
     * @param  array<int,object>  $editions
     * @param  array<int,object>  $skus
     * @param  array<int,Balance>  $balances
     */
    private function __construct(
        private array $products,
        private array $editions,
        private array $skus,
        public array $balances,
    ) {}

    /** @param list<int> $ids */
    public static function lock(array $ids): self
    {
        if (! DB::transactionLevel()) {
            throw new LogicException('A selection requires a transaction.');
        }
        $parents = DB::table('skus')->whereIn('id', $ids)->pluck('product_id')->unique();
        $products = DB::table('products')->whereIn('id', $parents)->orderBy('id')->lockForUpdate()
            ->get(['id', 'published', 'archived', 'revision'])->keyBy('id');
        $editions = DB::table('editions')->whereIn('id', $products->pluck('published'))->orderBy('id')
            ->lockForUpdate()->get()->keyBy('id');
        $skus = DB::table('skus')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return new self($products->all(), $editions->all(), $skus->all(), Inventory::balances($ids, lock: true));
    }

    /** @return array<string,mixed> */
    public function sale(int $id, int $quantity, bool $price = true): array
    {
        $sku = $this->skus[$id] ?? null;
        $product = $sku ? ($this->products[$sku->product_id] ?? null) : null;
        abort_if(! $product || $product->archived || ! $product->published, 409, 'SKU retired');
        abort_if(($this->balances[$id]->available ?? 0) < $quantity, 409, 'Insufficient verified stock');
        $edition = $this->editions[$product->published] ?? null;
        abort_unless($edition && $edition->product_id === $product->id, 409);
        $data = json_decode($edition->content, true, flags: JSON_THROW_ON_ERROR);
        abort_unless(($data['verified'] ?? null) === true && in_array($data['kind'], ['single', 'set'], true), 409);
        $matches = array_values(array_filter($data['variants'], fn ($v) => $v['id'] === $id));
        abort_unless(count($matches) === 1, 409, 'SKU retired');
        $colour = $matches[0]['colour'] ?? null;
        $size = $matches[0]['size'] ?? null;
        abort_unless(Piece::combination($size, $colour, $data['kind']) === $sku->combination, 409);
        if (! $price) {
            return [];
        }
        $unit = $edition->price;
        abort_unless(is_int($unit) && $unit > 0 && $unit % 100 === 0 && $unit === $data['price'], 409);

        return [
            'sku_id' => $id, 'edition_id' => $edition->id, 'name' => $data['name'], 'kind' => $data['kind'],
            'colour' => $colour, 'size' => $size, 'quantity' => $quantity, 'unit_price' => $unit,
            'line_total' => (new Poisha($unit))->times($quantity)->value,
        ];
    }

    public function productRevision(int $sku): int
    {
        return $this->products[$this->skus[$sku]->product_id]->revision;
    }

    /** @param list<array<string,mixed>> $lines */
    public function verifyIdentity(array $lines): void
    {
        foreach ($lines as $line) {
            $key = Piece::combination($line['size'], $line['colour'], $line['kind']);
            abort_unless(($this->skus[$line['sku_id']]->combination ?? null) === $key, 409, 'SKU identity mismatch');
        }
    }
}
