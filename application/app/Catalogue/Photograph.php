<?php

declare(strict_types=1);

namespace App\Catalogue;

use Illuminate\Support\Facades\DB;

final class Photograph
{
    /** @param array<string,string> $files */
    private function __construct(private string $original, private array $files) {}

    public static function prepare(string $raw, string $mime): self
    {
        abort_if(strlen($raw) > 8 * 1024 * 1024, 413);
        $info = @getimagesizefromstring($raw);
        abort_unless($info && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && $info['mime'] === $mime, 415);
        [$w,$h] = $info;
        abort_if(min($w, $h) < 320 || max($w, $h) > 6500 || $w * $h > 13000000 || max($w, $h) > min($w, $h) * 4, 422);
        if ($mime === 'image/jpeg') {
            abort_unless(str_ends_with($raw, "\xff\xd9"), 422);
        }
        if ($mime === 'image/png') {
            abort_unless(str_ends_with($raw, "IEND\xaeB\x60\x82") && ! str_contains($raw, 'acTL'), 422);
        }
        if ($mime === 'image/webp') {
            abort_if(str_contains($raw, 'ANIM'), 422);
        }
        $src = @imagecreatefromstring($raw);
        abort_unless($src !== false, 422);
        if ($mime === 'image/jpeg' && str_contains($raw, "Exif\0\0")) {
            abort_unless(function_exists('exif_read_data'), 415);
            $stream = fopen('php://memory', 'w+');
            if (! $stream) {
                abort(500);
            }
            fwrite($stream, $raw);
            rewind($stream);
            $exif = @exif_read_data($stream, 'IFD0');
            fclose($stream);
            $orientation = $exif['Orientation'] ?? 1;
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imageflip($src, IMG_FLIP_HORIZONTAL);
            }
            $angle = match ($orientation) {
                3,4 => 180,5,8 => 90,6,7 => -90,default => 0
            };
            if ($angle) {
                $src = imagerotate($src, $angle, 0) ?: abort(422);
            }
        }
        $files = [];
        $w = imagesx($src);
        $h = imagesy($src);
        foreach (array_unique([320, 480, 640, 960, 1280, 1600, min(2400, $w)]) as $width) {
            if ($width > $w) {
                continue;
            }
            $height = (int) round($width * $h / $w);
            if ($height > 3200) {
                continue;
            }
            $im = imagecreatetruecolor($width, $height);
            imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
            imagecopyresampled($im, $src, 0, 0, 0, 0, $width, $height, $w, $h);
            foreach (['jpg', 'webp'] as $ext) {
                ob_start();
                try {
                    $ok = $ext === 'jpg' ? imagejpeg($im, null, 88) : imagewebp($im, null, 86);
                    $body = (string) ob_get_contents();
                } finally {
                    ob_end_clean();
                }
                $check = @getimagesizefromstring($body);
                abort_unless($ok && $check && $check[0] === $width && $check[1] === $height, 422);
                $files[$width.'.'.$ext] = $body;
            }
            unset($im);
        }
        abort_unless(count($files) > 0, 422);

        return new self($raw, $files);
    }

    /** @template T
     * @param \Closure():T $commit
     * @return T */
    public function staged(\Closure $commit): mixed
    {
        return MediaStore::exclusive(function () use ($commit) {
            $created = [];
            try {
                foreach (['original' => $this->original] + $this->files as $name => $body) {
                    $digest = hash('sha256', $body);
                    if (! file_exists(MediaStore::path($digest))) {
                        $created[$digest] = true;
                    }
                    $this->objects[$name] = ['digest' => MediaStore::put($body), 'length' => strlen($body)];
                }

                return $commit();
            } finally {
                $this->objects = [];
                // If commit status is ambiguous, leave objects in place for the offline audit.
                foreach (array_keys($created) as $digest) {
                    if (! DB::table('media_files')->where('digest', $digest)->exists() && ! DB::table('studio_films')->where('id', $digest)->exists() && is_file(MediaStore::path($digest))) {
                        unlink(MediaStore::path($digest));
                    }
                }
            }
        });
    }

    /** @var array<string,array{digest:string,length:int}> */
    private array $objects = [];

    public function persist(string $provenance = 'Owner upload · permission confirmed', string $rights = 'approved'): string
    {
        if (! $this->objects || ! DB::transactionLevel()) {
            throw new \LogicException('Persist the staged media in one transaction.');
        }
        $hash = $this->objects['original']['digest'];
        $id = hash('sha256', $provenance.$rights.$hash.json_encode(array_map(fn ($file) => hash('sha256', $file), $this->files), JSON_THROW_ON_ERROR));
        if (DB::table('media')->where('id', $id)->exists()) {
            return $id;
        }
        $bytes = strlen($this->original) + array_sum(array_map('strlen', $this->files));
        abort_if(DB::table('media')->where('bytes', '>', 0)->count() >= 1000 || DB::table('media')->sum('bytes') + $bytes > 2147483648, 413);
        DB::table('media')->insert(['id' => $id, 'source_hash' => $hash, 'rights' => $rights, 'provenance' => $provenance, 'bytes' => $bytes, 'formats' => json_encode(array_keys($this->files), JSON_THROW_ON_ERROR)]);
        $records = [];
        foreach ($this->objects as $file => $metadata) {
            $records[] = ['media_id' => $id, 'file' => $file] + $metadata;
        }
        DB::table('media_files')->insert($records);

        return $id;
    }
}
