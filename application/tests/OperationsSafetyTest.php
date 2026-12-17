<?php

declare(strict_types=1);

namespace Tests;

use App\Http\Proxies;
use App\Logging\SafeLog;
use App\Operations\Heartbeat;
use App\Operations\SecurityTally;
use App\Operations\Status;
use App\Providers\AppServiceProvider;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

// P5A checkpoint A1: abuse resistance, trusted proxies, bounded transient cleanup,
// privacy-minimized diagnostics, truthful health and outbox lifecycle.
// Own PHPUnit run after the main group, which already sits near the pinned 128M limit.
#[Group('p5-operations')]
final class OperationsSafetyTest extends OwnerTestCase
{
    private const SHOP = 'https://shop.inverno.test';

    protected function tearDown(): void
    {
        unset($_SERVER['LARAVEL_CLOUD'], $_ENV['LARAVEL_CLOUD']);
        parent::tearDown();
    }

    /** @param array<string,string> $server
     * @param array<string,string> $cookies
     * @return TestResponse<Response> */
    private function guest(string $method, string $path, string $remote, array $server = [], array $cookies = [], ?string $body = null): TestResponse
    {
        return $this->call($method, self::SHOP.$path, [], $cookies, [], $server + [
            'REMOTE_ADDR' => $remote, 'HTTP_ORIGIN' => self::SHOP, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    private static function ownerTitle(): ?string
    {
        return Status::owner()['title'] ?? null;
    }

    private static function limited(string $ip): bool
    {
        return DB::table('cache')->where('key', 'inverno:guest:ip:'.hash('sha256', $ip))->exists();
    }

    /** @return iterable<string,array{array<mixed>}> */
    public static function unsafeProxies(): iterable
    {
        yield 'trust all' => [['*']];
        yield 'trust all hops' => [['**']];
        yield 'caller' => [['REMOTE_ADDR']];
        yield 'every IPv4' => [['0.0.0.0/0']];
        yield 'every IPv6' => [['::/0']];
        yield 'too broad' => [['10.0.0.0/7']];
        yield 'hostname' => [['proxy.example']];
        yield 'malformed range' => [['192.0.2.1/33']];
        yield 'not a list' => [['a' => '192.0.2.1']];
    }

    /** @param array<mixed> $proxies */
    #[DataProvider('unsafeProxies')]
    public function test_unsafe_proxy_configuration_fails_closed(array $proxies): void
    {
        config(['operations.trusted_proxies' => $proxies]);
        $this->expectException(LogicException::class);
        (new AppServiceProvider(app()))->boot();
    }

    public function test_forwarded_headers_are_ignored_without_an_exact_trusted_proxy(): void
    {
        // A managed-host marker would make the framework trust every caller. It must not.
        $_SERVER['LARAVEL_CLOUD'] = $_ENV['LARAVEL_CLOUD'] = '1';
        $spoof = ['HTTP_X_FORWARDED_FOR' => '203.0.113.50', 'HTTP_X_FORWARDED_PROTO' => 'http', 'HTTP_X_FORWARDED_HOST' => 'studio.inverno.test'];
        $this->guest('GET', '/bag', '198.51.100.20', $spoof)->assertOk();
        self::assertTrue(self::limited('198.51.100.20'));
        self::assertFalse(self::limited('203.0.113.50'));
        self::assertSame([], Proxies::allowlist());
    }

    public function test_exact_trusted_proxy_resolves_the_client_but_never_host_or_prefix(): void
    {
        config(['operations.trusted_proxies' => ['198.51.100.7', '2001:db8::/48']]);
        $proxy = fn (string $chain, array $extra = []) => ['HTTP_X_FORWARDED_FOR' => $chain, 'HTTP_X_FORWARDED_PROTO' => 'https'] + $extra;
        $this->guest('GET', '/bag', '198.51.100.7', $proxy('203.0.113.9'))->assertOk();
        self::assertTrue(self::limited('203.0.113.9'));
        self::assertFalse(self::limited('198.51.100.7'));
        // A client cannot choose its address by prepending one: the rightmost untrusted hop wins.
        $this->guest('GET', '/bag', '198.51.100.7', $proxy('192.0.2.200, 203.0.113.10'))->assertOk();
        self::assertTrue(self::limited('203.0.113.10'));
        self::assertFalse(self::limited('192.0.2.200'));
        $this->guest('GET', '/bag', '2001:db8::5', $proxy('203.0.113.11'))->assertOk();
        self::assertTrue(self::limited('203.0.113.11'));
        // An untrusted caller is limited by its own address, whatever it claims.
        $this->guest('GET', '/bag', '198.51.100.8', $proxy('203.0.113.12'))->assertOk();
        self::assertTrue(self::limited('198.51.100.8'));
        self::assertFalse(self::limited('203.0.113.12'));
        // Host, port and prefix stay with the real request, so the Studio cannot be reached through the shop.
        $this->guest('GET', '/bag', '198.51.100.7', $proxy('203.0.113.13', ['HTTP_X_FORWARDED_HOST' => 'studio.inverno.test',
            'HTTP_X_FORWARDED_PORT' => '8443', 'HTTP_X_FORWARDED_PREFIX' => '/studio']))->assertOk();
        $this->call('GET', 'https://evil.test/bag', [], [], [], ['REMOTE_ADDR' => '198.51.100.7'] + $proxy('203.0.113.14', [
            'HTTP_X_FORWARDED_HOST' => 'shop.inverno.test']))->assertNotFound();
        // A trusted proxy that reports plain HTTP is refused like a direct HTTP request.
        $this->guest('GET', '/bag', '198.51.100.7', ['HTTP_X_FORWARDED_FOR' => '203.0.113.15', 'HTTP_X_FORWARDED_PROTO' => 'http'])->assertNotFound();
        // The Studio pre-session limit uses the same resolved client address.
        $this->call('GET', 'https://studio.inverno.test/sign-in', [], [], [], ['REMOTE_ADDR' => '198.51.100.7'] + $proxy('203.0.113.16'))->assertOk();
        self::assertTrue(DB::table('cache')->where('key', 'inverno:sign-in:'.hash('sha256', '203.0.113.16'))->exists());
    }

    public function test_shared_address_visitors_succeed_and_cookieless_rejections_stay_bounded(): void
    {
        DB::table('security_tallies')->delete();
        // Thirty honest visitors behind one carrier address, each with its own private proof.
        for ($i = 0; $i < 30; $i++) {
            $page = $this->guest('GET', '/checkout', '100.64.0.1');
            $page->assertOk();
            $cookies = [];
            foreach ($page->headers->getCookies() as $cookie) {
                $cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
            preg_match('/name="csrf-token" content="([^"]+)"/', (string) $page->getContent(), $m);
            $this->guest('POST', '/checkout/check', '100.64.0.1', ['HTTP_X_CSRF_TOKEN' => $m[1]], $cookies, '{}')
                ->assertStatus(503)->assertJsonPath('paused', true);
        }
        $sessions = DB::table('sessions')->count();
        $cache = DB::table('cache')->count();
        // A cookieless flood from one address is refused and adds no row after the address counter.
        for ($i = 0; $i < 130; $i++) {
            $this->guest('POST', '/checkout', '192.0.2.77', body: '{}')->assertStatus($i < 120 ? 419 : 429);
        }
        self::assertSame($cache + 2, DB::table('cache')->count());
        self::assertSame($sessions, DB::table('sessions')->count());
        self::assertSame(1, SecurityTally::lastDay()['guest-throttled']);
        // Rotating addresses only add expiring counters, which cleanup removes after the window.
        for ($i = 1; $i <= 40; $i++) {
            $this->guest('POST', '/checkout', '192.0.2.'.(100 + $i), body: '{}')->assertStatus(419);
        }
        self::assertSame($cache + 82, DB::table('cache')->count());
        $this->travel(61)->seconds();
        Artisan::call('ops:prune');
        self::assertStringContainsString('Dry run', Artisan::output());
        self::assertSame($cache + 82, DB::table('cache')->count());
        Artisan::call('ops:prune', ['--apply' => true]);
        self::assertSame(0, DB::table('cache')->where('expiration', '<=', now()->timestamp)->count());
        self::assertLessThanOrEqual($cache, DB::table('cache')->count());
    }

    public function test_cleanup_removes_only_expired_transient_rows_in_bounded_batches(): void
    {
        $this->loginWith($this->device);
        $history = fn () => array_map(fn ($t) => DB::table($t)->count(), ['operations', 'outbox', 'orders', 'order_revisions',
            'financial_events', 'stock_events', 'link_events', 'security_events', 'guest_credentials', 'passkeys', 'media']);
        Artisan::call('ops:prune', ['--apply' => true]);
        $before = $history();
        $now = now()->timestamp;
        DB::table('sessions')->insert([
            ['id' => str_repeat('a', 40), 'user_id' => null, 'payload' => 'x', 'last_activity' => $now - 3601],
            ['id' => str_repeat('b', 40), 'user_id' => null, 'payload' => 'x', 'last_activity' => $now - 600],
            ['id' => str_repeat('c', 40), 'user_id' => 1, 'payload' => 'x', 'last_activity' => $now - 14 * 86400 - 1],
        ]);
        DB::table('security_tallies')->insert(['hour' => now()->subDays(91)->startOfHour(), 'event' => 'sign-in-failed', 'count' => 3]);
        foreach (range(1, 25) as $i) {
            DB::table('cache')->insert(['key' => "inverno:fixture:$i", 'value' => 's:1:"x";', 'expiration' => $now - $i]);
        }
        DB::table('cache')->insert(['key' => 'inverno:fixture:live', 'value' => 's:1:"x";', 'expiration' => $now + 600]);
        DB::table('cache_locks')->insert(['key' => 'inverno:fixture-lock', 'owner' => 'x', 'expiration' => $now - 1]);

        self::assertSame(0, Artisan::call('ops:prune', ['--apply' => true, '--batch' => 10, '--batches' => 2]));
        self::assertStringContainsString('expired cache entries: 20 removed', Artisan::output());
        self::assertSame(5, DB::table('cache')->where('key', 'like', 'inverno:fixture:%')->where('expiration', '<', $now)->count());
        self::assertSame(2, Artisan::call('ops:prune', ['--apply' => true, '--batch' => 0]));
        Artisan::call('ops:prune', ['--apply' => true]);
        self::assertSame(0, DB::table('cache')->where('key', 'like', 'inverno:fixture:%')->where('expiration', '<', $now)->count());
        self::assertTrue(DB::table('cache')->where('key', 'inverno:fixture:live')->exists());
        self::assertFalse(DB::table('cache_locks')->where('key', 'inverno:fixture-lock')->exists());
        self::assertSame([str_repeat('b', 40)], DB::table('sessions')->whereNull('user_id')->where('id', 'like', 'b%')->pluck('id')->all());
        self::assertFalse(DB::table('sessions')->whereIn('id', [str_repeat('a', 40), str_repeat('c', 40)])->exists());
        self::assertSame(0, DB::table('security_tallies')->where('hour', '<', now()->subDays(90))->count());
        self::assertSame($before, $history());
        // The signed-in owner keeps working, and the run left a truthful heartbeat.
        $this->visit('/session')->assertOk();
        $beat = DB::table('ops_heartbeats')->where('name', 'prune')->sole();
        self::assertNotNull($beat->ok_at);
        self::assertNull($beat->code);
    }

    public function test_cleanup_rechecks_expiry_under_a_concurrent_renewal(): void
    {
        $now = now()->timestamp;
        DB::table('cache')->insert([
            ['key' => 'inverno:race:renewed', 'value' => 'i:1;', 'expiration' => $now - 5],
            ['key' => 'inverno:race:expired', 'value' => 'i:1;', 'expiration' => $now - 5],
        ]);
        DB::beginTransaction();
        try {
            DB::table('cache')->where('key', 'inverno:race:renewed')->update(['expiration' => $now + 600]);
            $prune = new Process([PHP_BINARY, 'artisan', 'ops:prune', '--apply'], base_path());
            $prune->start();
            $waited = 0;
            while (! DB::table('information_schema.PROCESSLIST')->where('INFO', 'like', 'delete from `cache`%')->where('TIME_MS', '>=', 500)->exists()) {
                self::assertTrue($prune->isRunning() && $waited++ < 400, 'Cleanup never waited for the renewal lock.');
                usleep(25000);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        self::assertSame(0, $prune->wait(), $prune->getErrorOutput());
        self::assertSame($now + 600, DB::table('cache')->where('key', 'inverno:race:renewed')->value('expiration'));
        self::assertFalse(DB::table('cache')->where('key', 'inverno:race:expired')->exists());
    }

    public function test_outbox_entries_are_append_only_with_a_one_way_processed_mark(): void
    {
        $op = bin2hex(random_bytes(32));
        DB::table('operations')->insert(['id' => $op, 'request_digest' => hash('sha256', $op), 'action' => 'fixture']);
        $id = DB::table('outbox')->insertGetId(['operation_id' => $op, 'topic' => 'order.pending']);
        $refused = function (\Closure $change): void {
            try {
                $change();
                self::fail('Outbox history changed.');
            } catch (QueryException $e) {
                self::assertStringContainsString('Outbox', $e->getMessage());
            }
        };
        $refused(fn () => DB::table('outbox')->where('id', $id)->delete());
        $refused(fn () => DB::table('outbox')->where('id', $id)->update(['topic' => 'order.confirm']));
        $refused(fn () => DB::table('outbox')->where('id', $id)->update(['created_at' => now()->subDay()]));
        DB::table('outbox')->where('id', $id)->update(['processed_at' => now()]);
        $refused(fn () => DB::table('outbox')->where('id', $id)->update(['processed_at' => null]));
        $refused(fn () => DB::table('outbox')->where('id', $id)->update(['processed_at' => now()->addMinute()]));
        try {
            (require database_path('migrations/2026_12_17_000028_operations_safety.php'))->down();
            self::fail();
        } catch (\RuntimeException $e) {
            self::assertSame('Refusing to remove outbox history protection.', $e->getMessage());
        }
    }

    public function test_status_is_truthful_and_private_and_the_owner_line_stays_plain(): void
    {
        DB::table('ops_heartbeats')->delete();
        DB::table('security_tallies')->delete();
        $this->get(self::SHOP.'/health')->assertOk()->assertSee('OK');
        self::assertSame(1, Artisan::call('ops:status', ['--json' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $byName = array_column($report['checks'], null, 'name');
        self::assertSame('attention', $byName['cleanup']['state']);
        self::assertSame('Automatic backups are not enabled', $byName['backup']['detail']);
        self::assertSame('normal', $byName['clock']['state']);
        Artisan::call('ops:prune', ['--apply' => true]);
        self::assertSame('normal', array_column(Status::report()['checks'], null, 'name')['cleanup']['state']);
        Heartbeat::failed('prune', 'error');
        self::assertSame('attention', array_column(Status::report()['checks'], null, 'name')['cleanup']['state']);
        DB::table('ops_heartbeats')->where('name', 'prune')->update(['ok_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 25 HOUR'), 'failed_at' => null]);
        self::assertSame('critical', array_column(Status::report()['checks'], null, 'name')['cleanup']['state']);
        // An application clock that drifts from the database is critical, never silently normal.
        $this->travel(10)->minutes();
        self::assertSame('critical', Status::report()['state']);
        $this->travelBack();
        self::assertNull(Status::owner());
        config(['operations.monitor' => true]);
        self::assertSame('Service needs attention', self::ownerTitle());
        // The line never asserts data integrity that missing or failed evidence cannot prove.
        self::assertStringNotContainsStringIgnoringCase('lost', json_encode(Status::owner(), JSON_THROW_ON_ERROR));
        config(['operations.monitor' => false]);

        // Refused sign-ins are counted per hour without any address or device detail.
        $this->visit('/sign-in')->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->visit('/assertion', $this->device->sign($this->challenge(), 'https://stage.inverno.test'))->assertForbidden();
        }
        self::assertSame(3, SecurityTally::lastDay()['sign-in-failed']);
        for ($i = 0; $i < 25; $i++) {
            $this->cookie = '';
            $this->visit('/sign-in');
        }
        self::assertSame(1, SecurityTally::lastDay()['sign-in-throttled']);
        self::assertSame(['hour', 'event', 'count'], array_keys((array) DB::table('security_tallies')->first()));
        self::assertNull(Status::owner());
        for ($i = 0; $i < 6; $i++) {
            SecurityTally::record('sign-in-failed');
        }
        self::assertSame('Several sign-in attempts were refused', self::ownerTitle());
        $this->travel(61)->seconds();
        $this->cookie = '';
        $this->loginWith($this->device);
        $this->visit('/desk/read', '{"data":{"screen":"home"}}')->assertOk()->assertJsonPath('service.title', 'Several sign-in attempts were refused');

        $text = json_encode(Status::report(), JSON_THROW_ON_ERROR);
        foreach ([config('app.key'), '127.0.0.1', 'studio.inverno.test', 'payload'] as $private) {
            self::assertStringNotContainsString((string) $private, $text);
        }
    }

    public function test_health_reports_an_unavailable_database_without_detail(): void
    {
        $database = config('database.connections.mariadb.database');
        config(['database.connections.mariadb.database' => 'inverno_missing']);
        DB::purge();
        try {
            $this->get(self::SHOP.'/health')->assertStatus(503)->assertSee('Unavailable')->assertDontSee('inverno_missing');
        } finally {
            config(['database.connections.mariadb.database' => $database]);
            DB::purge();
        }
        $this->get(self::SHOP.'/health')->assertOk();
    }

    public function test_logs_keep_only_allowlisted_codes(): void
    {
        $log = fn (string $message, array $context = []) => (new SafeLog)(new LogRecord(new DateTimeImmutable, 'app', Level::Warning, $message, $context, ['ip' => '192.0.2.1']));
        self::assertSame('ops.prune.failed', $log('ops.prune.failed', ['path' => '/private'])->message);
        self::assertSame([], $log('ops.prune.failed', ['path' => '/private'])->context);
        self::assertSame([], $log('ops.prune.failed')->extra);
        self::assertSame('application.event', $log('ops.prune.failed for +8801712345678')->message);
        self::assertSame('application.event', $log('Customer Rahim')->message);
        self::assertSame(\RuntimeException::class, $log('ops.prune.failed', ['exception' => new \RuntimeException('secret')])->message);
    }
}
