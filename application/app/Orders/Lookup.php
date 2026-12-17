<?php

declare(strict_types=1);

namespace App\Orders;

use App\Integrity\Keys;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

// Versioned search and duplicate projections. Writers hold a shared lock on the
// lookup_state row, so creating or activating a generation waits for every open
// order write and no later write can miss it. A missing or wrong key fails closed.
final class Lookup
{
    public const CHECK = 'inverno-lookup-check-v1';

    /** Readers only. Order writes use writing().
     * @return array{version:int,key:string}|null */
    public static function active(): ?array
    {
        $row = DB::table('lookup_generations')->where('state', 'active')->first(['version', 'key_check']);

        return $row === null ? null : ['version' => (int) $row->version, 'key' => self::key((int) $row->version, $row->key_check)];
    }

    /**
     * The generations an order write maintains, and the active one, from one locking read
     * of lookup_state. A plain read could return the writer's older REPEATABLE READ view
     * and miss a generation created or activated just before this lock. Call inside the write.
     *
     * @return array{writable:list<array{version:int,key:string}>, active:array{version:int,key:string}|null}
     */
    public static function writing(): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $state = DB::table('lookup_state')->where('id', 1)->sharedLock()->sole();
        // Migration 000031 and every create or activate write a list, empty only before the first
        // generation. Anything else is damage: stop, never fall back to the legacy index.
        // A JSON array only: decoded without assoc first, so an empty object is not an empty list.
        $rows = is_string($state->generations) && is_array(json_decode($state->generations)) ? json_decode($state->generations, true) : null;
        abort_unless(is_array($rows) && array_is_list($rows), 503, 'Search is paused');
        $writable = [];
        $active = null;
        $last = 0;
        $states = [];
        foreach ($rows as $row) {
            abort_unless(is_array($row) && is_int($row['version'] ?? null) && $row['version'] > $last && is_string($row['key_check'] ?? null)
                && in_array($row['state'] ?? null, ['building', 'active'], true) && ! isset($states[$row['state']]), 503, 'Search is paused');
            $states[$row['state']] = $last = $row['version'];
            $generation = ['version' => $row['version'], 'key' => self::key($row['version'], $row['key_check'])];
            $writable[] = $generation;
            if ($row['state'] === 'active') {
                $active = $generation;
            }
        }

        return compact('writable', 'active');
    }

    /** @return list<array{version:int,key:string}> */
    public static function writable(): array
    {
        return self::writing()['writable'];
    }

    public static function key(int $version, string $check): string
    {
        $key = Keys::lookup()[$version] ?? null;
        abort_unless($key !== null && hash_equals($check, self::check($key)), 503, 'Search is paused');

        return $key;
    }

    public static function check(#[SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', self::CHECK, $key);
    }

    public static function phone(#[SensitiveParameter] string $key, string $phone): string
    {
        return hash_hmac('sha256', "phone\0".$phone, $key);
    }

    // Same normalization as the legacy index: whole name and each word.
    /** @return list<string> */
    public static function names(#[SensitiveParameter] string $key, string $name): array
    {
        return array_values(array_unique(array_map(fn ($part) => self::name($key, $part), [$name, ...explode(' ', $name)])));
    }

    public static function name(#[SensitiveParameter] string $key, string $term): string
    {
        return hash_hmac('sha256', "name\0".mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $term))), $key);
    }

    /** @param list<array<string,mixed>> $lines */
    public static function duplicate(#[SensitiveParameter] string $key, string $phone, array $lines): string
    {
        return hash_hmac('sha256', "pending\0".self::phone($key, $phone).json_encode(Snapshot::quantities($lines), JSON_THROW_ON_ERROR), $key);
    }

    /**
     * Project one revision, and the order's current basket, into every maintained generation.
     *
     * @param  array{version:int,key:string}  $generation
     * @param  array<string,string>  $contact
     * @param  list<array<string,mixed>>  $lines
     */
    public static function project(array $generation, int $revision, ?int $order, #[SensitiveParameter] array $contact, array $lines): void
    {
        $rows = [['generation' => $generation['version'], 'purpose' => 'phone', 'digest' => self::phone($generation['key'], $contact['phone']), 'revision_id' => $revision]];
        foreach (self::names($generation['key'], $contact['name']) as $digest) {
            $rows[] = ['generation' => $generation['version'], 'purpose' => 'name', 'digest' => $digest, 'revision_id' => $revision];
        }
        DB::table('lookup_digests')->insertOrIgnore($rows);
        if ($order !== null) {
            DB::table('order_duplicates')->upsert(['generation' => $generation['version'], 'order_id' => $order,
                'digest' => self::duplicate($generation['key'], $contact['phone'], $lines)], ['generation', 'order_id'], ['digest']);
        }
    }
}
