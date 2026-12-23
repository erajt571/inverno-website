<?php

namespace Tests;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

abstract class AppTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue(app()->environment('testing'));
        self::assertSame('sql', config('database.connections.mysql.host'));
        self::assertSame('inverno_testing', DB::connection()->getDatabaseName());
    }

    // MySQL has no @@in_transaction. Changing the next transaction's isolation is refused (1568) inside one.
    protected static function assertNoTransaction(string $message): void
    {
        try {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::select('SELECT 1');
        } catch (QueryException $e) {
            self::fail($message.' '.$e->getMessage());
        }
    }
}
