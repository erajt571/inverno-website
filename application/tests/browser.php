<?php

// CLI-only bridge for an isolated browser test. No listener or bypass in the application.
use App\Identity\OwnerAccess;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(2);
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (isset($input['fixture'])) {
    $app->make(ConsoleKernel::class)->bootstrap();
    if (DB::connection()->getDatabaseName() !== 'inverno_testing' || config('database.connections.mariadb.host') !== 'sql') {
        exit(2);
    }
    $owner = new User;
    $owner->setAttribute('id', 1);
    if ($input['fixture'] === 'options') {
        foreach (['passkeys', 'sessions', 'users', 'cache'] as $table) {
            DB::table($table)->delete();
        }
        $options = (new GenerateRegistrationOptions)($owner);
        echo json_encode(WebAuthn::toBrowserArray($options), JSON_THROW_ON_ERROR);
    } else {
        (new OwnerAccess)->bootstrap($owner,
            WebAuthn::fromJson(json_encode($input['credential'], JSON_THROW_ON_ERROR), PublicKeyCredential::class),
            WebAuthn::fromJson(json_encode($input['options'], JSON_THROW_ON_ERROR), PublicKeyCredentialCreationOptions::class));
        echo 'true';
    }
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
echo json_encode(['status' => $response->getStatusCode(), 'body' => $response->getContent(), 'headers' => $headers], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
