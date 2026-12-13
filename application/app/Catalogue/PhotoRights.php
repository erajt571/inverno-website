<?php

declare(strict_types=1);

namespace App\Catalogue;

use Illuminate\Support\Facades\DB;

final class PhotoRights
{
    /** The owner explicitly attests to the exact saved photographs. Mint a new identity,
     * retaining the original provenance and sharing the same immutable files.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function clear(object $product, array $input, string $op): array
    {
        $requested = $input['photos'] ?? null;
        abort_unless(($input['confirmed'] ?? null) === true && is_array($requested) && array_is_list($requested) && count($requested) > 0 && count($requested) <= 30, 422);
        $data = json_decode($product->draft, true, flags: JSON_THROW_ON_ERROR);
        $positions = array_flip(array_column($data['gallery'], 'asset'));
        foreach ($requested as $id) {
            abort_unless(is_string($id) && isset($positions[$id]), 422);
        }
        abort_unless(count(array_unique($requested)) === count($requested), 422);
        sort($requested, SORT_STRING);
        $rows = DB::table('media')->whereIn('id', $requested)->where('rights', 'pending')->orderBy('id')->lockForUpdate()->get();
        abort_unless(count($rows) === count($requested) && MediaStore::complete($requested), 422);
        foreach ($rows as $row) {
            $approved = hash('sha256', 'cleared:'.$row->id);
            abort_if(isset($positions[$approved]), 422);
            if (! DB::table('media')->where('id', $approved)->exists()) {
                // This identity adds no objects. The pending source retains the quota charge.
                DB::table('media')->insert(['id' => $approved, 'source_hash' => $row->source_hash, 'rights' => 'approved', 'provenance' => $row->provenance, 'bytes' => 0, 'formats' => $row->formats]);
                $files = DB::table('media_files')->where('media_id', $row->id)->get()->map(fn ($file) => ['media_id' => $approved] + (array) $file)->all();
                DB::table('media_files')->insert($files);
            }
            DB::table('photo_clearances')->insert(['operation_id' => $op, 'product_id' => $product->id, 'revision' => $product->revision, 'pending' => $row->id, 'approved' => $approved]);
            $data['gallery'][$positions[$row->id]]['asset'] = $approved;
        }
        $data['verified'] = false;

        return $data;
    }
}
