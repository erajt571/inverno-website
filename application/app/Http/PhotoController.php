<?php

namespace App\Http;

use App\Catalogue\MediaStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class PhotoController
{
    public function __invoke(Request $request, string $asset, string $file): BinaryFileResponse
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $asset) && preg_match('/\A\d{3,4}\.(webp|jpg)\z/', $file), 404);
        $query = DB::table('media_files as f')->where('f.media_id', $asset)->where('f.file', $file);
        if (! $request->routeIs('studio.photo')) {
            $query->join('media as m', 'm.id', '=', 'f.media_id')->where('m.rights', 'approved')
                ->join('edition_media as em', 'em.media_id', '=', 'm.id')
                ->join('products as p', 'p.published', '=', 'em.edition_id');
        }
        $object = $query->first(['f.digest', 'f.length']);
        abort_unless($object && MediaStore::intact($object->digest, $object->length), 404);

        return response()->file(MediaStore::path($object->digest), ['Content-Type' => str_ends_with($file, '.jpg') ? 'image/jpeg' : 'image/webp']);
    }
}
