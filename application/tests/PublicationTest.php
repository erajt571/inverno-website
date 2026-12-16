<?php

namespace Tests;

use App\Catalogue\Film;
use App\Catalogue\MediaStore;
use App\Catalogue\Photograph;
use App\Catalogue\Site;
use App\Identity\OwnerAccess;
use App\Inventory\Inventory;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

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
        $digest = DB::table('media_files')->where(['media_id' => $asset, 'file' => 'original'])->value('digest');
        self::assertSame(hash('sha256', $file), $digest);
        self::assertSame($file, file_get_contents(MediaStore::path($digest)));
        $response = $this->visit('/photos/'.$asset.'/320.webp')->assertOk()->assertHeader('Content-Type', 'image/webp');
        self::assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);
        self::assertStringNotContainsString($tag, (string) file_get_contents($response->baseResponse->getFile()->getPathname()));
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
            StockFixture::initialize($id, $sku, $i);
        }

        return compact('id', 'publish', 'data', 'asset', 'skus');
    }

    public function test_site_publication_is_reviewed_bound_to_dependencies_and_restores_only_copy(): void
    {
        $this->visit('/sign-in');
        $this->send('/content', '{}')->assertUnauthorized();
        $d = $this->draft();
        $id = $d['id'];
        $photo = $this->photo();
        $path = self::SHOP.'/photos/'.$photo.'/320.webp';
        $seed = DB::table('order_policy')->insertOrIgnore(['id' => 1, 'version' => 1, 'terms' => 'Test policy']);
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->count(), ['stock_events', 'reservations', 'orders', 'replacement_holds', 'order_policy']);
        $counts = $snapshot();
        $start = Site::read();
        $version = (int) DB::table('site_state')->value('draft');
        $change = fn ($data, $key = null) => $this->send('/content', json_encode($data, JSON_THROW_ON_ERROR), key: $key);
        $draft = Site::blank();
        $draft['opening'] = array_replace($draft['opening'], ['enabled' => true, 'photo' => $photo, 'alt' => 'Sample image', 'description' => 'Static fallback', 'products' => [$id], 'title' => 'Test campaign']);
        $draft['collections'][] = ['key' => 'aabbccddeeff0011', 'name' => 'An edit', 'products' => [$id]];
        $draft['looks'] = $draft['collections'];
        $save = ['action' => 'save', 'version' => $version];
        $change($save + ['content' => array_replace($draft, ['instagram' => '../unsafe'])])->assertUnprocessable();
        $change($save + ['content' => $draft + ['fee' => 1]])->assertUnprocessable();
        $change($save + ['content' => $draft])->assertOk();
        $change(['action' => 'review', 'version' => ++$version])->assertUnprocessable();
        $codec = getenv('TEST_FILM_WORKER') === '1';
        $source = $codec ? $this->syntheticClip() : $this->containerBytes();
        $film = $this->send('/films', $source, 'video/mp4')->assertOk()->json('id');
        if ($codec) {
            self::assertTrue(Film::work());
        } else {
            // Synthetic byte fixtures keep the complete rights journey in codec-free CI.
            MediaStore::exclusive(function () use ($film) {
                foreach (Film::WIDTHS as $width) {
                    $files[$width] = ['digest' => MediaStore::put(random_bytes(256)), 'length' => 256];
                }
                DB::table('studio_films')->where('id', $film)->update(['status' => 'ready', 'files' => json_encode($files, JSON_THROW_ON_ERROR)]);
            });
        }
        $files = Film::verified($film);
        $clip = '/clips/'.$files[480]['digest'].'.mp4';
        $draft['opening']['film'] = $film;
        $this->get(self::SHOP.$clip)->assertNotFound();
        $draft['opening']['poster'] = $photo;
        $save['version'] = $version;
        $change($save + ['content' => $draft])->assertOk();
        $change($save + ['content' => $draft])->assertConflict();
        $review = ['action' => 'review', 'version' => ++$version];
        $change($review)->assertUnprocessable();
        $this->send('/website', $d['publish'])->assertOk();
        $this->get($path)->assertNotFound();
        $this->visit('/content')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->visit('/content-preview/'.$version)->assertOk()->assertSee('Test campaign')->assertSee('Static fallback')->assertDontSee('data-add');
        $this->visit('/preview/'.$id.'/card')->assertOk()->assertSee('/preview/'.$id);
        $this->get(self::SHOP.'/content-preview/'.$version)->assertNotFound();
        $this->get(self::SHOP.'/?version='.$version)->assertOk()->assertDontSee('Test campaign');
        $this->get(self::SHOP.'/edits/aabbccddeeff0011')->assertNotFound();
        $this->get(self::SHOP.'/sitemap.xml')->assertDontSee('aabbccddeeff0011');
        self::assertSame($start, Site::read());
        $publish = ['action' => 'publish', 'version' => $version, 'approved' => true];
        $this->visit($clip)->assertOk();
        $this->visit('/content-preview/'.$version)->assertSee($clip);
        $change($review)->assertUnprocessable();
        $rights = fn ($approved, $previous, $key = null) => $this->send('/films/rights', json_encode(['id' => $film, 'previous' => $previous, 'approved' => $approved, 'confirmed' => true], JSON_THROW_ON_ERROR), key: $key);
        $grant = bin2hex(random_bytes(32));
        $rights(true, 0, $grant)->assertOk();
        $first = Film::decision($film);
        self::assertSame([1, 1, $film], [$first->actor, $first->epoch, $first->film]);
        self::assertNotEmpty($first->created_at);
        self::assertSame('catalogue.rights', DB::table('operations')->find($first->operation_id)->action);
        foreach (['update', 'delete'] as $verb) {
            try {
                $query = DB::table('film_rights')->where('id', $first->id);
                $verb === 'update' ? $query->update(['approved' => 0]) : $query->delete();
                self::fail();
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            }
        }
        $stale = $change($review)->assertOk()->json('proof');
        $rights(false, $first->id)->assertOk();
        $rights(true, 0, $grant)->assertOk();
        $rights(true, 0)->assertConflict();
        $change($publish + ['proof' => $stale])->assertUnprocessable();
        $rights(true, Film::decision($film)->id)->assertOk();
        $change($publish + ['proof' => $stale])->assertConflict();
        $change($publish + ['proof' => 'invented'])->assertConflict();
        $proof = $change($review)->assertOk()->json('proof');
        $this->send('/website', json_encode(['action' => 'publish', 'revision' => 2, 'id' => $id], JSON_THROW_ON_ERROR))->assertOk();
        $change($publish + compact('proof'))->assertConflict();
        DB::table('media')->where('id', $photo)->update(['rights' => 'pending']);
        $change($review)->assertUnprocessable();
        DB::table('media')->where('id', $photo)->update(['rights' => 'approved']);
        $file = MediaStore::path(DB::table('media_files')->where(['media_id' => $photo, 'file' => 'original'])->value('digest'));
        $bytes = file_get_contents($file);
        try {
            file_put_contents($file, 'damaged');
            $change($review)->assertUnprocessable();
        } finally {
            file_put_contents($file, $bytes);
        }
        $derivative = MediaStore::path($files[720]['digest']);
        $before = file_get_contents($derivative);
        try {
            file_put_contents($derivative, 'damaged');
            $change($review)->assertUnprocessable();
        } finally {
            file_put_contents($derivative, $before);
        }
        $proof = $change($review)->assertOk()->json('proof');
        if ($seed) {
            DB::table('order_policy')->where('id', 1)->increment('version');
            $change($publish + compact('proof'))->assertConflict();
            $proof = $change($review)->assertOk()->json('proof');
        }
        config(['database.connections.competing' => config('database.connections.mariadb')]);
        $second = DB::connection('competing');
        $second->statement('SET SESSION innodb_lock_wait_timeout=0');
        DB::transaction(function () use ($second, $review, $id, $d) {
            Site::change($review, 'unused', 1);
            foreach (['products' => ['id' => $id], 'verified_stock' => ['sku_id' => $d['skus'][0]], 'site_state' => ['id' => 1], 'order_policy' => ['id' => 1]] as $table => $where) {
                try {
                    $second->table($table)->where($where)->lockForUpdate()->first();
                    self::fail('Required lock missing on '.$table);
                } catch (QueryException $e) {
                    self::assertSame(1205, $e->errorInfo[1]);
                }
            }
        });
        $key = bin2hex(random_bytes(32));
        $publish += compact('proof');
        $change($publish, $key)->assertOk();
        $change($publish, $key)->assertOk();
        $change($publish)->assertConflict();
        self::assertSame($draft, Site::read());
        $this->get($path)->assertOk();
        $this->get(self::SHOP.'/')->assertOk()->assertSee($clip)->assertDontSee($film);
        $this->get(self::SHOP.$clip)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $original = MediaStore::path($film);
        try {
            file_put_contents($original, 'corrupt');
            $this->get(self::SHOP.'/')->assertSee('Static fallback')->assertDontSee($clip);
            $this->get(self::SHOP.$clip)->assertNotFound();
        } finally {
            file_put_contents($original, $source);
        }
        $this->get(self::SHOP.$clip, ['Range' => 'bytes=0-99'])->assertStatus(206)->assertHeader('Content-Length', '100')->assertHeader('Content-Type', 'video/mp4');
        $this->get(self::SHOP.'/clips/'.$film.'.mp4')->assertNotFound();
        $this->get(self::SHOP.'/')->assertOk()->assertSee('Test campaign')->assertSee('Static fallback')->assertDontSee('site_editions')->assertDontSee('physical');
        $this->get(self::SHOP.'/edits/aabbccddeeff0011')->assertOk()->assertSee('An edit')->assertSee('Sample knit');
        $this->get(self::SHOP.'/sitemap.xml')->assertSee('/edits/aabbccddeeff0011');
        $archive = json_encode(['action' => 'archive', 'id' => $id, 'revision' => 3], JSON_THROW_ON_ERROR);
        $this->send('/website', $archive)->assertConflict();
        $edition = ++$version;
        $rights(false, Film::decision($film)->id)->assertOk();
        $change($publish, $key)->assertOk();
        $this->get(self::SHOP.'/')->assertSee('Static fallback')->assertDontSee('/clips/');
        $this->get(self::SHOP.$clip)->assertNotFound();
        $this->get(self::SHOP.$clip, ['Range' => 'bytes=0-99'])->assertNotFound();
        $this->visit($clip)->assertOk();
        $change(['action' => 'restore', 'version' => $version, 'edition' => $edition])->assertUnprocessable();
        $rights(true, Film::decision($film)->id)->assertOk();
        $this->get(self::SHOP.$clip)->assertNotFound();
        self::assertSame($draft, Site::read());
        $change(['action' => 'save', 'version' => $version, 'content' => $start])->assertOk();
        $proof = $change(['action' => 'review', 'version' => ++$version])->assertOk()->json('proof');
        $change(['action' => 'publish', 'version' => $version, 'proof' => $proof, 'approved' => true])->assertOk();
        $this->get($path)->assertNotFound();
        $this->get(self::SHOP.$clip)->assertNotFound();
        $restore = ['action' => 'restore', 'version' => ++$version, 'edition' => $edition];
        $change($restore)->assertOk();
        self::assertSame($draft, Site::read(++$version));
        self::assertSame($start, Site::read());
        $this->send('/website', $archive)->assertOk();
        $change(['version' => $version] + $restore)->assertUnprocessable();
        $change(['action' => 'review', 'version' => $version])->assertUnprocessable();
        self::assertSame($counts, $snapshot());
        $change(['action' => 'save', 'version' => $version, 'content' => $start])->assertOk();
        $worker = new HttpWorker('/films/rights', $this->cookie, $this->csrf, json_encode(['id' => $film,
            'previous' => Film::decision($film)->id, 'approved' => false, 'confirmed' => true], JSON_THROW_ON_ERROR), 'publishing');
        $worker->await('operation');
        (new OwnerAccess)->revokeOthers(1, DB::table('passkeys')->value('id'));
        $worker->release();
        self::assertSame(403, $worker->result()['status']);
        self::assertSame(1, Film::decision($film)->approved);
        try {
            (require database_path('migrations/2026_12_16_000027_film_rights.php'))->down();
            self::fail();
        } catch (\RuntimeException $error) {
            self::assertSame('Preserve film history.', $error->getMessage());
        }
        if ($seed) {
            DB::table('order_policy')->delete();
        }
        $this->expectException(QueryException::class);
        DB::table('site_editions')->where('version', $edition)->delete();
    }

    private function containerBytes(): string
    {
        return pack('N', 32).'ftypisom'.str_repeat("\0", 20).random_bytes(16);
    }

    public function test_upload_rollback_keeps_existing_objects_and_conflicts_do_not_stage(): void
    {
        $this->loginWith($this->device);
        $raw = $this->containerBytes();
        $path = MediaStore::path(hash('sha256', $raw));
        $this->send('/films', $raw, 'video/mp4', 'invalid')->assertUnprocessable();
        self::assertFileDoesNotExist($path);
        DB::unprepared("CREATE TRIGGER reject_fixture BEFORE INSERT ON studio_films FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Rollback fixture'");
        try {
            $this->send('/films', $raw, 'video/mp4')->assertStatus(500);
            self::assertFileDoesNotExist($path);
            MediaStore::exclusive(fn () => MediaStore::put($raw));
            $this->send('/films', $raw, 'video/mp4')->assertStatus(500);
            self::assertSame($raw, file_get_contents($path));
        } finally {
            DB::unprepared('DROP TRIGGER reject_fixture');
        }
        $this->travel(61)->seconds();
        $key = bin2hex(random_bytes(32));
        $id = $this->send('/films', $raw, 'video/mp4', $key)->assertOk()->json('id');
        $this->send('/films', $raw, 'video/mp4', $key)->assertOk()->assertJsonPath('id', $id);
        $other = $this->containerBytes();
        $this->send('/films', $other, 'video/mp4', $key)->assertConflict();
        self::assertFileDoesNotExist(MediaStore::path(hash('sha256', $other)));
        self::assertTrue(Film::work());
        $this->travelBack();
    }

    public function test_three_expired_attempts_stop_until_a_new_authorized_cycle(): void
    {
        $this->loginWith($this->device);
        $id = $this->send('/films', $this->containerBytes(), 'video/mp4')->assertOk()->json('id');
        $claim = new \ReflectionMethod(Film::class, 'claim');
        foreach ([1, 2, 3] as $attempt) {
            self::assertSame($attempt, $claim->invoke(null)->attempt);
            self::assertNull($claim->invoke(null));
            $this->travel(11)->minutes();
        }
        self::assertTrue(Film::work());
        self::assertFalse(Film::work());
        $row = DB::table('studio_films')->find($id);
        self::assertSame(['failed', 3], [$row->status, $row->attempt]);
        $retry = fn ($attempt) => $this->send('/films/retry', json_encode(['id' => $id, 'attempt' => $attempt], JSON_THROW_ON_ERROR));
        $retry(2)->assertConflict();
        $retry(3)->assertOk();
        self::assertTrue(Film::work());
        self::assertSame(4, DB::table('studio_films')->find($id)->attempt);
        $retry(3)->assertConflict();
        $this->travelBack();
    }

    private function syntheticClip(): string
    {
        $make = new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=360x640:rate=24', '-t', '1', '-c:v', 'libx264', '-metadata', 'comment='.bin2hex(random_bytes(8)), '-movflags', 'frag_keyframe+empty_moov', '-f', 'mp4', 'pipe:1']);

        return $make->mustRun()->getOutput();
    }

    public function test_film_quarantine_and_worker_fail_closed_and_support_retry(): void
    {
        $this->loginWith($this->device);
        $this->send('/films', 'unsafe', 'video/mp4')->assertStatus(415);
        $fake = pack('N', 32).'ftypisom'.str_repeat("\0", 20).random_bytes(16);
        $id = $this->send('/films', $fake, 'video/mp4')->assertOk()->json('id');
        self::assertTrue(Film::work());
        self::assertSame('failed', DB::table('studio_films')->find($id)->status);
        $this->send('/films/retry', json_encode(['id' => $id, 'attempt' => 1], JSON_THROW_ON_ERROR))->assertOk();
        self::assertTrue(Film::work());
        self::assertSame(2, DB::table('studio_films')->find($id)->attempt);
        $this->get(self::SHOP.'/clips/'.$id.'.mp4')->assertNotFound();
        $this->visit('/clips/'.$id.'.mp4')->assertNotFound();

        // The pinned web image deliberately has no codec dependency.
        if (getenv('TEST_FILM_WORKER') === '1') {
            $body = $this->syntheticClip();
            $id = $this->send('/films', $body, 'video/mp4')->assertOk()->json('id');
            self::assertTrue(Film::work());
            $this->send('/films', $body, 'video/mp4')->assertStatus(429);
            $this->travel(61)->seconds();
            $this->send('/films', $body, 'video/mp4')->assertOk()->assertJsonPath('id', $id);
            $this->travelBack();
            self::assertFalse(Film::work());
            $files = Film::verified($id);
            $clip = '/clips/'.$files[480]['digest'].'.mp4';
            $this->get(self::SHOP.$clip)->assertNotFound();
            $this->visit($clip)->assertOk()->assertHeader('Content-Type', 'video/mp4');
            self::assertContains($id, Film::retained());

            // Lose the lease after the storage precheck, before the final guarded update.
            $this->travel(125)->seconds();
            $next = $this->send('/films', $this->syntheticClip(), 'video/mp4')->assertOk()->json('id');
            config(['database.connections.reclaim' => config('database.connections.mariadb')]);
            $reclaimed = false;
            DB::listen(function (QueryExecuted $event) use ($next, &$reclaimed) {
                if (! $reclaimed && str_contains($event->sql, 'select exists') && str_contains($event->sql, 'studio_films') && in_array($next, $event->bindings, true)) {
                    $reclaimed = true;
                    DB::connection('reclaim')->table('studio_films')->where('id', $next)->increment('attempt');
                }
            });
            self::assertTrue(Film::work());
            self::assertTrue($reclaimed);
            $lost = DB::table('studio_films')->find($next);
            self::assertSame([2, 'processing', null], [$lost->attempt, $lost->status, $lost->files]);
            $this->travel(11)->minutes();
            self::assertTrue(Film::work());
            self::assertSame('ready', DB::table('studio_films')->find($next)->status);
            $this->travelBack();
        }
    }

    public function test_company_chapter_needs_all_three_published_studio_frames(): void
    {
        $slots = [];
        foreach ([73, 323, 125, 320] as $n) {
            $slots[$n] = ['ref' => $n, 'url' => '/products/example', 'name' => 'Sample', 'src' => '/sample.jpg', 'set' => '/sample.webp 480w'];
        }
        $assets = ['poster' => 'poster.webp', '480' => '480.mp4', '720' => '720.mp4', '1080' => '1080.mp4'];
        $this->view('chapters', compact('slots', 'assets'))->assertSee('id="company"', false);
        $this->view('chapters', compact('slots', 'assets'))->assertSee('poster.webp')->assertDontSee('.mp4');
        $this->get(self::SHOP.'/edition/'.str_repeat('a', 64).'.mp4')->assertNotFound();
        foreach ([73, 323, 125] as $missing) {
            $this->view('chapters', ['slots' => array_diff_key($slots, [$missing => true]), 'assets' => $assets])->assertDontSee('id="company"', false);
        }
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
        $this->visit('/content-preview/1')->assertUnauthorized();
        $this->visit('/content')->assertUnauthorized();
        $this->get(self::SHOP.'/checkout')->assertOk()->assertSee('Checkout is')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get(self::SHOP.'/sitemap.xml')->assertDontSee('/checkout')->assertDontSee('/order')->assertDontSee('/receipt');
    }

    // Keep the real oversized payload independent of prior HTTP tests' heap usage.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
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

    public function test_permission_is_explicit_versioned_and_limited_to_the_saved_draft(): void
    {
        $d = $this->draft();
        $id = $d['id'];
        $pending = $d['asset'];
        DB::table('media')->where('id', $pending)->update(['rights' => 'pending']);
        $this->send('/website', $d['publish'])->assertUnprocessable();
        $body = ['id' => $id, 'revision' => 1, 'action' => 'clear', 'photos' => [$pending]];
        $this->send('/website', json_encode($body, JSON_THROW_ON_ERROR))->assertUnprocessable();
        $body['confirmed'] = true;
        $invalid = $body;
        $invalid['photos'][] = str_repeat('a', 64);
        $this->send('/website', json_encode($invalid, JSON_THROW_ON_ERROR))->assertUnprocessable();
        $json = json_encode($body, JSON_THROW_ON_ERROR);
        $key = bin2hex(random_bytes(32));
        $this->send('/website', $json, key: $key)->assertOk();
        $this->send('/website', $json, key: $key)->assertOk();
        $this->send('/website', $json)->assertConflict();
        $row = DB::table('products')->find($id);
        $data = json_decode($row->draft, true, flags: JSON_THROW_ON_ERROR);
        $approved = $data['gallery'][0]['asset'];
        self::assertNotSame($pending, $approved);
        self::assertFalse($data['verified']);
        self::assertSame('pending', DB::table('media')->where('id', $pending)->value('rights'));
        self::assertSame('approved', DB::table('media')->where('id', $approved)->value('rights'));
        self::assertSame(1, DB::table('photo_clearances')->where('pending', $pending)->where('approved', $approved)->count());
        self::assertTrue(MediaStore::complete([$pending, $approved]));
        self::assertSame(0, DB::table('media')->where('id', $approved)->value('bytes'));
        $this->get(self::SHOP.'/photos/'.$approved.'/320.webp')->assertNotFound();
        $save = ['id' => $id, 'revision' => 2, 'action' => 'save', 'data' => $d['data']];
        $save['data']['gallery'][0]['asset'] = $approved;
        $this->send('/website', json_encode($save, JSON_THROW_ON_ERROR))->assertOk();
        $this->send('/website', json_encode(['id' => $id, 'revision' => 3, 'action' => 'publish'], JSON_THROW_ON_ERROR))->assertOk();
        $replacement = $this->photo();
        $save['data']['gallery'][0]['asset'] = $replacement;
        $save['revision'] = 4;
        $this->send('/website', json_encode($save, JSON_THROW_ON_ERROR))->assertOk();
        $this->get(self::SHOP.'/photos/'.$approved.'/320.webp')->assertOk();
        $this->get(self::SHOP.'/photos/'.$pending.'/320.webp')->assertNotFound();
        $this->get(self::SHOP.'/photos/'.$replacement.'/320.webp')->assertNotFound();
    }

    public function test_missing_and_damaged_media_prevent_publication_and_recovery_uses_the_same_hash(): void
    {
        $d = $this->draft();
        $asset = $d['asset'];
        $digest = DB::table('media_files')->where('media_id', $asset)->where('file', 'original')->value('digest');
        $path = MediaStore::path($digest);
        $bytes = (string) file_get_contents($path);
        self::assertFalse(Schema::hasColumn('media_files', 'body'));
        try {
            unlink($path);
            $this->send('/website', $d['publish'])->assertUnprocessable();
            file_put_contents($path, str_repeat('X', strlen($bytes)));
            $this->send('/website', $d['publish'])->assertUnprocessable();
            self::assertNull(DB::table('products')->find($d['id'])->published);
        } finally {
            file_put_contents($path, $bytes);
        }
        $this->send('/website', $d['publish'])->assertOk();
    }

    public function test_rolled_back_photo_leaves_no_unreferenced_private_original(): void
    {
        $image = imagecreatetruecolor(320, 400);
        ob_start();
        imagejpeg($image);
        $raw = (string) ob_get_clean();
        $raw = substr($raw, 0, 2)."\xff\xfe".pack('n', 10).random_bytes(8).substr($raw, 2);
        $photo = Photograph::prepare($raw, 'image/jpeg');
        $path = MediaStore::path(hash('sha256', $raw));
        try {
            $photo->staged(fn () => DB::transaction(function () use ($photo, $path) {
                self::assertFileExists($path);
                $photo->persist();
                throw new \RuntimeException('Rollback fixture');
            }));
            self::fail();
        } catch (\RuntimeException $exception) {
            self::assertSame('Rollback fixture', $exception->getMessage());
        }
        self::assertFileDoesNotExist($path);
    }

    public function test_atomic_publication_and_content_only_restore(): void
    {
        $d = $this->draft();
        $id = $d['id'];
        $stock = fn () => array_column(Inventory::balances($d['skus']->all()), 'available');
        $this->send('/website', $d['publish'])->assertOk();
        $this->send('/website', $d['publish'])->assertConflict();
        $product = DB::table('products')->find($id);
        $edition = $product->published;
        $url = self::SHOP.'/products/'.$product->slug;
        $this->get($url.'?colour=Green')->assertOk()->assertSee('Sample knit')->assertDontSee('data-limit')->assertSee('100.09')->assertSee('Garment', false)->assertSee('data-colour="Green"', false)->assertSee('application/ld+json')->assertSee($url, false);
        $variants = $this->getJson(self::SHOP.'/bag')->assertOk()->collect('pieces')->firstWhere('name', 'Sample knit')['variants'];
        self::assertSame(['Sold out', 'Available'], array_column($variants, 'status'));
        foreach ($variants as $variant) {
            self::assertSame(['sku', 'colour', 'size', 'status', 'photo'], array_keys($variant));
        }
        $this->get(self::SHOP.'/shop?colour=Berry&size=M')->assertOk()->assertDontSee('Sample knit');
        $this->get(self::SHOP.'/shop?colour=Berry&size=S&available=1')->assertOk()->assertDontSee('Sample knit');
        $this->get(self::SHOP.'/shop?q=sample&size=M&available=1&sort=low')->assertOk()->assertSee('/products/'.$product->slug);
        $this->get(self::SHOP.'/collections/summer')->assertOk()->assertSee('Sample knit');
        $this->get(self::SHOP.'/sitemap.xml')->assertOk()->assertSee($url, false)->assertDontSee('preview');
        $this->get(self::SHOP.'/photos/'.$d['asset'].'/320.webp')->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->get(self::SHOP.'/photos/'.$d['asset'].'/original')->assertNotFound();
        (new Inventory)->record(User::query()->findOrFail(1), 1, random_bytes(32), [
            'product' => $id, 'product_revision' => 2, 'sku' => $d['skus'][1], 'revision' => 1, 'action' => 'correct', 'quantity' => 0,
        ]);
        $this->get($url)->assertOk()->assertSee('OutOfStock')->assertDontSee('sample-'.$d['skus'][1]);
        $this->get(self::SHOP.'/shop?q=sample&size=M&available=1')->assertOk()->assertDontSee('/products/'.$product->slug);
        $d['data']['name'] = 'Private revision';
        $d['data']['variants'][0]['count'] = 12;
        $d['data']['variants'][1]['size'] = 'XL';
        $this->send('/website', json_encode(['action' => 'save', 'id' => $id, 'revision' => 2, 'data' => $d['data']], JSON_THROW_ON_ERROR))->assertOk();
        $this->visit('/website/'.$id)->assertOk()->assertViewHas('page.props.products.0.soldOut', true);
        $this->visit('/preview/'.$id)->assertOk()->assertSee('Private revision')->assertSee('Unconfirmed')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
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
        self::assertSame([0, 0], $stock());
        self::assertSame(3, DB::table('stock_events')->whereIn('sku_id', $d['skus'])->count());
    }
}
