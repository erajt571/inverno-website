<?php

namespace Tests;

use App\Models\User;
use Closure;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->make(ConsoleKernel::class)->bootstrap();
if (DB::connection()->getDatabaseName() !== 'inverno_testing' || config('database.connections.mariadb.host') !== 'sql') {
    exit(2);
}

function pauseRequest(string $point): void
{
    echo $point."\n";
    if (fgets(STDIN) !== "continue\n") {
        exit(3);
    }
}

final class SessionLoaded
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->session()->isStarted()) {
            exit(4);
        }
        pauseRequest('loaded');

        return $next($request);
    }
}

$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
// Only in this test process, after production configuration validation.
if (! $input['blocking']) {
    config(['session.block' => false]);
}
if ($input['barrier'] === 'publishing') {
    DB::listen(function (QueryExecuted $event): void {
        if (str_contains($event->sql, 'insert into `operations`')) {
            pauseRequest('operation');
        }
    });
}
if ($input['barrier'] === 'loaded') {
    Route::pushMiddlewareToGroup('web', SessionLoaded::class);
} elseif ($input['barrier'] === 'contender') {
    DB::listen(function (QueryExecuted $event): void {
        static $observed = false;
        foreach ($event->bindings as $value) {
            if (! $observed && is_string($value) && str_starts_with($value, config('cache.prefix').'session:')) {
                $observed = true;
                pauseRequest('lock-attempt');
            }
        }
    });
} elseif ($input['barrier'] === 'login') {
    User::retrieved(function (): void {
        static $first = true;
        if ($first) {
            $first = false;
            pauseRequest('owner-read');
        }
    });
    Event::listen(Login::class, fn () => pauseRequest('verified'));
}

$name = '__Host-inverno-studio';
$origin = 'https://studio.inverno.test';
$request = Request::create($origin.$input['path'], $input['body'] === null ? 'GET' : 'POST', [],
    $input['cookie'] === '' ? [] : [$name => $input['cookie']], [], [
        'HTTP_X_OPERATION' => bin2hex(random_bytes(32)), 'HTTP_ORIGIN' => $origin, 'HTTP_X_CSRF_TOKEN' => $input['csrf'],
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], $input['body']);

$response = $kernel->handle($request);
$cookie = '';
foreach ($response->headers->getCookies() as $item) {
    if ($item->getName() === $name) {
        $cookie = $item->getValue();
    }
}
$kernel->terminate($request, $response);
echo json_encode(['status' => $response->getStatusCode(), 'cookie' => $cookie,
    'body' => $response->getContent()], JSON_THROW_ON_ERROR)."\n";
