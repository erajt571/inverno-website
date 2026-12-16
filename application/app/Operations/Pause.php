<?php

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Support\Facades\DB;

// A restored copy is paused until an operator verifies it and runs ops:resume.
// A missing state row is treated as paused: it only happens in an incomplete restore.
final class Pause
{
    public static function active(): bool
    {
        // A locking read: a plain read here would fix the REPEATABLE READ snapshot of the
        // caller's transaction before its row locks, and later reads would miss committed rivals.
        return DB::table('ops_state')->where('id', 1)->sharedLock()->value('paused') !== 0;
    }
}
