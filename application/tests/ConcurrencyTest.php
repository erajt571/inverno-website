<?php

namespace Tests;

use App\Identity\OwnerAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class ConcurrencyTest extends OwnerTestCase
{
    protected const ZERO_COUNTER = true;

    public function test_blocked_replay_waits_for_shared_session_lock(): void
    {
        $this->raceAssertion(true);
    }

    public function test_atomic_claim_rejects_concurrent_replay_without_blocking(): void
    {
        $this->raceAssertion(false);
    }

    private function raceAssertion(bool $blocking): void
    {
        $this->visit('/sign-in')->assertOk();
        $body = $this->device->sign($this->challenge());
        $one = new HttpWorker('/assertion', $this->cookie, $this->csrf, $body, 'loaded', $blocking);
        $one->await('loaded');
        self::assertSame($blocking ? 1 : 0, DB::table('cache_locks')
            ->where('key', config('cache.prefix').'session:'.session()->getId())->count());
        $two = new HttpWorker('/assertion', $this->cookie, $this->csrf, $body, $blocking ? 'contender' : 'loaded', $blocking);
        $two->await($blocking ? 'lock-attempt' : 'loaded');
        $two->release();
        $one->release();
        $statuses = [$one->result()['status'], $two->result()['status']];
        sort($statuses);
        self::assertSame([204, $blocking ? 419 : 403], $statuses);
        self::assertSame(1, DB::table('security_events')->where('event', 'assertion-verified')->count());
        self::assertSame(1, DB::table('sessions')->where('user_id', 1)->count());
        self::assertSame(0, json_decode(DB::table('passkeys')->value('credential'), true)['counter']);
    }

    private function startLostKeyLogin(string $barrier): HttpWorker
    {
        $this->loginWith($this->device);
        $options = $this->visit('/backup/options', '{}')->assertOk()->json();
        $this->visit('/backup', (new Authenticator)->register($options))->assertNoContent();
        $this->cookie = '';
        $this->visit('/sign-in')->assertOk();
        $signature = $this->device->sign($this->challenge());

        return new HttpWorker('/assertion', $this->cookie, $this->csrf, $signature, $barrier);
    }

    public function test_login_locks_owner_until_commit_and_late_session_is_unusable(): void
    {
        $worker = $this->startLostKeyLogin('login');
        $worker->await('owner-read');
        $keep = DB::table('passkeys')->max('id');
        $access = new OwnerAccess;
        // Fail immediately on contention. At this point login has not locked a passkey yet.
        DB::statement('SET SESSION innodb_lock_wait_timeout = 0');
        try {
            $access->revokeOthers(1, $keep);
            self::fail('Revocation passed the uncommitted owner read');
        } catch (QueryException $error) {
            self::assertSame(1205, $error->errorInfo[1]);
        } finally {
            DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
        $worker->release();
        $worker->await('verified');
        $access->revokeOthers(1, $keep);
        self::assertSame(0, DB::table('sessions')->where('user_id', 1)->count());
        $worker->release();
        $result = $worker->result();
        self::assertSame(204, $result['status']);
        self::assertSame(1, DB::table('sessions')->where('user_id', 1)->count());
        $this->cookie = $result['cookie'];
        self::assertNotSame('', $this->cookie);
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_revocation_first_rejects_an_in_flight_assertion(): void
    {
        $worker = $this->startLostKeyLogin('loaded');
        $worker->await('loaded');
        (new OwnerAccess)->revokeOthers(1, DB::table('passkeys')->max('id'));
        $worker->release();
        self::assertSame(403, $worker->result()['status']);
        self::assertSame(0, DB::table('sessions')->where('user_id', 1)->count());
    }
}
