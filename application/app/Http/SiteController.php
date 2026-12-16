<?php

declare(strict_types=1);

namespace App\Http;

use App\Catalogue\EditionLibrary;
use App\Catalogue\Film;
use App\Catalogue\MediaStore;
use App\Catalogue\OwnerWrite;
use App\Catalogue\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class SiteController
{
    /** @return list<string> */
    public static function library(): array
    {
        return DB::table('media')->where('rights', 'approved')->where('source_hash', '<>', EditionLibrary::SILHOUETTE)
            ->whereJsonContains('formats', '320.webp')->orderByDesc('id')->pluck('id')->all();
    }

    /** @return list<array<string,mixed>> */
    private function films(): array
    {
        return DB::table('studio_films')->latest('updated_at')->get()->map(function ($film) {
            $files = json_decode($film->files ?? '[]', true, flags: JSON_THROW_ON_ERROR);

            return ['id' => $film->id, 'status' => $film->status, 'clip' => $files[480]['digest'] ?? null, 'time' => $film->updated_at];
        })->all();
    }

    public function index(): Response
    {
        $state = DB::table('site_state')->sole();
        $products = DB::table('products as p')->join('editions as e', 'p.published', 'e.id')->orderByDesc('p.id')->get(['p.id', 'e.content'])->map(fn ($p) => ['id' => $p->id, 'name' => json_decode($p->content, true, flags: JSON_THROW_ON_ERROR)['name']]);

        return Inertia::render('Content', ['version' => (int) $state->draft, 'live' => (int) $state->published, 'content' => Site::read((int) $state->draft), 'products' => $products,
            'photos' => self::library(), 'films' => $this->films(), 'history' => DB::table('site_editions')->where('action', 'publish')->orderByDesc('version')->get(['version', 'created_at'])]);
    }

    public function progress(): JsonResponse
    {
        return response()->json($this->films());
    }

    public function change(Request $request, OwnerWrite $owner): JsonResponse
    {
        $bytes = $request->getContent();
        $data = json_decode($bytes, true, 32);
        abort_unless(is_array($data), 422);
        $epoch = $request->session()->get('epoch');

        return $owner->run($request, 'site', $bytes, fn ($op) => Site::change($data, $op, $epoch));
    }

    public function upload(Request $request, OwnerWrite $owner): JsonResponse
    {
        abort_unless($request->header('X-Rights') === 'confirmed', 422);
        $raw = $request->getContent();
        Film::inspect($raw, (string) $request->header('Content-Type'));

        return MediaStore::exclusive(function () use ($raw, $request, $owner) {
            $id = hash('sha256', $raw);
            abort_if(DB::table('studio_films')->count() >= 40 && ! DB::table('studio_films')->where('id', $id)->exists(), 413);
            MediaStore::put($raw);

            return $owner->run($request, 'film', $id, function ($op) use ($id, $raw, $request) {
                Film::enqueue($id, strlen($raw), $op, $request->session()->get('epoch'));

                return compact('id');
            });
        });
    }

    public function retry(Request $request, OwnerWrite $owner): JsonResponse
    {
        $id = $request->json('id');
        abort_unless(is_string($id) && preg_match('/\\A[a-f0-9]{64}\\z/', $id), 422);

        return $owner->run($request, 'retry', $id, function () use ($id, $request) {
            abort_unless(DB::table('studio_films')->where('id', $id)->where('epoch', $request->session()->get('epoch'))
                ->where('status', 'failed')->update(['status' => 'queued', 'updated_at' => now()]) === 1, 409);

            return compact('id');
        });
    }

    public function clip(Request $request, string $digest): BinaryFileResponse
    {
        abort_unless(preg_match('/\\A[a-f0-9]{64}\\z/', $digest), 404);
        $query = DB::table('studio_films')->where('status', 'ready');
        if (! $request->routeIs('studio.clip')) {
            $opening = Site::read()['opening'];
            abort_unless($opening['enabled'] && $opening['film'], 404);
            $query->where('id', $opening['film']);
        }
        foreach ($query->pluck('files') as $json) {
            foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $file) {
                if ($file['digest'] === $digest && MediaStore::intact($digest, $file['length'])) {
                    return response()->file(MediaStore::path($digest), ['Content-Type' => 'video/mp4']);
                }
            }
        }
        abort(404);
    }
}
