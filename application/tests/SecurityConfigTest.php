<?php

namespace Tests;

use App\Providers\AppServiceProvider;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

final class SecurityConfigTest extends StudioTestCase
{
    public function test_effective_store_and_unsupported_environment(): void
    {
        self::assertInstanceOf(DatabaseStore::class, Cache::store()->getStore());
        self::assertTrue(Session::shouldBlock());
        self::assertSame('database', Session::blockDriver());
        self::assertSame('database', config('cache.limiter'));

        $command = new Process([PHP_BINARY, 'artisan', 'list', '--no-ansi'], base_path(), ['CACHE_STORE' => 'array']);
        self::assertNotSame(0, $command->run());
        self::assertStringContainsString('Studio requires the shared database', $command->getOutput().$command->getErrorOutput());
    }

    /** @return iterable<string,array{string,string|bool}> */
    public static function unsafeSettings(): iterable
    {
        yield 'session lock' => ['session.block_store', 'array'];
        yield 'session blocking' => ['session.block', false];
        yield 'cache driver' => ['cache.stores.database.driver', 'file'];
        yield 'limiter' => ['cache.limiter', 'array'];
        yield 'lock connection' => ['cache.stores.database.lock_connection', 'other'];
    }

    #[DataProvider('unsafeSettings')]
    public function test_unsafe_configuration_fails_closed(string $name, string|bool $value): void
    {
        config([$name => $value]);
        $this->expectException(LogicException::class);
        (new AppServiceProvider(app()))->boot();
    }

    public function test_cookieless_limit_is_shared_before_session_allocation(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->cookie = '';
            $this->visit('/sign-in')->assertOk();
        }
        self::assertSame(20, DB::table('sessions')->count());
        $other = new HttpWorker('/sign-in', '', '', null);
        self::assertSame(429, $other->result()['status']);
        $this->cookie = '';
        for ($i = 0; $i < 5; $i++) {
            $response = $this->visit('/sign-in')->assertTooManyRequests()->assertHeader('Retry-After');
            self::assertSame([], $response->headers->getCookies());
        }
        $this->visit('/assertion/options', '{}')->assertStatus(419);
        self::assertSame(20, DB::table('sessions')->count());
        $this->travel(61)->seconds();
        $this->visit('/sign-in')->assertOk();
    }

    public function test_enrolment_limit_is_separate_from_sign_in(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->visit('/enrol')->assertOk();
        }
        $this->visit('/enrol/options', '{}')->assertTooManyRequests();
        $this->visit('/sign-in')->assertOk();
    }
}
