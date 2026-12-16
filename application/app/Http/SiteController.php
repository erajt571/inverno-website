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

            $decision = Film::decision($film->id);

            return ['id' => $film->id, 'decision' => $decision->id ?? 0, 'approved' => (bool) ($decision->approved ?? false),
                'attempt' => $film->attempt, 'status' => $film->status, 'clip' => $files[480]['digest'] ?? null, 'time' => $film->updated_at];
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
            $owner->preflightFilm($request, $id);
            abort_if(DB::table('studio_films')->count() >= 40 && ! DB::table('studio_films')->where('id', $id)->exists(), 413);
            $path = MediaStore::path($id);
            clearstatcache(true, $path);
            $new = ! file_exists($path);
            $connection = DB::connection()->getPdo();
            MediaStore::put($raw);
            $mayCommit = false;
            try {
                return $owner->run($request, 'film', $id, function ($op) use ($id, $raw, $request, &$mayCommit) {
                    Film::enqueue($id, strlen($raw), $op, $request->session()->get('epoch'));
                    $mayCommit = true;

                    return compact('id');
                });
            } catch (\Throwable $error) {
                // A completed callback could have reached COMMIT. Leave any uncertainty for quarantine.
                if ($new && ! $mayCommit && DB::transactionLevel() === 0 && DB::connection()->getPdo() === $connection
                    && ! $connection->inTransaction() && ! DB::table('media_files')->where('digest', $id)->exists()
                    && ! DB::table('media')->where('source_hash', $id)->exists()
                    && ! DB::table('studio_films')->where('id', $id)->orWhere('files', 'like', '%'.$id.'%')->exists()
                    && MediaStore::intact($id, strlen($raw))) {
                    unlink($path);
                }
                throw $error;
            }
        });
    }

    public function rights(Request $request, OwnerWrite $owner): JsonResponse
    {
        $id = $request->json('id');
        $previous = $request->json('previous');
        $approved = $request->json('approved');
        abort_unless(is_string($id) && preg_match('/\A[a-f0-9]{64}\z/', $id)
            && is_int($previous) && is_bool($approved) && $request->json('confirmed') === true, 422);

        return $owner->run($request, 'rights', $request->getContent(), function ($op) use ($id, $previous, $approved, $request) {
            Film::decide($id, $previous, $approved, $op, $request->session()->get('epoch'));

            return compact('id');
        });
    }

    public function retry(Request $request, OwnerWrite $owner): JsonResponse
    {
        $id = $request->json('id');
        abort_unless(is_string($id) && preg_match('/\\A[a-f0-9]{64}\\z/', $id), 422);

        abort_unless(is_int($request->json('attempt')), 422);

        return $owner->run($request, 'retry', $request->getContent(), function () use ($id, $request) {
            abort_unless(DB::table('studio_films')->where('id', $id)->where('epoch', $request->session()->get('epoch'))
                ->where('attempt', $request->json('attempt'))->where('status', 'failed')
                ->update(['cycle_start' => DB::raw('attempt'), 'status' => 'queued', 'updated_at' => now()]) === 1, 409);

            return compact('id');
        });
    }

    public function clip(Request $request, string $digest): BinaryFileResponse
    {
        abort_unless(preg_match('/\\A[a-f0-9]{64}\\z/', $digest), 404);
        $private = $request->routeIs('studio.clip');
        $query = DB::table('studio_films')->where('status', 'ready')->where('files', 'like', '%'.$digest.'%');
        if (! $private) {
            $opening = Site::read()['opening'];
            abort_unless($opening['enabled'] && $opening['film'], 404);
            $query->where('id', $opening['film']);
        }
        foreach ($query->pluck('id') as $film) {
            foreach (Film::playable($film, $private) as $file) {
                if ($file['digest'] === $digest) {
                    return response()->file(MediaStore::path($digest), ['Content-Type' => 'video/mp4']);
                }
            }
        }
        abort(404);
    }
}
