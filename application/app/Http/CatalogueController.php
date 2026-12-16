<?php

namespace App\Http;

use App\Catalogue\Catalogue;
use App\Catalogue\EditionLibrary;
use App\Catalogue\OwnerWrite;
use App\Catalogue\Photograph;
use App\Catalogue\Piece;
use App\Catalogue\Worksheet;
use App\Inventory\Inventory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class CatalogueController
{
    public function index(Catalogue $catalogue, ?int $id = null): Response
    {
        $selected = $id ? DB::table('products')->find($id) : null;
        abort_if($id !== null && ! $selected, 404);
        $products = DB::table('products as p')->leftJoin('editions as e', 'e.id', '=', 'p.published')
            ->orderByDesc('p.id')->get(['p.*', 'e.content'])->map(function ($row) {
                $draft = json_decode($row->draft, true, flags: JSON_THROW_ON_ERROR);
                $shown = $row->content ? json_decode($row->content, true, flags: JSON_THROW_ON_ERROR) : $draft;
                $ids = array_column($shown['variants'], 'id');
                $balances = Inventory::balances(array_merge($ids, array_column($draft['variants'], 'id')));
                $ready = Piece::needs($draft, $balances) === [];

                return ['id' => $row->id, 'name' => $draft['name'], 'image' => $draft['gallery'][0]['asset'] ?? null, 'ready' => $ready,
                    'status' => $row->archived ? 'Archived' : ($row->published ? 'Published' : ($ready ? 'Ready' : 'Draft')),
                    'soldOut' => $ids !== [] && array_all($ids, fn ($sku) => ($balances[$sku]->available ?? null) === 0)];
            });

        return Inertia::render('Catalogue', ['photos' => SiteController::library(), 'templates' => DB::table('editions as e')->join('products as p', 'p.published', 'e.id')->get(['e.content'])->map(function ($row) {
            $piece = json_decode($row->content, true, flags: JSON_THROW_ON_ERROR);

            return ['name' => $piece['name'], 'chart' => $piece['chart'] ?? [], 'basis' => $piece['basis'] ?? ''];
        }), 'products' => $products, 'selected' => $selected ? $catalogue->editor($selected) : null]);
    }

    public function change(Request $request, Catalogue $catalogue, OwnerWrite $owner): JsonResponse
    {
        return $owner->run($request, 'piece', $request->getContent(), fn ($id) => $catalogue->change($request->json()->all(), $id));
    }

    public function worksheet(Request $request, Worksheet $sheet, OwnerWrite $owner): JsonResponse
    {
        $text = $request->json('folders') === true ? '' : $request->json('text');
        abort_unless(is_string($text), 422);
        if (! $request->json('digest')) {
            $preview = $sheet->preview($text);

            return response()->json(['preview' => $preview, 'digest' => Worksheet::digest($preview)]);
        }
        abort_unless(is_string($request->json('digest')), 422);

        return $owner->run($request, 'import', $request->getContent(), fn ($id) => $sheet->apply($text, $request->json('digest'), $id));
    }

    public function library(Request $request, OwnerWrite $owner, Catalogue $catalogue): JsonResponse
    {
        $id = $request->json('id');
        $revision = $request->json('revision');
        $ref = $request->json('ref');
        abort_unless(is_int($id) && is_int($revision) && is_int($ref), 422);
        [$photo,$source,$rights] = EditionLibrary::prepare($ref);

        return $photo->staged(fn () => $owner->run($request, 'library', $request->getContent().$source.$rights, function () use ($catalogue, $id, $revision, $ref, $photo, $source, $rights) {
            $row = $catalogue->lock($id, $revision);
            abort_unless(in_array($ref, EditionLibrary::frames($row->source), true), 422);

            return ['asset' => $photo->persist($source, $rights), 'rights' => $rights];
        }));
    }

    public function upload(Request $request, OwnerWrite $owner): JsonResponse
    {
        abort_unless($request->header('X-Rights') === 'confirmed', 422);
        $bytes = $request->getContent();
        $type = (string) $request->header('Content-Type');
        $photo = Photograph::prepare($bytes, $type);

        return $photo->staged(fn () => $owner->run($request, 'photo', $type.hash('sha256', $bytes), fn () => ['asset' => $photo->persist(), 'rights' => 'approved']));
    }
}
