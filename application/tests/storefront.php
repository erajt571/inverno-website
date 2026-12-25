<?php

declare(strict_types=1);

// CLI-only bridge for the isolated storefront browser guard. Never use in production.
use App\Catalogue\Catalogue;
use App\Catalogue\Photograph;
use App\Catalogue\Piece;
use App\Integrity\Operation;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\StockFixture;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}
// The suite leaves a lookup generation active under the synthetic test keys.
if (getenv('LOOKUP_KEYS') === false) {
    putenv('LOOKUP_KEYS='.(require __DIR__.'/lookupKeys.php'));
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';

/** @var array<string,mixed> $input */
$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$manifestPath = storage_path('app/edition/manifest.json');

if (isset($input['fixture'])) {
    $app->make(ConsoleKernel::class)->bootstrap();
    if (DB::connection()->getDatabaseName() !== 'inverno_testing' || config('database.connections.mariadb.host') !== 'sql') {
        exit(2);
    }
    if ($input['fixture'] === 'cleanup') {
        if (($input['createdManifest'] ?? false) === true && is_file($manifestPath)) {
            unlink($manifestPath);
        }
        echo json_encode(['cleaned' => true], JSON_THROW_ON_ERROR);
        exit;
    }
    if ($input['fixture'] !== 'seed') {
        exit(2);
    }
    $createdManifest = false;
    if (! is_file($manifestPath)) {
        $dir = dirname($manifestPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($manifestPath, json_encode(['rights' => 'approved', 'assets' => ['synthetic' => '1']], JSON_THROW_ON_ERROR));
        $createdManifest = true;
    }
    DB::table('users')->insertOrIgnore(['id' => 1]);
    DB::table('order_policy')->insertOrIgnore(['id' => 1, 'version' => 1, 'terms' => 'Payment on delivery.']);
    $service = new Catalogue;
    /** @var list<array{int,string,string,string,string,string,list<array{size:string,colour:string}>,int}> $samples */
    $samples = [
        [73, 'Cable-knit co-ords', 'set', 'Coordinated', '1600', 'Black', [['size' => 'S', 'colour' => 'Black'], ['size' => 'M', 'colour' => 'Black']], 0x3A332E],
        [323, 'Bolero set', 'set', 'Coordinated', '1700', 'Wine', [['size' => 'S', 'colour' => 'Wine'], ['size' => 'M', 'colour' => 'Wine']], 0x51252C],
        [125, 'Mesh shirt', 'single', 'Knitwear', '1800', 'Black', [['size' => 'S', 'colour' => 'Black'], ['size' => 'M', 'colour' => 'Black']], 0x6F655B],
    ];
    foreach ($samples as $n => [$ref, $name, $kind, $category, $price, $colour, $variants, $rgb]) {
        $hasSlot = DB::table('products as p')
            ->join('edition_media as em', 'em.edition_id', '=', 'p.published')
            ->join('media as m', 'm.id', '=', 'em.media_id')
            ->where('m.provenance', 'like', 'edition-ii:'.$ref.' %')
            ->exists();
        if ($hasSlot) {
            continue;
        }
        $img = imagecreatetruecolor(640, 720);
        $fill = imagecolorallocate($img, ($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
        if ($fill !== false) {
            imagefilledrectangle($img, 0, 0, 639, 719, $fill);
        }
        ob_start();
        imagejpeg($img, null, 85);
        $bytes = (string) ob_get_clean();
        $photo = Photograph::prepare($bytes, 'image/jpeg');
        $asset = $photo->staged(fn (): string => DB::transaction(fn (): string => $photo->persist('edition-ii:'.$ref.' · synthetic storefront guard')));
        $chart = [
            ['part' => $kind === 'set' ? 'Top' : null, 'size' => 'S', 'label' => 'Chest', 'value' => '34'],
            ['part' => $kind === 'set' ? 'Top' : null, 'size' => 'M', 'label' => 'Chest', 'value' => '36'],
        ];
        $payload = [
            'name' => $name,
            'price' => $price,
            'gallery' => [['asset' => $asset, 'colour' => $colour, 'alt' => $name.' synthetic study']],
            'variants' => $variants,
            'chart' => $chart,
            'category' => $category,
            'kind' => $kind,
            'collection' => 'Line of sight',
            'description' => 'Synthetic storefront regression guard fixture.',
            'basis' => 'garment',
            'verified' => true,
        ];
        $id = (int) (new Operation)->run(
            'fixture',
            'guard.seed',
            hash('sha256', 'guard-seed-'.$ref, true),
            json_encode($payload, JSON_THROW_ON_ERROR),
            fn (string $op): string => (string) $service->save(Piece::validate($payload), $op),
        );
        foreach (DB::table('skus')->where('product_id', $id)->orderBy('id')->get() as $i => $row) {
            StockFixture::initialize($id, (int) $row->id, $i === 0 ? 4 : 0);
        }
        (new Operation)->run(
            'fixture',
            'guard.publish',
            hash('sha256', 'guard-publish-'.$ref, true),
            (string) $id,
            fn (string $op): string => (string) $service->change(['id' => $id, 'action' => 'publish', 'revision' => 1], $op)['id'],
        );
    }
    echo json_encode(['seeded' => true, 'createdManifest' => $createdManifest], JSON_THROW_ON_ERROR);
    exit;
}

/** @var array<string,string> $cookies */
$cookies = is_array($input['cookies'] ?? null) ? $input['cookies'] : [];
/** @var array<string,string> $reqHeaders */
$reqHeaders = is_array($input['headers'] ?? null) ? $input['headers'] : [];
$request = Request::create(
    (string) $input['url'],
    (string) $input['method'],
    [],
    $cookies,
    [],
    ['HTTPS' => 'on', 'SERVER_PORT' => '443'],
    (string) ($input['body'] ?? ''),
);
$request->headers->replace($reqHeaders);
$request->headers->set('host', 'shop.inverno.test');
$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);
$headers = [];
foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
    $headers[$name] = implode(', ', $values);
}
if ($response instanceof BinaryFileResponse) {
    $body = (string) file_get_contents($response->getFile()->getPathname());
} else {
    ob_start();
    $response->sendContent();
    $body = (string) ob_get_clean();
}
echo json_encode(['status' => $response->getStatusCode(), 'body' => base64_encode($body), 'headers' => $headers], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
