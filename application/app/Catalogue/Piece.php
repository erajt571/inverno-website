<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Integrity\Poisha;
use App\Inventory\Balance;
use App\Inventory\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Normalizer;

final class Piece
{
    public static function price(?string $input): ?int
    {
        if ($input === null || ! preg_match('/\A(\d{1,9})(?:\.(\d{1,2}))?\z/', $input, $m)) {
            return null;
        }

        return (new Poisha((int) $m[1]))->times(100)->plus(new Poisha((int) str_pad($m[2] ?? '', 2, '0')))->value;
    }

    public static function key(?string $s): string
    {
        return mb_strtolower((string) Normalizer::normalize((string) preg_replace('/\s+/u', ' ', trim((string) $s)), Normalizer::FORM_KC));
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function validate(array $input): array
    {
        $v = Validator::make($input, [
            'name' => 'required|string|max:100', 'category' => 'nullable|string|max:50', 'collection' => 'nullable|string|max:50',
            'kind' => 'nullable|in:single,set', 'description' => 'nullable|string|max:1800', 'basis' => 'nullable|in:body,garment',
            'price' => ['nullable', 'string', 'regex:/\A\d{1,9}(\.\d{1,2})?\z/'],
            'verified' => 'required|boolean', 'variants' => 'present|array|list|max:100',
            'variants.*' => 'array:size,colour,count,id', 'variants.*.size' => 'nullable|string|max:24', 'variants.*.colour' => 'nullable|string|max:40',
            'variants.*.count' => ['nullable', 'regex:/\A\d{1,6}\z/'],
            'gallery' => 'present|array|list|max:30', 'gallery.*' => 'array:asset,colour,alt,focus', 'gallery.*.focus' => 'sometimes|string|in:top,center,bottom,left,right',
            'gallery.*.asset' => ['required', 'string', 'distinct', 'regex:/\A[a-f0-9]{64}\z/'],
            'gallery.*.colour' => 'nullable|string|max:40', 'gallery.*.alt' => 'nullable|string|max:160',
            'chart' => 'present|array|list|max:140', 'chart.*' => 'array:part,size,label,value',
            'chart.*.part' => 'nullable|string|max:40', 'chart.*.size' => 'nullable|string|max:24',
            'chart.*.label' => 'nullable|string|max:60', 'chart.*.value' => ['nullable', 'string', 'regex:/\A\d{1,3}(\.\d{1,3})?(?:[-–]\d{1,3}(\.\d{1,3})?)?\z/u'],
        ]);
        abort_if($v->fails(), 422);
        $data = $v->validated();
        $data['price'] = self::price($data['price'] ?? null);
        $data['verified'] = (bool) $data['verified'];
        $seen = [];
        foreach ($data['variants'] as $i => $variant) {
            $size = $variant['size'] ?? null;
            $colour = $variant['colour'] ?? null;
            $combo = self::combination($size, $colour, $data['kind'] ?? null);
            abort_if(isset($seen[$combo]), 422);
            $seen[$combo] = true;
            $data['variants'][$i] = ['size' => $size, 'colour' => $colour, 'count' => isset($variant['count']) ? (int) $variant['count'] : null];
        }
        abort_unless(DB::table('media')->whereIn('id', array_column($data['gallery'], 'asset'))->count() === count($data['gallery']), 422);

        return $data;
    }

    public static function combination(?string $size, ?string $colour, ?string $kind): string
    {
        return hash('sha256', json_encode([$kind, self::key($size), self::key($colour)], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $data
     * @param  array<int,Balance>|null  $balances
     * @return list<string> */
    public static function needs(array $data, ?array $balances = null): array
    {
        $needs = [];
        if (empty($data['category']) || empty($data['kind']) || empty($data['description'])) {
            $needs[] = 'Add a category, piece type and description.';
        }
        if (empty($data['price'])) {
            $needs[] = 'Enter a positive price.';
        }
        if (empty($data['variants'])) {
            $needs[] = 'Add the combinations you sell.';
        }
        if (empty($data['verified'])) {
            $needs[] = 'Check the product facts, measurements and photo permissions.';
        }
        $ids = array_column($data['variants'], 'id');
        $balances ??= Inventory::balances($ids);
        if (count(array_intersect_key($balances, array_flip($ids))) !== count($data['variants'])) {
            $needs[] = 'Stock and separate stock allocation must be verified at cutover. Starting counts are suggestions only.';
        }
        $photos = $data['gallery'];
        if (! $photos || DB::table('media')->whereIn('id', array_column($photos, 'asset'))->where('rights', 'approved')->count() !== count($photos)) {
            $needs[] = 'Add photos and confirm permission for each one in Photos.';
        }
        $colours = array_map(fn ($v) => $v['colour'] ?? null, $data['variants']);

        foreach ($photos as $p) {
            if (empty($p['alt']) || (! empty($p['colour']) && ! in_array($p['colour'], $colours, true))) {
                $needs[] = 'Describe each photo and check its colour.';
            }
        }
        if (count(array_unique(array_map(fn ($v) => $v['colour'] ?? null, $data['variants']))) > 1 && in_array(null, $colours, true)) {
            $needs[] = 'Check combinations with an unspecified colour.';
        }
        if (empty($data['basis']) || ! $data['chart']) {
            $needs[] = 'Add measurements and select what was measured.';
        }
        $covered = [];
        $rows = [];
        foreach ($data['chart'] as $row) {
            $lohi = preg_split('/[-–]/u', $row['value'] ?? '') ?: [];
            $key = json_encode([$row['part'] ?? null, $row['size'] ?? null, $row['label'] ?? null]);
            if (empty($row['label']) || ($lohi[0] ?? 0) <= 0 || ($lohi[1] ?? 1000) < $lohi[0] || isset($rows[$key]) || (($data['kind'] ?? null) === 'set' && empty($row['part']))) {
                $needs[] = 'Check chart labels, set components and positive inch values.';
            }
            $rows[$key] = true;
            $covered[] = $row['size'] ?? null;
        }
        foreach ($data['variants'] as $v) {
            if (! in_array($v['size'] ?? null, $covered, true)) {
                $needs[] = 'Include measurements for every size.';
            }
            if (! array_filter($photos, fn ($p) => empty($p['colour']) || $p['colour'] === ($v['colour'] ?? null))) {
                $needs[] = 'Include a photograph for every colour.';
            }
        }

        return array_values(array_unique($needs));
    }
}
