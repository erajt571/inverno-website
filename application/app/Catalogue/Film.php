<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Identity\OwnerAccess;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Throwable;

final class Film
{
    public const MAX = 33554432;

    public const WIDTHS = [480, 720, 1080];

    // Accept only a bounded local container into private quarantine. The
    // original is never a playable route, even in Studio.
    public static function inspect(string $raw, string $type): void
    {
        abort_if(strlen($raw) > self::MAX, 413);
        abort_unless(in_array($type, ['video/mp4', 'video/quicktime'], true) && strlen($raw) >= 32 &&
            substr($raw, 4, 4) === 'ftyp' && in_array(substr($raw, 8, 4), ['isom', 'iso2', 'mp41', 'mp42', 'avc1', 'qt  ', 'M4V '], true)
            && in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($raw), ['video/mp4', 'video/quicktime', 'video/x-m4v'], true), 415);
    }

    public static function enqueue(string $id, int $bytes, string $op, int $epoch): void
    {
        $row = DB::table('studio_films')->where('id', $id)->lockForUpdate()->first();
        if ($row) {
            abort_unless($row->status !== 'failed', 409);

            return;
        }
        abort_if(DB::table('studio_films')->count() >= 40, 413);
        DB::table('studio_films')->insert(compact('id', 'bytes', 'epoch') + ['operation_id' => $op, 'status' => 'queued', 'updated_at' => now()]);
    }

    /** @return array<int,array{digest:string,length:int}> */
    public static function verified(string $id): array
    {
        $row = DB::table('studio_films')->where('id', $id)->where('status', 'ready')->first();
        abort_unless($row && MediaStore::intact($row->id, $row->bytes), 422);
        $files = json_decode($row->files, true, flags: JSON_THROW_ON_ERROR);
        foreach (self::WIDTHS as $width) {
            $file = $files[$width] ?? null;
            abort_unless(is_array($file) && is_string($file['digest'] ?? null) && $file['digest'] !== $id && is_int($file['length'] ?? null) && MediaStore::intact($file['digest'], $file['length']), 422);
        }

        abort_unless(count($files) === count(self::WIDTHS), 422);

        return $files;
    }

    public static function decision(string $id): ?object
    {
        return DB::table('film_rights')->where('film', $id)->latest('id')->first();
    }

    // OwnerWrite serializes decisions and publication under the current owner lock.
    public static function decide(string $id, int $previous, bool $approved, string $operation, int $epoch): void
    {
        abort_unless(DB::table('studio_films')->where('id', $id)->where('status', 'ready')->lockForUpdate()->first() !== null, 422);
        $last = self::decision($id);
        abort_unless(($last->id ?? 0) === $previous && (bool) ($last->approved ?? false) !== $approved, 409);
        if ($approved) {
            self::verified($id);
        }
        DB::table('film_rights')->insert(['film' => $id, 'operation_id' => $operation, 'actor' => 1,
            'epoch' => $epoch, 'approved' => $approved, 'created_at' => now()->format('Y-m-d H:i:s.u')]);
    }

    /** @return array<int,array{digest:string,length:int}> */
    public static function playable(string $id, bool $private): array
    {
        try {
            $files = self::verified($id);
        } catch (HttpExceptionInterface|\JsonException|\RuntimeException) {
            return [];
        }
        if ($private) {
            return $files;
        }
        // Recheck the live pointer and latest decision together after hashing.
        $allowed = DB::table('site_state as s')->join('site_editions as e', 'e.version', 's.published')
            ->join('film_rights as r', 'r.id', 'e.film_approval')
            ->where('s.id', 1)->where('r.film', $id)->where('r.approved', true)
            ->whereRaw('r.id=(SELECT MAX(id) FROM film_rights WHERE film=r.film)')->exists();

        return $allowed ? $files : [];
    }

    /** @return list<string> */
    public static function retained(): array
    {
        $hashes = [];
        foreach (DB::table('studio_films')->get() as $film) {
            $hashes[] = $film->id;
            abort_unless(MediaStore::intact($film->id, $film->bytes), 409);
            if ($film->status === 'ready') {
                foreach (self::verified($film->id) as $file) {
                    $hashes[] = $file['digest'];
                }
            }
        }

        return $hashes;
    }

    // Short database lease only. No stock, owner or media lock while decoding.
    private static function claim(): ?object
    {
        return DB::transaction(function () {
            $row = DB::table('studio_films')->where('status', 'queued')
                ->orWhere(fn ($q) => $q->where('status', 'processing')->where('updated_at', '<', now()->subMinutes(10)))
                ->orderBy('updated_at')->lockForUpdate()->first();
            if (! $row) {
                return null;
            }
            if ($row->attempt - $row->cycle_start >= 3) {
                DB::table('studio_films')->where('id', $row->id)->update(['status' => 'failed', 'updated_at' => now()]);
                $row->status = 'failed';

                return $row;
            }
            DB::table('studio_films')->where('id', $row->id)->update(['attempt' => ++$row->attempt, 'status' => 'processing', 'updated_at' => now()]);

            return $row;
        }, 3);
    }

    public static function work(): bool
    {
        $row = self::claim();
        if ($row?->status === 'failed') {
            return true;
        }
        if (! $row) {
            return false;
        }
        $lease = fn () => DB::table('studio_films')->where('id', $row->id)->where('attempt', $row->attempt)->where('status', 'processing')->where('updated_at', '>=', now()->subMinutes(10));
        try {
            abort_unless(DB::table('users')->where('id', 1)->where('epoch', $row->epoch)->exists(), 403);
            abort_unless(MediaStore::intact($row->id, $row->bytes), 422);
            $clips = self::convert(MediaStore::path($row->id));
            MediaStore::exclusive(function () use ($clips, $lease, $row) {
                abort_unless($lease()->exists(), 409);
                $files = [];
                foreach ($clips as $width => $body) {
                    $files[$width] = ['digest' => MediaStore::put($body), 'length' => strlen($body)];
                }
                DB::transaction(function () use ($row, $lease, $files) {
                    (new OwnerAccess)->lockOwner($row->epoch);
                    abort_unless($lease()->update(['status' => 'ready', 'files' => json_encode($files, JSON_THROW_ON_ERROR), 'updated_at' => now()]) === 1, 409);
                }, 3);
            });
        } catch (Throwable) {
            $lease()->update(['status' => 'failed', 'updated_at' => now()]);
        }

        return true;
    }

    /** @return array<int,string> */
    private static function convert(string $path): array
    {
        $input = ['-v', 'error', '-max_alloc', '67108864', '-protocol_whitelist', 'file', '-f', 'mov', '-enable_drefs', '0'];
        $probe = new Process(['ffprobe', ...$input, '-select_streams', 'v:0', '-show_entries', 'stream=codec_name,width,height,duration', '-of', 'json', $path]);
        $probe->setTimeout(12)->mustRun();
        $stream = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR)['streams'][0] ?? abort(422);
        abort_unless(in_array($stream['codec_name'], ['h264', 'hevc'], true) && min($stream['width'], $stream['height']) >= 320
            && max($stream['width'], $stream['height']) <= 4096 && $stream['width'] * $stream['height'] <= 9000000
            && is_numeric($stream['duration'] ?? null) && $stream['duration'] >= 1 && $stream['duration'] <= 20, 422);
        $clips = [];
        foreach (self::WIDTHS as $width) {
            $target = tempnam(sys_get_temp_dir(), 'iv-film-');
            abort_unless($target, 500);
            try {
                $height = 2 * (int) round($width * 8 / 9);
                $process = new Process(['ffmpeg', '-nostdin', '-y', '-xerror', ...$input, '-threads', '2', '-i', $path,
                    '-map', '0:v:0', '-an', '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1', '-t', '20',
                    '-vf', "fps=24,scale=$width:$height:force_original_aspect_ratio=increase,crop=$width:$height,setsar=1",
                    '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-preset', 'veryfast', '-threads', '2', '-crf', '23', '-fs', '8388608', '-movflags', '+faststart', '-f', 'mp4', $target]);
                $process->setTimeout(75)->disableOutput()->mustRun();
                $size = filesize($target);
                abort_unless($size && $size < 8388608, 422);
                $check = new Process(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name,width,height,duration,pix_fmt', '-of', 'json', $target]);
                $check->setTimeout(10)->mustRun();
                $streams = json_decode($check->getOutput(), true, flags: JSON_THROW_ON_ERROR)['streams'];
                abort_unless(count($streams) === 1 && $streams[0]['codec_name'] === 'h264' && $streams[0]['pix_fmt'] === 'yuv420p'
                    && $streams[0]['width'] === $width && $streams[0]['height'] === $height
                    && abs((float) $streams[0]['duration'] - (float) $stream['duration']) < 0.15, 422);
                $clips[$width] = file_get_contents($target) ?: abort(422);
            } finally {
                unlink($target);
            }
        }

        return $clips;
    }
}
