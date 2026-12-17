<?php

namespace Tests;

use App\Logging\SafeLog;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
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

    // P5B B2: the same filtering through the configured channel, as the application logs. Only the
    // stream is redirected. A channel that cannot be built falls back to Laravel's emergency logger,
    // which writes the full message, context and trace to storage/logs/laravel.log.
    public function test_the_configured_channel_applies_the_filter_and_never_falls_back(): void
    {
        $stream = tempnam(sys_get_temp_dir(), 'safelog');
        $emergency = storage_path('logs/laravel.log');
        $size = function () use ($emergency): int|false|null {
            clearstatcache(true, $emergency);

            return is_file($emergency) ? filesize($emergency) : null;
        };
        $before = $size();
        config(['logging.channels.safe.with.stream' => $stream]);
        Log::forgetChannel('safe');
        try {
            Log::error('private customer text', ['phone' => '01700000000', 'exception' => new \RuntimeException('private')]);
            Log::warning('ops.backup.failed', ['path' => '/private']);
            Log::info('also private');
        } finally {
            Log::forgetChannel('safe');
        }
        $written = (string) file_get_contents($stream);
        unlink($stream);
        self::assertSame($before, $size(), 'The emergency logger was used.');
        self::assertStringContainsString(\RuntimeException::class, $written);
        self::assertStringContainsString('ops.backup.failed', $written);
        self::assertStringContainsString('application.event', $written);
        foreach (['private', '01700000000', 'phone', 'path'] as $leak) {
            self::assertStringNotContainsString($leak, $written);
        }
    }
}
