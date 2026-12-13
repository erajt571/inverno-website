<?php

namespace Tests;

use App\Identity\OwnerAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final class PublicationTest extends OwnerTestCase
{
    private const SHOP = 'https://shop.inverno.test';

    /** @return TestResponse<Response> */
    private function send(string $path, string $body, string $type = 'application/json', ?string $key = null): TestResponse
    {
        $this->refreshApplication();

        return $this->call('POST', self::ORIGIN.$path, [], ['__Host-inverno-studio' => $this->cookie], [], [
            'HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_CSRF_TOKEN' => $this->csrf, 'HTTP_X_OPERATION' => $key ?? bin2hex(random_bytes(32)),
            'CONTENT_TYPE' => $type, 'HTTP_X_RIGHTS' => 'confirmed', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function photo(): string
    {
        $img = imagecreatetruecolor(640, 720);
        ob_start();
        imagejpeg($img);
        $bytes = (string) ob_get_clean();
        $tag = 'private location'.random_bytes(8);
        $file = substr($bytes, 0, 2)."\xff\xfe".pack('n', strlen($tag) + 2).$tag.substr($bytes, 2);
        $asset = $this->send('/photos', $file, 'image/jpeg')->assertOk()->json('asset');
        self::assertSame($file, DB::table('media_files')->where(['media_id' => $asset, 'file' => 'original'])->value('body'));
        $response = $this->visit('/photos/'.$asset.'/320.webp')->assertOk()->assertHeader('Content-Type', 'image/webp');
        self::assertStringNotContainsString($tag, (string) $response->getContent());
        $this->visit('/photos/'.$asset.'/original')->assertNotFound();
        $this->get(self::SHOP.'/photos/'.$asset.'/320.webp')->assertNotFound();

        return $asset;
    }

    /** @return array<string,mixed> */
    private function draft(): array
    {
        $this->loginWith($this->device);
        $asset = $this->photo();
        $data = ['name' => 'Sample knit', 'description' => 'A test piece', 'price' => '100.09', 'category' => 'Knit', 'collection' => 'Summer', 'kind' => 'single', 'verified' => true,
            'variants' => [['size' => 'S', 'colour' => 'Berry', 'count' => '55'], ['size' => 'M', 'colour' => 'Green', 'count' => null]],
            'gallery' => [['asset' => $asset, 'alt' => 'Knit', 'colour' => null]], 'basis' => 'garment', 'chart' => [['size' => 'S', 'label' => 'Chest', 'value' => '32'], ['size' => 'M', 'label' => 'Chest', 'value' => '34']]];
        $key = bin2hex(random_bytes(32));
        $json = json_encode(['revision' => 0, 'action' => 'save', 'data' => $data], JSON_THROW_ON_ERROR);
        $id = $this->send('/website', $json, key: $key)->assertOk()->json('id');
        $this->send('/website', $json, key: $key)->assertOk()->assertJsonPath('id', $id);
        $this->send('/website', $json.' ', key: $key)->assertConflict();
        $publish = json_encode(['action' => 'publish', 'revision' => 1, 'id' => $id], JSON_THROW_ON_ERROR);
        $this->send('/website', $publish)->assertUnprocessable();
        $this->visit('/website/'.$id)->assertOk();
        $skus = DB::table('skus')->where('product_id', $id)->orderBy('id')->pluck('id');
        foreach ($skus as $i => $sku) {
            DB::table('verified_stock')->insert(['sku_id' => $sku, 'available' => $i, 'independent' => true]);
        }

        return compact('id', 'publish', 'data', 'asset', 'skus');
    }

    public function test_only_stateless_shop_pages_are_public(): void
    {
        foreach (['/', '/shop', '/collections', '/sale', '/care/help'] as $path) {
            $page = $this->get(self::SHOP.$path)->assertOk()->assertHeader('Cache-Control', 'max-age=0, must-revalidate, public')->assertDontSee('csrf-token');
            self::assertEmpty($page->headers->getCookies());
        }
        $this->get(self::SHOP.'/health')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get(self::SHOP.'/shop?q[]=a')->assertStatus(400)->assertHeader('Cache-Control', 'no-store, private');
        $this->get(self::ORIGIN.'/shop')->assertNotFound();
        $this->visit('/preview/1')->assertUnauthorized();
        $this->get(self::SHOP.'/checkout')->assertNotFound();
    }

    public function test_unauthorized_csrf_and_unsafe_photos(): void
    {
        $this->visit('/website')->assertUnauthorized();
        $this->visit('/sign-in');
        $this->send('/photos', 'junk', 'image/jpeg')->assertUnauthorized();
        $this->loginWith($this->device);
        $this->send('/photos', '<svg/>', 'image/png')->assertStatus(415);
        $this->send('/photos', str_repeat('x', 8388609), 'image/jpeg')->assertStatus(413);
        $this->send('/photos', "\xff\xd8broken", 'image/jpeg')->assertStatus(415);
        $this->send('/photos', 'https://example.invalid/file', 'text/plain')->assertStatus(415);
        $this->csrf = 'wrong';
        $this->send('/website', '{}')->assertStatus(419);
        $this->send('/photos', 'junk', 'image/jpeg')->assertStatus(419);
    }

    public function test_revocation_between_middleware_and_publication_rolls_back(): void
    {
        $d = $this->draft();
        $count = DB::table('operations')->count();
        $worker = new HttpWorker('/website', $this->cookie, $this->csrf, $d['publish'], 'publishing');
        $worker->await('operation');
        (new OwnerAccess)->revokeOthers(1, DB::table('passkeys')->value('id'));
        $worker->release();
        self::assertSame(403, $worker->result()['status']);
        self::assertSame($count, DB::table('operations')->count());
        self::assertNull(DB::table('products')->find($d['id'])->published);
    }

    public function test_atomic_publication_and_content_only_restore(): void
    {
        $d = $this->draft();
        $id = $d['id'];
        $stock = fn () => DB::table('verified_stock')->whereIn('sku_id', $d['skus'])->orderBy('sku_id')->pluck('available')->all();
        $this->send('/website', $d['publish'])->assertOk();
        $this->send('/website', $d['publish'])->assertConflict();
        $product = DB::table('products')->find($id);
        $edition = $product->published;
        $url = self::SHOP.'/products/'.$product->slug;
        $this->get($url.'?colour=Green')->assertOk()->assertSee('Sample knit')->assertSee('100.09')->assertSee('Garment', false)->assertSee('data-colour="Green"', false)->assertSee('application/ld+json')->assertSee($url, false);
        $this->get(self::SHOP.'/shop?colour=Berry&size=M')->assertOk()->assertDontSee('Sample knit');
        $this->get(self::SHOP.'/shop?colour=Berry&size=S&available=1')->assertOk()->assertDontSee('Sample knit');
        $this->get(self::SHOP.'/shop?q=sample&size=M&available=1&sort=low')->assertOk()->assertSee('Sample knit');
        $this->get(self::SHOP.'/collections/summer')->assertOk()->assertSee('Sample knit');
        $this->get(self::SHOP.'/sitemap.xml')->assertOk()->assertSee($url, false)->assertDontSee('preview');
        $this->get(self::SHOP.'/photos/'.$d['asset'].'/320.webp')->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->get(self::SHOP.'/photos/'.$d['asset'].'/original')->assertNotFound();
        $d['data']['name'] = 'Private revision';
        $d['data']['variants'][0]['count'] = 12;
        $this->send('/website', json_encode(['action' => 'save', 'id' => $id, 'revision' => 2, 'data' => $d['data']], JSON_THROW_ON_ERROR))->assertOk();
        $this->visit('/preview/'.$id)->assertOk()->assertSee('Private revision')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get($url)->assertOk()->assertDontSee('Private revision')->assertSee('Sample knit');
        $this->get(self::SHOP.'/preview/'.$id)->assertNotFound();
        self::assertStringNotContainsString('Private revision', DB::table('editions')->find($edition)->content);
        $this->send('/website', json_encode(['action' => 'restore', 'id' => $id, 'revision' => 3, 'edition' => $edition], JSON_THROW_ON_ERROR))->assertOk();
        self::assertStringContainsString('Sample knit', DB::table('products')->find($id)->draft);
        self::assertSame(12, DB::table('skus')->find($d['skus'][0])->proposed);
        $this->send('/website', json_encode(['action' => 'archive', 'id' => $id, 'revision' => 4], JSON_THROW_ON_ERROR))->assertOk();
        self::assertNull(DB::table('products')->find($id)->published);
        $this->get($url)->assertNotFound();
        $this->get(self::SHOP.'/photos/'.$d['asset'].'/320.webp')->assertNotFound();
        self::assertSame([0, 1], $stock());
    }
}
