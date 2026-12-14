<?php

declare(strict_types=1);

namespace App\Orders;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class Snapshot
{
    /**
     * @param  list<array<string,mixed>>  $lines
     * @return array<int,int>
     */
    public static function quantities(array $lines): array
    {
        $basket = [];
        foreach ($lines as $line) {
            $id = $line['sku_id'];
            $basket[$id] = ($basket[$id] ?? 0) + $line['quantity'];
        }
        ksort($basket, SORT_NUMERIC);

        return $basket;
    }

    /** @param list<array<string,mixed>> $lines */
    public static function duplicateKey(string $phoneIndex, array $lines): string
    {
        return hash_hmac('sha256', "pending\0".$phoneIndex.json_encode(self::quantities($lines), JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    /** @param array<string,string> $contact
     * @return array{phone_index:string,contact:string} */
    public static function protect(#[SensitiveParameter] array $contact): array
    {
        return [
            'phone_index' => hash_hmac('sha256', "phone\0".$contact['phone'], Crypt::getKey()),
            'contact' => Crypt::encryptString(json_encode($contact, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @param  array<string,mixed>  $terms
     * @param  list<array<string,mixed>>  $lines
     */
    public static function append(int $id, int $revision, string $op, array $terms, array $lines, string $fingerprint): void
    {
        abort_unless(DB::transactionLevel() > 0 && $lines !== [], 409);
        $rid = DB::table('order_revisions')->insertGetId([
            'order_id' => $id, 'revision' => $revision, 'operation_id' => $op, 'fingerprint' => $fingerprint,
        ] + $terms);
        DB::table('order_lines')->insert(array_map(fn ($line) => ['revision_id' => $rid] + $line, $lines));
        DB::table('order_seals')->insert(['order_id' => $id, 'revision' => $revision, 'line_count' => count($lines)]);
    }

    /** @return list<array<string,mixed>> */
    public static function lines(int $revisionId): array
    {
        return DB::table('order_lines')->where('revision_id', $revisionId)->orderBy('id')
            ->get(['sku_id', 'edition_id', 'name', 'kind', 'colour', 'size', 'quantity', 'unit_price', 'line_total'])
            ->map(fn ($line) => (array) $line)->values()->all();
    }
}
