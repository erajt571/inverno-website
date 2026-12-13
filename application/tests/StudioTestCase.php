<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

abstract class StudioTestCase extends AppTestCase
{
    protected const ORIGIN = 'https://studio.inverno.test';

    protected string $cookie = '';

    protected string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['sessions', 'cache', 'passkeys', 'users', 'security_events'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('first_owner')->update(['verifier' => null, 'binding' => null, 'expires' => 0]);
    }

    /** @return TestResponse<Response> */
    protected function visit(string $path, ?string $body = null, string $origin = self::ORIGIN): TestResponse
    {
        // Rebuild the application and send only browser-visible state between requests.
        $this->refreshApplication();
        $response = $this->call($body === null ? 'GET' : 'POST', self::ORIGIN.$path, [],
            $this->cookie === '' ? [] : ['__Host-inverno-studio' => $this->cookie], [], [
                'HTTP_ORIGIN' => $origin, 'HTTP_X_CSRF_TOKEN' => $this->csrf,
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], $body);
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === '__Host-inverno-studio') {
                self::assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
                self::assertNull($cookie->getDomain());
                self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
                $this->cookie = (string) $cookie->getValue();
            }
        }
        if (preg_match('/name="csrf-token" content="([^"]+)"/', (string) $response->getContent(), $matches)) {
            $this->csrf = $matches[1];
        }

        return $response;
    }
}
