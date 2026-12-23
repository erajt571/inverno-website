<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\FilmRefused;
use App\Catalogue\Mp4;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Prepared films are cleaned in PHP. Nothing here needs FFmpeg, a worker or the database.
final class FilmTest extends TestCase
{
    public function test_the_clean_copy_keeps_the_picture_and_nothing_else(): void
    {
        $private = '+23.8103+090.4125/ iPhone of a private person';
        foreach ([false, true] as $fast) {
            $raw = Clip::make(['private' => $private, 'sound' => true, 'fast' => $fast]);
            self::assertStringContainsString($private, $raw);
            $film = new Mp4($raw);
            self::assertSame([480, 854, 2.0], [$film->width, $film->height, $film->duration]);
            foreach ([$private, substr($private, 0, 12), 'soun', 'mp4a', 'udta', 'meta', 'free', pack('N', 3000000000)] as $gone) {
                self::assertStringNotContainsString($gone, $film->clean, $gone);
            }
            // Every picture unit is kept byte for byte, in order.
            $without = Clip::make(['fast' => $fast]);
            self::assertSame(strlen((new Mp4($without))->clean), strlen($film->clean));
            preg_match('/\x00\x00\x00\x19\x65.{24}/s', $raw, $first);
            self::assertStringContainsString($first[0], $film->clean);
            // Playback can start before the file has arrived.
            self::assertLessThan(strpos($film->clean, 'mdat'), strpos($film->clean, 'moov'));
            self::assertSame($film->clean, (new Mp4($film->clean))->clean, 'Cleaning again changes nothing.');
        }
    }

    public function test_an_upright_phone_recording_is_accepted_with_its_quarter_turn(): void
    {
        $film = new Mp4(Clip::make(['width' => 1920, 'height' => 1080, 'turned' => true, 'brand' => 'qt  ', 'profile' => 100]));
        self::assertSame([1080, 1920], [$film->width, $film->height]);
        self::assertSame([1080, 1920], [(new Mp4($film->clean))->width, (new Mp4($film->clean))->height]);
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function unusable(): array
    {
        return [
            'iPhone High Efficiency' => [['codec' => 'hvc1'], 'Most Compatible'],
            'another codec' => [['codec' => 'vp09'], 'not in H.264'],
            '10-bit' => [['profile' => 110], '8-bit'],
            'streaming pieces' => [['fragments' => true], 'streaming pieces'],
            'landscape' => [['width' => 1080, 'height' => 608], 'upright'],
            'square' => [['width' => 720, 'height' => 720], 'upright'],
            'too small' => [['width' => 360, 'height' => 640], 'at least 480'],
            'too large' => [['width' => 2160, 'height' => 3840], '1080 × 1920'],
            'too short' => [['seconds' => 0.5], 'between 1 and 20 seconds'],
            'too long' => [['seconds' => 21], 'between 1 and 20 seconds'],
            'hidden trimmed start' => [['from' => 900, 'shown' => 1100], 'trimmed'],
            'hidden trimmed end' => [['shown' => 1000], 'trimmed'],
            'two pictures' => [['tracks' => 2], 'more than one'],
            'sound only' => [['tracks' => 0, 'sound' => true], 'no moving picture'],
            'stretched' => [['spacing' => [4, 3]], 'stretched'],
            'picture outside the picture data' => [['holder' => 'free'], 'incomplete or damaged'],
            'samples sharing bytes' => [['aliased' => true], 'incomplete or damaged'],
            'very many tiny units' => [['units' => 70000], 'incomplete or damaged'],
        ];
    }

    /** @param array<string,mixed> $with */
    #[DataProvider('unusable')]
    public function test_an_unusable_film_is_refused_with_what_to_do(array $with, string $says): void
    {
        $this->expectException(FilmRefused::class);
        $this->expectExceptionMessage($says);
        new Mp4(Clip::make($with));
    }

    // 200 samples that all name the same 2 MB would otherwise become a 400 MB copy.
    public function test_a_file_that_names_its_bytes_many_times_is_refused_without_building_them(): void
    {
        $raw = Clip::make(['aliased' => true, 'payload' => 2 * 1048576, 'seconds' => 20]);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            new Mp4($raw);
            self::fail('Samples sharing bytes were accepted.');
        } catch (FilmRefused) {
            self::assertLessThan(1048576, memory_get_peak_usage() - $before);
        }
    }

    public function test_damage_anywhere_is_a_refusal_and_never_an_error_or_a_leak(): void
    {
        $private = 'PRIVATE-LOCATION';
        $raw = Clip::make(['private' => $private, 'sound' => true]);
        $refused = 0;
        set_error_handler(fn (int $level, string $message) => throw new \ErrorException($message));
        try {
            $try = function (string $bytes) use (&$refused, $private): void {
                try {
                    self::assertStringNotContainsString($private, (new Mp4($bytes))->clean);
                } catch (FilmRefused) {
                    $refused++;
                }
            };
            for ($cut = 0; $cut < strlen($raw); $cut += 7) {
                $try(substr($raw, 0, $cut));
            }
            self::assertSame((int) ceil(strlen($raw) / 7), $refused, 'Every shortened file is refused.');
            // Only the header can mislead the reader. Every byte of it, with the values most likely to.
            for ($at = (int) strpos($raw, 'moov') - 4; $at < strlen($raw); $at++) {
                foreach (["\0", "\1", "\x7f", "\xff"] as $byte) {
                    $try(substr_replace($raw, $byte, $at, 1));
                }
            }
        } finally {
            restore_error_handler();
        }
    }
}
