<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Inventory\Inventory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

// Website copy never enters an order policy, merchandise scope or stock row.
final class Site
{
    public const PAGES = ['about', 'contact', 'help', 'delivery', 'exchange', 'privacy', 'terms'];

    public const SLOTS = ['opening', 'feature'];

    /** @return array<string,mixed> */
    public static function blank(): array
    {
        $slot = ['enabled' => false, 'title' => '', 'caption' => '', 'photo' => null, 'alt' => '', 'focus' => 'center', 'products' => [], 'film' => null, 'poster' => null, 'description' => ''];

        return ['instagram' => 'invernoapparels', 'signoff' => '', 'pages' => array_fill_keys(self::PAGES, ['en' => '', 'bn' => '']),
            'collections' => [], 'looks' => [], 'opening' => $slot, 'feature' => $slot];
    }

    /** @return array<string,mixed> */
    public static function read(?int $version = null): array
    {
        if ($version === null) {
            $version = DB::table('site_state')->where('id', 1)->value('published');
        }
        if (! $version) {
            return self::blank();
        }
        $json = DB::table('site_editions')->where('version', $version)->value('content') ?? abort(409);

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $content
     * @return list<int> */
    private static function products(array $content): array
    {
        $groups = [...$content['collections'], ...$content['looks']];
        foreach (self::SLOTS as $slot) {
            if ($content[$slot]['enabled']) {
                $groups[] = $content[$slot];
            }
        }
        $ids = array_unique(array_merge(...array_column($groups, 'products')));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    public static function beforeArchive(int $product): void
    {
        // Catalogue and Site mutations both serialize through the owner lock.
        // The product row also serializes publication against an archive.
        $version = DB::table('site_state')->where('id', 1)->sharedLock()->value('published');
        abort_if($version && in_array($product, self::products(self::read($version)), true), 409, 'Remove this piece from the live website edit first.');
    }

    /** @param array<string,mixed> $data
     * @return list<string> */
    public static function photos(array $data): array
    {
        $photos = [];
        foreach (self::SLOTS as $key) {
            $s = $data[$key];
            if ($s['enabled']) {
                $photos[] = $s['photo'];
                if ($s['poster']) {
                    $photos[] = $s['poster'];
                }
            }
        }

        return array_values(array_unique(array_filter($photos)));
    }

    /** @param array<string,mixed> $data */
    private static function shape(array $data): void
    {
        $rules = ['instagram' => ['required', 'string', 'regex:/\\A(?!.*\\.\\.)[a-zA-Z0-9_][a-zA-Z0-9_.]{0,29}(?<!\\.)\\z/'],
            'signoff' => 'present|string|max:100', 'pages' => 'present|array:'.implode(',', self::PAGES),
            'pages.*' => 'array:en,bn', 'pages.*.en' => 'present|string|max:3200', 'pages.*.bn' => 'present|string|max:3200'];
        foreach (self::PAGES as $page) {
            $rules['pages.'.$page] = 'present|array:en,bn';
        }
        foreach (['collections', 'looks'] as $kind) {
            $rules[$kind] = 'present|list|array|max:12';
            $rules[$kind.'.*'] = 'array:key,name,products';
            $rules[$kind.'.*.name'] = 'present|string|max:50';
            $rules[$kind.'.*.key'] = ['required', 'distinct', 'string', 'regex:/\\A[a-f0-9]{16}\\z/'];
            $rules[$kind.'.*.products'] = 'present|array|list|max:50';
        }
        foreach (self::SLOTS as $key) {
            $rules[$key] = 'required|array:enabled,title,caption,alt,focus,products,photo,poster,film,description';
            $rules[$key.'.title'] = 'present|string|max:42';
            $rules[$key.'.caption'] = 'present|string|max:90';
            $rules[$key.'.alt'] = 'present|string|max:160';
            $rules[$key.'.description'] = 'present|string|max:160';
            $rules[$key.'.focus'] = 'required|in:top,center,bottom,left,right';
            $rules[$key.'.products'] = 'present|array|list|max:4';
            foreach (['photo', 'poster', 'film'] as $field) {
                $rules[$key.'.'.$field] = ['present', 'nullable', 'string', 'regex:/\\A[a-f0-9]{64}\\z/'];
            }
            abort_unless(is_bool($data[$key]['enabled'] ?? null), 422);
        }
        abort_if(array_diff_key($data, self::blank()) || Validator::make($data, $rules)->fails(), 422);
        foreach ([...$data['collections'], ...$data['looks'], $data['opening'], $data['feature']] as $group) {
            $ids = $group['products'];
            abort_unless(array_all($ids, fn ($id) => is_int($id) && $id > 0) && count($ids) === count(array_unique($ids)), 422);
        }
        array_walk_recursive($data, static function ($value) {
            abort_if(is_string($value) && preg_match('/[<>\\x00-\\x08\\x0b-\\x1f\\x7f]/u', str_replace("\r", '', $value)), 422);
        });
        abort_if($data['feature']['film'] !== null || $data['feature']['poster'] !== null, 422);
    }

    /** @param array<string,mixed> $data
     * @return array{array<int,int>,?int} */
    private static function ready(array $data): array
    {
        self::shape($data);
        foreach ([...$data['collections'], ...$data['looks']] as $group) {
            abort_unless(trim($group['name']) !== '' && $group['products'], 422);
        }
        foreach (self::SLOTS as $key) {
            $s = $data[$key];
            if (! $s['enabled']) {
                continue;
            }
            abort_unless($s['photo'] && trim($s['alt']) !== '' && trim($s['title']) !== '' && $s['products'], 422);
            if ($key === 'opening') {
                abort_unless($s['poster'] && trim($s['description']) !== '', 422);
            }
        }
        $ids = self::products($data);
        $products = DB::table('products')->whereIn('id', $ids)->orderBy('id')->sharedLock()->get();
        abort_unless(count($products) === count($ids), 422);
        $versions = $photos = $skus = [];
        foreach ($products as $product) {
            abort_unless($product->published && ! $product->archived, 422);
            $edition = DB::table('editions')->where('product_id', $product->id)->where('id', $product->published)->sole();
            $piece = json_decode($edition->content, true, flags: JSON_THROW_ON_ERROR);
            abort_unless($piece['variants'] && $piece['gallery'], 422);
            $versions[$product->id] = $product->published;
            foreach ($piece['variants'] as $variant) {
                $skus[$variant['id']] = [$product->id, Piece::combination($variant['size'] ?? null, $variant['colour'] ?? null, $piece['kind'])];
            }
            array_push($photos, ...array_column($piece['gallery'], 'asset'));
        }
        $rows = DB::table('skus')->whereIn('id', array_keys($skus))->orderBy('id')->sharedLock()->get();
        abort_unless(count($rows) === count($skus), 422);
        foreach ($rows as $row) {
            abort_unless($skus[$row->id] === [$row->product_id, $row->combination], 422);
        }
        $skus = array_keys($skus);
        sort($skus, SORT_NUMERIC);
        $balances = Inventory::balances($skus, lock: true);
        abort_unless(count($balances) === count(array_unique($skus)), 422);
        $selected = self::photos($data);
        $assets = array_values(array_unique([...$selected, ...$photos]));
        $media = DB::table('media')->whereIn('id', $assets)->where('rights', 'approved')->orderBy('id')->sharedLock()->get();
        abort_unless(count($media) === count($assets) && MediaStore::complete($assets), 422);
        foreach ($media as $photo) {
            if (in_array($photo->id, $selected, true)) {
                abort_if($photo->source_hash === EditionLibrary::SILHOUETTE || ! in_array('320.webp', json_decode($photo->formats, true), true), 422);
            }
        }
        $approval = null;
        if ($data['opening']['enabled'] && $data['opening']['film']) {
            $film = $data['opening']['film'];
            Film::verified($film);
            $decision = Film::decision($film);
            abort_unless($decision?->approved, 422);
            $approval = $decision->id;
        }

        return [$versions, $approval];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function change(array $input, string $operation, int $epoch): array
    {
        abort_unless(DB::transactionLevel() > 0, 409);
        $state = DB::table('site_state')->where('id', 1)->lockForUpdate()->sole();
        $version = (int) $state->draft;
        abort_unless(($input['version'] ?? null) === $version, 409);
        $action = $input['action'] ?? null;
        abort_unless(in_array($action, ['save', 'restore', 'review', 'publish'], true), 422);
        $restore = null;
        if ($action === 'save') {
            $content = $input['content'] ?? null;
            abort_unless(is_array($content), 422);
            self::shape($content);
        } elseif ($action === 'restore') {
            $restore = $input['edition'] ?? null;
            abort_unless(is_int($restore) && DB::table('site_editions')->where('version', $restore)->where('action', 'publish')->exists(), 422);
            $content = self::read($restore);
            self::ready($content);
        } else {
            abort_unless($version > 0 && $version !== $state->published, 409);
            $content = self::read($version);
            $policy = DB::table('order_policy')->where('id', 1)->sharedLock()->first(['version', 'inside', 'outside']);
            [$products, $approval] = self::ready($content);
            $proof = hash_hmac('sha256', json_encode(['site-v2', $epoch, $version, $content, $products, $policy, $approval], JSON_THROW_ON_ERROR), Crypt::getKey());
            if ($action === 'review') {
                return compact('proof', 'version', 'policy');
            }
            abort_unless(($input['approved'] ?? false) === true && is_string($input['proof'] ?? null) && hash_equals($proof, $input['proof']), 409);
        }
        $version++;
        DB::table('site_editions')->insert(['operation_id' => $operation, 'epoch' => $epoch, 'version' => $version, 'action' => $action,
            'content' => json_encode($content, JSON_THROW_ON_ERROR), 'restored' => $restore, 'film_approval' => $approval ?? null, 'created_at' => now()]);
        if ($action === 'publish') {
            foreach (self::photos($content) as $asset) {
                DB::table('site_photos')->insert(compact('version', 'asset'));
            }
        }
        DB::table('site_state')->where('id', 1)->update(['draft' => $version] + ($action === 'publish' ? ['published' => $version] : []));

        return compact('version');
    }
}
