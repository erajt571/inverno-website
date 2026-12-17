<?php

declare(strict_types=1);

namespace App\Operations;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Expired transient rows only. Each bounded DELETE re-evaluates its predicate on
// the rows it locks, so a concurrent renewal or login is never removed. Order,
// money, stock, media, operation, outbox, link and security history are not touched.
final class Transient
{
    public const ANONYMOUS_SECONDS = 3600;

    public const OWNER_IDLE_SECONDS = 14 * 86400;

    /** @return array<string,int> */
    public static function prune(bool $apply, int $batch, int $batches): array
    {
        $now = now()->timestamp;
        $rules = [
            'expired cache entries' => ['cache', 'expiration', fn (Builder $q) => $q->where('expiration', '<=', $now)],
            'expired locks' => ['cache_locks', 'expiration', fn (Builder $q) => $q->where('expiration', '<=', $now)],
            'abandoned sign-in sessions' => ['sessions', 'last_activity',
                fn (Builder $q) => $q->whereNull('user_id')->where('last_activity', '<=', $now - self::ANONYMOUS_SECONDS)],
            // OwnerOnly already refuses these: the session saw no request in 14 days.
            'idle owner sessions' => ['sessions', 'last_activity',
                fn (Builder $q) => $q->whereNotNull('user_id')->where('last_activity', '<=', $now - self::OWNER_IDLE_SECONDS)],
            'old refused-access counts' => ['security_tallies', 'hour',
                fn (Builder $q) => $q->whereRaw('hour < UTC_TIMESTAMP() - INTERVAL '.SecurityTally::RETENTION_DAYS.' DAY')],
        ];
        $result = [];
        foreach ($rules as $name => [$table, $order, $where]) {
            $result[$name] = $apply ? self::delete($table, $order, $where, $batch, $batches) : $where(DB::table($table))->count();
        }

        return $result;
    }

    /** @param Closure(Builder):Builder $where */
    private static function delete(string $table, string $order, Closure $where, int $batch, int $batches): int
    {
        $total = 0;
        for ($i = 0; $i < $batches; $i++) {
            $count = DB::transaction(fn () => $where(DB::table($table))->orderBy($order)->limit($batch)->delete(), 3);
            $total += $count;
            if ($count < $batch) {
                break;
            }
        }

        return $total;
    }
}
