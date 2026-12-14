<?php

namespace Tests;

use App\Logging\SafeLog;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;

final class BoundaryTest extends AppTestCase
{
    public function test_stateless_blade_and_private_errors(): void
    {
        $page = $this->get('https://shop.inverno.test/health')->assertOk()->assertSee('OK');
        self::assertSame([], $page->headers->getCookies());
        $page->assertDontSee('studio-');
        foreach (['https://studio.inverno.test/health', 'http://shop.inverno.test/health',
            'https://unknown.test/health', 'https://studio.inverno.test/checkout'] as $url) {
            $this->get($url)->assertNotFound()->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertDontSee('Exception');
        }
    }

    public function test_logs_drop_messages_context_and_extra(): void
    {
        $safe = (new SafeLog)(new LogRecord(new DateTimeImmutable, 'app', Level::Error,
            'private', ['exception' => new \RuntimeException('private')], ['url' => 'private']));
        self::assertSame(\RuntimeException::class, $safe->message);
        self::assertSame([], $safe->extra);
        self::assertSame([], $safe->context);
    }
}
