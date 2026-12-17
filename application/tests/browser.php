<?php

// CLI-only bridge for an isolated browser test. No listener or bypass in the application.
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}
// The suite leaves a lookup generation active under the synthetic test keys.
if (getenv('LOOKUP_KEYS') === false) {
    putenv('LOOKUP_KEYS='.(require __DIR__.'/lookupKeys.php'));
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (isset($input['fixture'])) {
    $app->make(ConsoleKernel::class)->bootstrap();
    if (DB::connection()->getDatabaseName() !== 'inverno_testing' || config('database.connections.mariadb.host') !== 'sql') {
        exit(2);
    }
    foreach (['passkeys', 'sessions', 'users', 'cache'] as $table) {
        DB::table($table)->delete();
    }
    echo 'true';
    exit;
}
$request = Request::create($input['url'], $input['method'], [], $input['cookies'], [], [], $input['body']);
$request->headers->replace($input['headers']);
$request->headers->set('host', 'studio.inverno.test');
$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);
$headers = [];
foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
    $headers[$name] = implode(', ', $values);
}
foreach ($response->headers->getCookies() as $cookie) {
    if ($cookie->getName() === '__Host-inverno-studio') {
        $headers['Set-Cookie'] = (string) $cookie;
    }
}
ob_start();
$response->sendContent();
$body = (string) ob_get_clean();
echo json_encode(['status' => $response->getStatusCode(), 'body' => base64_encode($body), 'headers' => $headers], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
