<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Inventory\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Catalogue
{
    /** @param array<string,mixed> $data */
    public function save(array $data, string $operation, ?object $old = null, ?string $source = null, ?string $worksheet = null, string $action = 'save'): int
    {
        $id = $old->id ?? DB::table('products')->insertGetId([
            'source' => $source, 'draft' => '{}', 'slug' => (Str::slug($data['name']) ?: 'piece').'-'.substr(hash('sha256', $operation.$source), 0, 12),
        ]);
        foreach ($data['variants'] as $index => $v) {
            $where = ['product_id' => $id, 'combination' => Piece::combination($v['size'] ?? null, $v['colour'] ?? null, $data['kind'] ?? null)];
            $query = DB::table('skus')->where($where);
            $sku = $query->value('id') ?? DB::table('skus')->insertGetId($where);
            if ($action !== 'restore') {
                $query->update(['proposed' => $v['count'] ?? null]);
            }
            unset($data['variants'][$index]['count']);
            $data['variants'][$index]['id'] = $sku;
        }
        $this->record($id, ($old->revision ?? 0) + 1, $operation, $action, [
            'edited' => $source === null, 'worksheet' => $worksheet ?? $old?->worksheet, 'draft' => json_encode($data, JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    /** @param array<string,mixed> $changes */
    private function record(int $id, int $revision, string $operation, string $action, array $changes): void
    {
        DB::table('products')->where('id', $id)->update(['revision' => $revision] + $changes);
        DB::table('catalogue_events')->insert(['operation_id' => $operation, 'product_id' => $id, 'revision' => $revision, 'action' => $action]);
    }

    public function lock(int $id, int $revision): object
    {
        $old = DB::table('products')->where('id', $id)->lockForUpdate()->first();
        abort_unless($old && $old->revision === $revision, 409);

        return $old;
    }

    /** @param array<string,mixed> $input
     * @return array{id:int} */
    public function change(array $input, string $op): array
    {
        $action = $input['action'] ?? '';
        $id = $input['id'] ?? 0;
        $revision = $input['revision'] ?? null;
        abort_unless(is_int($id) && is_int($revision) && ($id > 0 || ($action === 'save' && $id === 0 && $revision === 0)), 422);
        $old = $id ? $this->lock($id, $revision) : null;
        if ($action === 'save') {
            abort_unless(is_array($input['data'] ?? null), 422);

            return ['id' => $this->save(Piece::validate($input['data']), $op, $old)];
        }
        abort_unless($old !== null, 404);
        if ($action === 'clear') {
            $data = PhotoRights::clear($old, $input, $op);
            $this->record($id, $revision + 1, $op, $action, ['edited' => true, 'draft' => json_encode($data, JSON_THROW_ON_ERROR)]);

            return ['id' => $id];
        }
        if ($action === 'restore') {
            abort_unless(is_int($input['edition'] ?? null), 422);
            $content = DB::table('editions')->where('product_id', $id)->where('id', $input['edition'])->value('content');
            abort_unless($content, 404);
            $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
            $assets = array_column($data['gallery'], 'asset');
            abort_unless(MediaStore::complete($assets) && DB::table('media')->whereIn('id', $assets)->where('rights', 'approved')->sharedLock()->get()->count() === count($assets), 422);
            $data['verified'] = false;

            return ['id' => $this->save($data, $op, $old, action: 'restore')];
        }
        $edition = null;
        if ($action === 'publish') {
            $data = json_decode($old->draft, true, flags: JSON_THROW_ON_ERROR);
            $balances = Inventory::balances(array_column($data['variants'], 'id'), lock: true);
            abort_if(Piece::needs($data, $balances) !== [] || ! MediaStore::complete(array_column($data['gallery'], 'asset')), 422);
            $edition = DB::table('editions')->insertGetId(['product_id' => $id, 'revision' => $revision, 'content' => $old->draft, 'price' => $data['price']]);
            foreach ($data['gallery'] as $photo) {
                DB::table('edition_media')->insert(['edition_id' => $edition, 'media_id' => $photo['asset']]);
            }
        } else {
            abort_unless($action === 'archive', 422);
            Site::beforeArchive($id);
        }
        $this->record($id, $revision + 1, $op, $action, ['edited' => true, 'published' => $edition, 'archived' => $edition === null]);

        return ['id' => $id];
    }

    /** @return array<string,mixed> */
    public function editor(object $row): array
    {
        $data = json_decode($row->draft, true, flags: JSON_THROW_ON_ERROR);
        $needs = Piece::needs($data);
        $assets = array_column($data['gallery'], 'asset');
        $photos = DB::table('media')->whereIn('id', $assets)->get(['id', 'rights', 'provenance']);
        $permissions = $photos->pluck('rights', 'id');
        $library = EditionLibrary::frames($row->source);
        foreach ($photos as $photo) {
            if (preg_match('/^edition-ii:(\d+) /', $photo->provenance, $match)) {
                $library = array_diff($library, [(int) $match[1]]);
            }
        }
        if (! MediaStore::complete($assets)) {
            $needs[] = 'A photograph is missing or damaged. Replace it or ask for the original to be recovered.';
        }
        $counts = DB::table('skus')->where('product_id', $row->id)->pluck('proposed', 'id');
        foreach ($data['variants'] as $i => $sku) {
            $data['variants'][$i]['count'] = $counts->get($sku['id']);
        }
        if (isset($data['price'])) {
            $data['price'] = sprintf('%d.%02d', intdiv($data['price'], 100), $data['price'] % 100);
        }

        return ['id' => $row->id, 'revision' => $row->revision, 'data' => $data, 'needs' => $needs, 'published' => $row->published, 'archived' => (bool) $row->archived,
            'library' => array_values($library), 'permissions' => $permissions,
            'source' => $row->worksheet ? json_decode($row->worksheet, true, flags: JSON_THROW_ON_ERROR) : null,
            'history' => DB::table('editions')->where('product_id', $row->id)->latest('id')->get(['id', 'revision', 'created_at'])];
    }
}
