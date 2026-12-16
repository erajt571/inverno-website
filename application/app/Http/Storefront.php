<?php

namespace App\Http;

use App\Catalogue\EditionLibrary;
use App\Catalogue\Shop;
use App\Catalogue\Site;
use App\Orders\DeliveryRates;
use App\Pricing\Offers;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class Storefront
{
    public function __construct(private Shop $shop) {}

    /** @return array<string,string> */
    public function assets(): array
    {
        $path = storage_path('app/edition/manifest.json');
        if (! is_file($path)) {
            return [];
        }
        $manifest = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (! app()->environment('testing') && ($manifest['rights'] ?? '') !== 'approved') {
            return [];
        }

        return $manifest['assets'];
    }

    public function asset(string $file): BinaryFileResponse
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\.(woff|mp4|png|webp|txt)\z/', $file, $m) && in_array($file, $this->assets(), true), 404);
        if ($file === EditionLibrary::SILHOUETTE.'.webp') {
            abort_unless(DB::table('media as m')->join('edition_media as em', 'em.media_id', '=', 'm.id')->join('products as p', 'p.published', '=', 'em.edition_id')->where('m.source_hash', EditionLibrary::SILHOUETTE)->where('m.rights', 'approved')->exists(), 404);
        }
        $path = storage_path('app/edition/'.$file);
        abort_unless(is_file($path) && hash_file('sha256', $path) === substr($file, 0, 64), 404);
        $type = match ($m[1]) {
            'woff' => 'font/woff','mp4' => 'video/mp4','txt' => 'text/plain',default => 'image/'.$m[1]
        };

        return response()->file($path, ['Content-Type' => $type]);
    }

    /** @param array<string,mixed> $data */
    private function page(string $title, string $path, array $data = []): View
    {
        $version = $this->version();

        return view('store', $data + ['prefix' => $version ? '/content-preview/'.$version : '', 'site' => $data['site'] ?? Site::read($version), 'preview' => $version !== null, 'title' => $title.' · Inverno Apparels', 'canonical' => config('app.url').$path,
            'assets' => $this->assets(), 'home' => false, 'items' => [], 'slots' => [], 'filters' => [], 'options' => []]);
    }

    private function version(): ?int
    {
        return request()->routeIs('studio.site.*') ? (int) request()->route('version') : null;
    }

    /** @param array<string,mixed> $site
     * @param list<array<string,mixed>> $all
     * @return array<string,mixed> */
    private function chapters(array $site, array $all): array
    {
        $byId = array_column($all, null, 'id');
        $select = fn ($group) => array_values(array_filter(array_map(fn ($id) => $byId[$id] ?? null, $group['products'])));
        $result = ['looks' => []];
        foreach ($site['looks'] as $look) {
            if ($items = $select($look)) {
                $result['looks'][] = ['name' => $look['name'], 'items' => $items];
            }
        }
        $media = DB::table('media')->whereIn('id', Site::photos($site))->where('rights', 'approved')->get()->keyBy('id');
        foreach (Site::SLOTS as $key) {
            $s = $site[$key];
            if (! $s['enabled'] || ! $media->has($s['photo']) || ! $select($s)) {
                continue;
            }
            $s['items'] = $select($s);
            $s['still'] = Shop::image($media->get($s['photo'])) + ['alt' => $s['alt'], 'focus' => $s['focus']];
            if ($key === 'opening') {
                if (! $media->has($s['poster'])) {
                    continue;
                }
                $s['fallback'] = Shop::image($media->get($s['poster'])) + ['alt' => $s['description'], 'focus' => $s['focus']];
                $s['clips'] = json_decode(DB::table('studio_films')->where('id', $s['film'])->where('status', 'ready')->value('files') ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            }
            $result[$key] = $s;
        }

        return $result;
    }

    public function listing(Request $request): View
    {
        $collection = $request->route('collection');
        $version = $this->version();
        $site = Site::read($version);
        $all = $this->shop->pieces();
        if ($version) {
            foreach ($all as &$entry) {
                $entry['url'] = '/content-preview/'.$version.$entry['url'];
            }
            unset($entry);
        }
        $edit = null;
        if ($request->routeIs('shop.edit', 'studio.site.edit')) {
            $edit = array_column($site['collections'], null, 'key')[$request->route('key')] ?? abort(404);
            $byId = array_column($all, null, 'id');
            $all = array_values(array_filter(array_map(fn ($id) => $byId[$id] ?? null, $edit['products'])));
        }
        $filters = array_filter($request->only(['q', 'kind', 'category', 'colour', 'size', 'available', 'sort']), fn ($v) => $v !== null && $v !== '');
        foreach ($filters as $v) {
            abort_unless(is_string($v) && mb_strlen($v) <= 100, 400);
        }
        $options = [];
        $slots = [];
        $collections = [];
        foreach ($all as $i => $piece) {
            if ($piece['collectionSlug'] !== '') {
                $collections[$piece['collectionSlug']] = $piece['collection'];
            }
            $options['category'][$piece['category']] = true;
            foreach ($piece['variants'] as $v) {
                foreach (['size', 'colour'] as $key) {
                    if (! empty($v[$key])) {
                        $options[$key][$v[$key]] = true;
                    }
                }
            }
            foreach ($piece['gallery'] as $photo) {
                if ($photo['ref']) {
                    $slots[$photo['ref']] = $photo + ['url' => $piece['url'], 'name' => $piece['name'], 'index' => $i];
                }
            }
        }
        if ($collection !== null) {
            abort_unless(isset($collections[$collection]), 404);
            $filters['collectionSlug'] = $collection;
        }
        $home = $request->routeIs('shop.home', 'studio.site.home');
        $chapters = $home ? $this->chapters($site, $all) : [];
        $items = array_filter($all, fn ($p) => $this->shop->matches($p, $filters));
        if ($request->routeIs('shop.sale', 'studio.site.sale')) {
            $items = [];
        }
        if (in_array($filters['sort'] ?? '', ['low', 'high'], true)) {
            $dir = $filters['sort'] === 'low' ? 1 : -1;
            uasort($items, fn ($a, $b) => $dir * ($a['price'] <=> $b['price']));
        } elseif ($home) {
            $rank = array_flip([148, 58, 201, 321, 310, 117, 87, 73, 154, 160, 129, 121]);
            $position = fn ($p) => min([999, ...array_map(fn ($photo) => $rank[$photo['ref']] ?? 999, $p['gallery'])]);
            uasort($items, fn ($a, $b) => $position($a) <=> $position($b));
        }
        $title = $edit['name'] ?? $collections[$collection] ?? match (str_replace('studio.site.', 'shop.', $request->route()->getName())) {
            'shop.home' => 'Line of sight','shop.sale' => 'Sale','shop.collections' => 'Collections',default => 'Shop all'
        };
        $offerIndex = $items !== [] ? Offers::publicOffersIndex($items) : [];
        foreach ($items as &$listedItem) {
            $listedItem['offers'] = $offerIndex[(int) ($listedItem['id'] ?? 0)] ?? [];
        }
        unset($listedItem);

        return $this->page($title, $request->getPathInfo(), compact('home', 'site', 'chapters', 'edit', 'items', 'options', 'filters', 'slots', 'collections') + ['heading' => $title]);
    }

    public function product(Request $request): View
    {
        $slug = $request->route('slug');
        $item = $this->shop->pieces($slug)[0] ?? abort(404);

        return $this->detail($request, $item, $this->version() !== null);
    }

    public function previewCard(int $id): View
    {
        $piece = $this->shop->pieces(preview: $id)[0] ?? abort(404);
        abort_unless($piece['gallery'], 422);
        $piece['url'] = '/preview/'.$id;

        return $this->page($piece['name'], '/preview/'.$id.'/card', ['preview' => true, 'heading' => 'Shop all', 'items' => [$piece], 'edit' => null, 'cardOnly' => true]);
    }

    public function preview(Request $request, int $id): View
    {
        return $this->detail($request, $this->shop->pieces(preview: $id)[0] ?? abort(404), true);
    }

    /** @param array<string,mixed> $item */
    private function detail(Request $request, array $item, bool $preview): View
    {
        $colour = $request->query('colour');
        $frame = $request->query('frame');
        abort_if(is_array($colour) || is_array($frame), 400);
        $first = $item['gallery'][0] ?? null;
        foreach ($item['gallery'] as $photo) {
            if ($frame !== null && (string) $photo['ref'] === $frame) {
                $first = $photo;
                $colour = $photo['colour'] ?? $colour;
                break;
            }
        }
        $colours = array_values(array_unique(array_filter(array_column($item['variants'], 'colour'))));
        if (! in_array($colour, $colours, true)) {
            $colour = $first['colour'] ?? $colours[0] ?? null;
        }
        if (! empty($first['colour']) && $first['colour'] !== $colour) {
            foreach ($item['gallery'] as $photo) {
                if (empty($photo['colour']) || $photo['colour'] === $colour) {
                    $first = $photo;
                    break;
                }
            }
        }

        $chart = [];
        foreach ($item['chart'] as $row) {
            $part = $row['part'] ?? '';
            $size = $row['size'] ?? '';
            $label = $row['label'] ?? '';
            $chart[$part]['sizes'][$size] = true;
            $chart[$part]['rows'][$label][$size] = $row['value'] ?? '—';
        }

        $item['offers'] = $preview && ! $this->version() ? [] : (Offers::publicOffersIndex([$item])[(int) ($item['id'] ?? 0)] ?? []);

        return $this->page($item['name'], $item['url'], compact('item', 'preview', 'colour', 'colours', 'first', 'chart'));
    }

    public function service(Request $request): View
    {
        $topic = $request->route('topic');
        $label = ['about' => 'About Inverno', 'contact' => 'Contact us', 'delivery' => 'Delivery & payment', 'exchange' => 'Returns & exchanges', 'privacy' => 'Privacy', 'terms' => 'Terms', 'track' => 'Track an order', 'help' => 'Help & FAQs'][$topic] ?? abort(404);

        return $this->page($label, '/care/'.$topic, compact('label', 'topic') + ['rates' => $topic === 'delivery' ? DeliveryRates::current() : null]);
    }

    public function sitemap(): Response
    {
        $urls = ['/', '/shop', '/collections', '/care/about', '/care/contact'];
        foreach (Site::read()['collections'] as $edit) {
            $urls[] = '/edits/'.$edit['key'];
        }
        foreach ($this->shop->pieces() as $p) {
            $urls[] = $p['url'];
            if ($p['collectionSlug']) {
                $urls[] = '/collections/'.$p['collectionSlug'];
            }
        }

        return response()->view('sitemap', ['paths' => array_unique($urls)], 200, ['Content-Type' => 'application/xml']);
    }
}
