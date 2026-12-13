<?php

declare(strict_types=1);

namespace Tests;

use App\Integrity\Operation;
use App\Integrity\Poisha;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

final class IntegrityTest extends AppTestCase
{
    public function test_exact_signed_arithmetic_rejects_overflow(): void
    {
        self::assertSame(-2001, (new Poisha(128000))->minus(new Poisha(130001))->value);
        self::assertSame(118000, (new Poisha(120000))->plus(new Poisha(8000))->minus(new Poisha(10000))->value);
        $this->expectException(\OverflowException::class);
        (new Poisha(PHP_INT_MAX))->times(2);
    }

    public function test_addition_overflow(): void
    {
        $this->expectException(\OverflowException::class);
        (new Poisha(PHP_INT_MAX))->plus(new Poisha(1));
    }

    public function test_subtraction_overflow(): void
    {
        $this->expectException(\OverflowException::class);
        (new Poisha(PHP_INT_MIN))->minus(new Poisha(1));
    }

    public function test_failed_write_and_outbox_roll_back_together(): void
    {
        $count = DB::table('operations')->count();
        $events = DB::table('outbox')->count();
        try {
            (new Operation)->run('test', 'probe', random_bytes(32), 'input', function (string $id): string {
                DB::table('outbox')->insert(['operation_id' => $id, 'topic' => 'accepted']);
                DB::table('outbox')->insert(['operation_id' => $id, 'topic' => '']);

                return 'unreachable';
            });
            self::fail('Expected CHECK violation');
        } catch (QueryException $e) {
            self::assertSame(4025, $e->errorInfo[1]);
        }
        self::assertSame($count, DB::table('operations')->count());
        self::assertSame($events, DB::table('outbox')->count());
    }

    public function test_concurrent_duplicate_waits_and_replays_only_same_request(): void
    {
        $key = random_bytes(32);
        $worker = new Process([PHP_BINARY, __DIR__.'/worker.php', bin2hex($key)]);
        $op = new Operation;
        $result = $op->run('browser-proof', 'probe', $key, 'same', function (string $id) use ($worker): string {
            DB::table('outbox')->insert(['operation_id' => $id, 'topic' => 'recorded']);
            $worker->start();
            self::assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'ready')));
            // Independent connection must remain blocked until the first transaction commits.
            usleep(150000);
            self::assertTrue($worker->isRunning());

            return 'persisted';
        });
        self::assertSame('persisted', $result);
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        self::assertSame('ready:persisted', $worker->getOutput());
        $other = $op->run('other-proof', 'probe', $key, 'same', fn () => 'independent');
        self::assertSame('independent', $other);
        $this->expectException(DomainException::class);
        $op->run('browser-proof', 'probe', $key, 'changed', fn () => 'wrong');
    }
}
