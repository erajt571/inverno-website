<?php

// Explicit CLI fixture only, after tests/edition.php in the same isolated database.
//   php tests/film.php <original>  publishes the opening with the prepared Edition II Bolero cuts
//                                  and a synthetic rights approval (re-approves after a withdrawal);
//                                  prints exactly "published <film sha256> edition <n>";
//   php tests/film.php --withdraw  records a withdrawal only; the published edition is untouched,
//                                  so public playback must stop on the live decision alone;
//                                  prints exactly "withdrawn <film sha256> edition <n>";
//   php tests/film.php --republish tries to republish the live content and must be refused (422);
//                                  prints exactly "republish refused 422 edition <n>".
// Prepared derivatives stand in for the FFmpeg worker, which this fixture does not qualify.
// Never a production seeder: real film permission is a separate gate. Any exception, from
// bootstrap and the database connection onward, exits 1: Laravel's console handler would
// otherwise report it and exit 0, and it is installed before a handler of ours could be.
use App\Catalogue\Film;
use App\Catalogue\MediaStore;
use App\Catalogue\Site;
use App\Integrity\Operation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing' || ! isset($argv[1])) {
    exit(2);
}
require __DIR__.'/../vendor/autoload.php';
$failed = function (Throwable $e): never {
    fwrite(STDERR, $e::class.' '.($e instanceof HttpExceptionInterface ? $e->getStatusCode().' ' : '').$e->getMessage().PHP_EOL);
    exit(1);
};
try {
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    set_exception_handler($failed);
    if (config('database.connections.mariadb.host') !== 'sql' || DB::connection()->getDatabaseName() !== 'inverno_testing') {
        exit(2);
    }
    DB::connection()->getPdo();
    $published = fn () => (int) DB::table('site_state')->where('id', 1)->value('published');
    $epoch = (int) DB::table('users')->where('id', 1)->value('epoch');
    $op = fn (string $action, string $request, Closure $write) => (new Operation)->run('owner:1', 'catalogue.'.$action, random_bytes(32), $request, $write);
    $publish = function (array $content) use ($op, $epoch): void {
        $version = (int) DB::table('site_state')->where('id', 1)->value('draft');
        $op('site', 'save', fn ($id) => json_encode(Site::change(['action' => 'save', 'version' => $version, 'content' => $content], $id, $epoch)));
        $review = json_decode($op('site', 'review', fn ($id) => json_encode(Site::change(['action' => 'review', 'version' => $version + 1], $id, $epoch))), true);
        $op('site', 'publish', fn ($id) => json_encode(Site::change(['action' => 'publish', 'version' => $version + 1, 'approved' => true, 'proof' => $review['proof']], $id, $epoch)));
    };
    if (in_array($argv[1], ['--withdraw', '--republish'], true)) {
        $film = Site::read()['opening']['film'] ?? exit(3);
        $edition = $published();
        if ($argv[1] === '--withdraw') {
            $op('rights', $film.':withdraw', function ($id) use ($film, $epoch) {
                Film::decide($film, (int) Film::decision($film)->id, false, $id, $epoch);

                return $film;
            });
            Film::decision($film)->approved && exit(4);
            $published() === $edition || exit(5);
            echo 'withdrawn '.$film.' edition '.$edition.PHP_EOL;
            exit(0);
        }
        try {
            $publish(Site::read());
        } catch (HttpExceptionInterface $e) {
            $published() === $edition || exit(5);
            echo 'republish refused '.$e->getStatusCode().' edition '.$edition.PHP_EOL;
            exit($e->getStatusCode() === 422 ? 0 : 1);
        }
        echo 'republish accepted'.PHP_EOL;
        exit(1);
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
    if (! (Film::decision($film)->approved ?? false)) {
        $op('rights', $film.':approve', function ($id) use ($film, $epoch) {
            Film::decide($film, (int) (Film::decision($film)->id ?? 0), true, $id, $epoch);

            return $film;
        });
    }
    $asset = fn (int $ref) => DB::table('media')->where('provenance', 'like', 'edition-ii:'.$ref.' %')->value('id') ?? exit(4);
    $products = DB::table('products')->whereIn('slug', DB::table('products')->pluck('slug')->filter(fn ($s) => preg_match('/^(co-ords|bolero-set)-/', $s)))->orderBy('id')->pluck('id')->all();
    $content = Site::read();
    $content['opening'] = ['enabled' => true, 'title' => 'Line of sight', 'caption' => 'Inverno / A knitwear study', 'photo' => $asset(320),
        'alt' => 'Co-ords in olive', 'focus' => 'center', 'products' => array_map('intval', $products), 'film' => $film, 'poster' => $asset(323),
        'description' => 'Bolero set in the studio, in motion'];
    $publish($content);
    (Site::read((int) $published())['opening']['film'] ?? null) === $film || exit(6);
    echo 'published '.$film.' edition '.$published().PHP_EOL;
} catch (Throwable $e) {
    $failed($e);
}
