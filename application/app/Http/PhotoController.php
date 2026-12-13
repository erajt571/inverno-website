<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class PhotoController
{
    public function __invoke(Request $request, string $asset, string $file): Response
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $asset) && preg_match('/\A\d{3,4}\.(webp|jpg)\z/', $file), 404);
        if (! $request->routeIs('studio.photo')) {
            abort_unless(DB::table('edition_media')->join('products', 'products.published', '=', 'edition_media.edition_id')->where('media_id', $asset)->exists(), 404);
        }
        $bytes = DB::table('media_files')->where(['media_id' => $asset, 'file' => $file])->value('body');
        abort_unless(is_string($bytes), 404);

        return response($bytes, 200, ['Content-Type' => str_ends_with($file, '.jpg') ? 'image/jpeg' : 'image/webp', 'Content-Length' => strlen($bytes)]);
    }
}
