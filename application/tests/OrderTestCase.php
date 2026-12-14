<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\Catalogue;
use App\Integrity\Operation;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\PendingOrders;
use App\Orders\Quote;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

abstract class OrderTestCase extends OwnerTestCase
{
    protected PendingOrders $orders;

    protected Channel $web;

    protected Channel $manual;

    protected string $copy;

    protected string $proof;

    protected int $sku;

    protected int $product;

    /** @var list<int> */
    protected array $fixtures = [];

    /** @var list<array{sku:int,quantity:int}> */
    protected array $items;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('order_policy')->delete();
        DB::table('order_policy')->insert(['id' => 1, 'version' => 1, 'terms' => 'Fixture policy']);
        $this->orders = new PendingOrders($this->copy = random_bytes(32));
        $this->web = Channel::website($this->proof = random_bytes(32));
        $this->manual = Channel::instagram(User::query()->findOrFail(1), 1);
        $this->sku = $this->piece(119000, 3);
        $this->product = DB::table('skus')->find($this->sku)->product_id;
        $this->items = [['sku' => $this->sku, 'quantity' => 1]];
    }

    protected function tearDown(): void
    {
        // These minimal price fixtures have no gallery. Keep them out of later shop tests.
        DB::table('products')->whereIn('id', $this->fixtures)->update(['published' => null, 'archived' => true]);
        DB::table('order_policy')->delete();
        parent::tearDown();
    }

    // Minimal synthetic edition. PublicationTest covers the HTTP media and editorial gates.
    protected function piece(int $price, ?int $stock, string $kind = 'single'): int
    {
        $data = ['name' => 'Sample', 'verified' => true, 'kind' => $kind, 'variants' => [['size' => 'M', 'colour' => 'Wine']],
            'gallery' => [], 'chart' => [], 'price' => $price];
        $id = (int) (new Operation)->run('fixture', 'save', random_bytes(32), 'sample',
            fn ($op) => (string) (new Catalogue)->save($data, $op));
        $this->fixtures[] = $id;
        $sku = DB::table('skus')->where('product_id', $id)->sole()->id;
        if ($stock !== null) {
            StockFixture::initialize($id, $sku, $stock);
        }
        $this->publish($id, $price);

        return $sku;
    }

    protected function publish(int $id, int $price, bool $retire = false): void
    {
        $product = DB::table('products')->find($id);
        $data = json_decode($product->draft, true, flags: JSON_THROW_ON_ERROR);
        $data['price'] = $price;
        if ($retire) {
            $data['variants'] = [];
        }
        $edition = DB::table('editions')->insertGetId(['product_id' => $id, 'revision' => $product->revision,
            'content' => json_encode($data, JSON_THROW_ON_ERROR), 'price' => $price]);
        DB::table('products')->where('id', $id)->update(['published' => $edition, 'revision' => $product->revision + 1]);
    }

    /** @param array<string,mixed> $changes */
    protected function body(Quote $quote, array $changes = []): string
    {
        return json_encode($changes + [
            'items' => $this->items, 'fingerprint' => $quote->fingerprint, 'agreed' => true,
            'contact' => ['name' => 'Fixture Guest', 'phone' => '01700-000 000', 'district' => 'Sample',
                'area' => 'Example', 'address' => "  Test\n  Lane  ", 'note' => 'Private fixture'],
        ], JSON_THROW_ON_ERROR);
    }

    protected function denied(int $status, callable $action): void
    {
        try {
            $action();
            self::fail('Request was accepted');
        } catch (HttpException $e) {
            self::assertSame($status, $e->getStatusCode());
        }
    }
}
