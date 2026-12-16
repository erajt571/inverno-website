<?php

namespace App\Catalogue;

use App\Inventory\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Shop
{
    /** @return list<array<string,mixed>> */
    public function pieces(?string $slug = null, ?int $preview = null): array
    {
        $query = DB::table('products as p');
        if ($preview !== null) {
            $query->where('p.id', $preview)->select('p.id', 'p.slug', 'p.draft as content');
        } else {
            $query->join('editions as e', 'e.id', '=', 'p.published')->select('p.id', 'p.slug', 'e.content')->orderByDesc('p.id');
            if ($slug !== null) {
                $query->where('p.slug', $slug);
            }
        }
        $items = [];
        $assets = [];
        $skus = [];
        foreach ($query->get() as $row) {
            $data = json_decode($row->content, true, flags: JSON_THROW_ON_ERROR);
            $assets = array_merge($assets, array_column($data['gallery'], 'asset'));
            $skus = array_merge($skus, array_column($data['variants'], 'id'));
            $items[] = $data + ['id' => (int) $row->id, 'slug' => $row->slug, 'url' => '/products/'.$row->slug];
        }
        $media = DB::table('media')->whereIn('id', $assets)->get(['id', 'formats', 'provenance'])->keyBy('id');
        $stocks = Inventory::balances($skus);
        foreach ($items as &$item) {
            $item['collectionSlug'] = Str::slug($item['collection'] ?? '');
            $item['available'] = false;
            $item['unknown'] = false;
            foreach ($item['variants'] as &$v) {
                $qty = $stocks[$v['id']]->available ?? null;
                $v['status'] = $qty === null ? 'Unconfirmed' : ($qty > 0 ? 'Available' : 'Sold out');
                $item['available'] = $item['available'] || $qty > 0;
                $item['unknown'] = $item['unknown'] || $qty === null;
            }
            foreach ($item['gallery'] as &$photo) {
                $asset = $media->get($photo['asset']);
                $photo += self::image($asset);
            }
            $price = $item['price'];
            $item['amount'] = $price === null ? null : sprintf('%d.%02d', intdiv($price, 100), $price % 100);
            $item['display'] = $price === null ? 'Price pending' : '৳'.preg_replace('/\.00$/', '', $item['amount']);
        }

        return $items;
    }

    /** @return array<string,mixed> */
    public static function image(object $asset): array
    {
        $widths = array_map('intval', array_filter(json_decode($asset->formats, true, flags: JSON_THROW_ON_ERROR), fn ($f) => str_ends_with($f, '.webp')));
        sort($widths);
        $base = '/photos/'.$asset->id.'/';

        return ['base' => $base, 'src' => $base.max($widths).'.jpg',
            'set' => implode(', ', array_map(fn ($w) => $base.$w.'.webp '.$w.'w', $widths)),
            'ref' => preg_match('/^edition-ii:(\d+)\b/', $asset->provenance, $match) ? (int) $match[1] : null];
    }

    /** @param array<string,mixed> $piece
     * @param array<string,string> $filters */
    public function matches(array $piece, array $filters): bool
    {
        foreach (['kind', 'category', 'collectionSlug'] as $field) {
            if (! empty($filters[$field]) && ($piece[$field] ?? null) !== $filters[$field]) {
                return false;
            }
        }
        foreach (preg_split('/\s+/u', trim($filters['q'] ?? '')) ?: [] as $term) {
            if (mb_stripos(implode(' ', [$piece['name'], $piece['category'], $piece['collection'] ?? '', $piece['description'], ...array_column($piece['variants'], 'colour')]), $term) === false) {
                return false;
            }
        }
        foreach ($piece['variants'] as $v) {
            if ((empty($filters['size']) || $filters['size'] === ($v['size'] ?? null)) && (empty($filters['colour']) || $filters['colour'] === ($v['colour'] ?? null)) && (empty($filters['available']) || $v['status'] === 'Available')) {
                return true;
            }
        }

        return false;
    }
}
