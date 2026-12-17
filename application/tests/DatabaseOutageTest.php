<?php

declare(strict_types=1);

namespace Tests;

use App\Operations\FailFastConnector;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

// P6 HO-06 (m-01), portable part. The database is reached over the network and stops answering:
// each request must fail with 500 or 503 within 10 s, and the identical placement after recovery
// must create exactly one order. The unreachable database is a local listener whose accept queue
// is full, so the kernel drops further connection attempts and the client waits, as it does for a
// host that is down. No database is stopped. The real check on isolated staging stays HO-06.
#[Group('p6')]
final class DatabaseOutageTest extends OrderTestCase
{
    private const SHOP = 'https://shop.inverno.test';

    /** @var array<string,string> */
    private array $jar = [];

    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['commerce.key' => 'base64:'.base64_encode($this->copy), 'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']]]);
    }

    /** @return TestResponse<Response> */
    private function shop(string $method, string $path, ?string $bytes = null): TestResponse
    {
        $response = $this->call($method, self::SHOP.$path, [], $this->jar, [], [
            'HTTP_ORIGIN' => self::SHOP, 'HTTP_X_CSRF_TOKEN' => $this->token, 'REMOTE_ADDR' => '192.0.2.61',
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $bytes);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->jar[$cookie->getName()] = (string) $cookie->getValue();
        }
        if (preg_match('/name="csrf-token" content="([^"]+)"/', (string) $response->getContent(), $m)) {
            $this->token = $m[1];
        }

        return $response;
    }

    /** A listening port that never completes another connection while $fill is held.
     * @return array{int, list<resource>} */
    private static function stalled(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 0]]));
        self::assertIsResource($server, $message);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $held = [$server];
        for ($i = 0; $i < 4; $i++) {
            $client = @stream_socket_client("tcp://127.0.0.1:$port", $code, $message, 1, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if (is_resource($client)) {
                $held[] = $client;
            }
        }
        usleep(200_000);

        return [$port, $held];
    }

    public function test_an_unreachable_database_fails_each_request_within_ten_seconds_and_the_identical_retry_places_one_order(): void
    {
        $timeout = config('database.connections.mariadb.options')[PDO::ATTR_TIMEOUT] ?? null;
        self::assertSame(3, $timeout, 'The shipped connect timeout.');
        $this->shop('GET', '/checkout')->assertOk();
        $quote = $this->shop('POST', '/checkout/quote', json_encode(['items' => $this->items, 'district' => 'Sample', 'area' => 'Example'], JSON_THROW_ON_ERROR))->assertOk();
        $body = $this->body($this->orders->quote($this->web, $this->items), ['fingerprint' => $quote->json('fingerprint')]);
        $orders = DB::table('orders')->count();
        $stock = DB::table('stock_events')->count();

        [$port, $held] = self::stalled();
        // Control: the listener really stalls a connection for the whole timeout, rather than refusing it.
        $t0 = microtime(true);
        try {
            new PDO("mysql:host=127.0.0.1;port=$port", 'nobody', 'none', [PDO::ATTR_TIMEOUT => 1]);
            self::fail('Control: the stalled listener accepted a connection.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
            self::assertGreaterThanOrEqual(0.9, microtime(true) - $t0, 'Control: the connection was refused, not stalled.');
        }
        $original = config('database.connections.mariadb');
        $timings = [];
        try {
            config(['database.connections.mariadb.host' => '127.0.0.1', 'database.connections.mariadb.port' => $port]);
            DB::purge();
            foreach ([['GET', '/health', null, [503]], ['GET', '/shop', null, [500, 503]], ['POST', '/checkout', $body, [500, 503]]] as [$method, $path, $bytes, $allowed]) {
                // Each request starts in a fresh PHP-FPM or LSAPI request, with no record of the last one.
                (new \ReflectionProperty(FailFastConnector::class, 'unreachable'))->setValue(null, []);
                $t0 = microtime(true);
                $status = $this->shop($method, $path, $bytes)->getStatusCode();
                $seconds = round(microtime(true) - $t0, 3);
                $timings[] = compact('method', 'path', 'status', 'seconds');
                self::assertContains($status, $allowed, "$method $path");
                // It waited for the timeout, so a fast refusal is not what passed.
                self::assertGreaterThanOrEqual($timeout - 0.1, $seconds, "$method $path did not reach the database.");
                self::assertLessThan(10.0, $seconds, "$method $path took {$seconds} s.");
                // One connect wait per request: Laravel's own retries fail at once after the first.
                self::assertLessThan(2 * $timeout, $seconds, "$method $path waited for more than one connect timeout.");
            }
            // In one longer-lived process, a further connect within the window fails at once, with the same error.
            $t0 = microtime(true);
            try {
                DB::connection()->getPdo();
                self::fail('The unreachable database connected.');
            } catch (\PDOException $e) {
                self::assertStringContainsString('timed out', $e->getMessage());
                self::assertLessThan(0.5, microtime(true) - $t0);
            }
        } finally {
            config(['database.connections.mariadb' => $original]);
            DB::purge();
            foreach ($held as $socket) {
                fclose($socket);
            }
            file_put_contents(storage_path('logs/p6-outage.json'), json_encode(['connect_timeout' => $timeout, 'requests' => $timings], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
        }
        self::assertSame($orders, DB::table('orders')->count(), 'Nothing was placed during the outage.');
        // The identical placement after recovery, then its replay: exactly one order, stock untouched.
        $this->shop('POST', '/checkout', $body)->assertNoContent();
        $this->shop('POST', '/checkout', $body)->assertNoContent();
        self::assertSame($orders + 1, DB::table('orders')->count());
        self::assertSame($stock, DB::table('stock_events')->count());
        $this->get(self::SHOP.'/health')->assertOk();
    }
}
