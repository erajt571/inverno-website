<?php

// Explicit CLI fixture only, after tests/edition.php in the same isolated database.
// Publishes the opening with the prepared Edition II Bolero cuts and a synthetic rights
// decision so the browser can exercise film presentation. --withdraw records a withdrawal
// and republishes. Never a production seeder: real film permission is a separate gate.
use App\Catalogue\Film;
use App\Catalogue\MediaStore;
use App\Catalogue\Site;
use App\Integrity\Operation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || ! isset($argv[1])) {
    exit(2);
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.connections.mariadb.host') !== 'sql' || DB::connection()->getDatabaseName() !== 'inverno_testing') {
    exit(2);
}
$epoch = (int) DB::table('users')->where('id', 1)->value('epoch');
$op = fn (string $action, string $request, Closure $write) => (new Operation)->run('owner:1', 'catalogue.'.$action, random_bytes(32), $request, $write);
$publish = function (array $content) use ($op, $epoch): void {
    $version = (int) DB::table('site_state')->where('id', 1)->value('draft');
    $op('site', 'save', fn ($id) => json_encode(Site::change(['action' => 'save', 'version' => $version, 'content' => $content], $id, $epoch)));
    $review = json_decode($op('site', 'review', fn ($id) => json_encode(Site::change(['action' => 'review', 'version' => $version + 1], $id, $epoch))), true);
    $op('site', 'publish', fn ($id) => json_encode(Site::change(['action' => 'publish', 'version' => $version + 1, 'approved' => true, 'proof' => $review['proof']], $id, $epoch)));
};
if ($argv[1] === '--withdraw') {
    $film = Site::read()['opening']['film'] ?? exit(3);
    $op('rights', $film.':withdraw', function ($id) use ($film, $epoch) {
        Film::decide($film, (int) Film::decision($film)->id, false, $id, $epoch);

        return $film;
    });
    $content = Site::read();
    $publish($content);
    echo 'withdrawn '.$film.PHP_EOL;
    exit(0);
}
// $argv[1]: the private original film, kept outside the application.
$original = file_get_contents($argv[1]);
Film::inspect($original, 'video/quicktime');
$manifest = json_decode(file_get_contents(storage_path('app/edition/manifest.json')), true, flags: JSON_THROW_ON_ERROR)['assets'];
[$film, $files] = MediaStore::exclusive(function () use ($original, $manifest) {
    foreach (Film::WIDTHS as $width) {
        $bytes = file_get_contents(storage_path('app/edition/'.$manifest[$width]));
        $files[$width] = ['digest' => MediaStore::put($bytes), 'length' => strlen($bytes)];
    }

    return [MediaStore::put($original), $files];
});
// Stands in for the qualified worker: the prepared cuts become the ready derivatives.
$op('film', $film, function ($id) use ($film, $original, $files, $epoch) {
    Film::enqueue($film, strlen($original), $id, $epoch);
    DB::table('studio_films')->where('id', $film)->where('status', 'queued')->update(['status' => 'ready', 'files' => json_encode($files, JSON_THROW_ON_ERROR)]);

    return $film;
});
$op('rights', $film.':approve', function ($id) use ($film, $epoch) {
    Film::decide($film, (int) (Film::decision($film)->id ?? 0), true, $id, $epoch);

    return $film;
});
$asset = fn (int $ref) => DB::table('media')->where('provenance', 'like', 'edition-ii:'.$ref.' %')->value('id') ?? exit(4);
$products = DB::table('products')->whereIn('slug', DB::table('products')->pluck('slug')->filter(fn ($s) => preg_match('/^(co-ords|bolero-set)-/', $s)))->orderBy('id')->pluck('id')->all();
$content = Site::read();
$content['opening'] = ['enabled' => true, 'title' => 'Line of sight', 'caption' => 'Inverno / A knitwear study', 'photo' => $asset(320),
    'alt' => 'Co-ords in olive', 'focus' => 'center', 'products' => array_map('intval', $products), 'film' => $film, 'poster' => $asset(323),
    'description' => 'Bolero set in the studio, in motion'];
$publish($content);
echo 'published '.$film.PHP_EOL;
