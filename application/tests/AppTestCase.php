<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

abstract class AppTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue(app()->environment('testing'));
        self::assertSame('sql', config('database.connections.mariadb.host'));
        self::assertSame('inverno_testing', DB::connection()->getDatabaseName());
    }

    protected static function assertNoTransaction(string $message): void
    {
        self::assertSame(0, (int) DB::scalar('SELECT @@in_transaction'), $message);
    }
}
