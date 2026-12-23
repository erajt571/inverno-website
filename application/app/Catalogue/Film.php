<?php

declare(strict_types=1);

namespace App\Catalogue;

use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class Film
{
    // One prepared file, already small enough for a phone to stream. Nothing is re-encoded here.
    public const MAX = 8388608;

    // Every kept size of every film counts, and films are never deleted.
    public const LIMIT = 120;

    public const WIDTHS = [480, 720, 1080];

    /** The clean copy of one prepared upload, or a refusal that tells the owner what to do. */
    public static function inspect(string $raw, string $type): Mp4
    {
        abort_if(strlen($raw) > self::MAX, 413);
        abort_unless(in_array($type, ['video/mp4', 'video/quicktime'], true) && strlen($raw) >= 32 &&
            substr($raw, 4, 4) === 'ftyp' && in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($raw), ['video/mp4', 'video/quicktime', 'video/x-m4v'], true), 415);

        $film = new Mp4($raw);
        // The new header can be longer than the one it replaces.
        if (strlen($film->clean) > self::MAX) {
            throw new FilmRefused('This film is too large once prepared. Export it at a lower quality, under 8 MB.');
        }

        return $film;
    }

    /**
     * The film a clean copy makes, on its own or as another size of an earlier film. A film is immutable:
     * its id is the digest of its list of files, so another size makes another film with its own permission.
     *
     * @return array{id:string, list:string}
     */
    public static function plan(Mp4 $film, ?string $earlier): array
    {
        $files = $earlier === null ? [] : self::verified($earlier);
        $width = $film->width <= 600 ? 480 : ($film->width <= 900 ? 720 : 1080);
        $digest = hash('sha256', $film->clean);
        if (isset($files[$width]) && $files[$width]['digest'] !== $digest) {
            throw new FilmRefused("This film already has a size close to $width wide. Choose a different size, or upload it as a new film.");
        }
        foreach ($files as $file) {
            if (abs(($file['seconds'] ?? $film->duration) - $film->duration) > 0.25) {
                throw new FilmRefused('This clip is not the same length as the film. Every size must be the same film.');
            }
        }
        $files[$width] = ['digest' => $digest, 'length' => strlen($film->clean), 'seconds' => round($film->duration, 3)];
        ksort($files);
        $list = json_encode($files, JSON_THROW_ON_ERROR);

        return ['id' => hash('sha256', $list), 'list' => $list];
    }

    public static function add(string $id, string $list, string $op, int $epoch): void
    {
        if (DB::table('studio_films')->where('id', $id)->lockForUpdate()->exists()) {
            return;
        }
        if (DB::table('studio_films')->count() >= self::LIMIT) {
            throw new FilmRefused('Studio already holds '.self::LIMIT.' films. Choose one of them, or ask your technical helper.');
        }
        DB::table('studio_films')->insert(['id' => $id, 'bytes' => strlen($list), 'epoch' => $epoch, 'operation_id' => $op,
            'status' => 'ready', 'files' => $list, 'updated_at' => now()]);
    }

    /** @return array<int,array{digest:string,length:int,seconds?:float}> */
    public static function verified(string $id): array
    {
        $row = DB::table('studio_films')->where('id', $id)->where('status', 'ready')->first();
        abort_unless($row && MediaStore::intact($row->id, $row->bytes), 422);
        $files = json_decode($row->files, true, flags: JSON_THROW_ON_ERROR);
        abort_unless(is_array($files) && $files !== [] && array_diff(array_keys($files), self::WIDTHS) === [], 422);
        foreach ($files as $file) {
            abort_unless(is_array($file) && is_string($file['digest'] ?? null) && $file['digest'] !== $id && is_int($file['length'] ?? null) && MediaStore::intact($file['digest'], $file['length']), 422);
        }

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
}
