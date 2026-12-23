<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\Mp4;

/**
 * Synthetic film containers with a complete, valid structure and random picture bytes. They exercise
 * reading, cleaning, storage and rights. They are not decodable video.
 */
final class Clip
{
    /** @param array<string,mixed> $with */
    public static function make(array $with = []): string
    {
        $with += ['width' => 480, 'height' => 854, 'seconds' => 2, 'rate' => 10, 'codec' => 'avc1', 'profile' => 66, 'level' => 30,
            'payload' => 0, 'private' => null, 'sound' => false, 'turned' => false, 'from' => 0, 'shown' => null, 'fragments' => false,
            'tracks' => 1, 'fast' => false, 'spacing' => [1, 1], 'brand' => 'isom',
            // Hostile shapes: every sample on the first one's bytes, data outside mdat, very many tiny units.
            'aliased' => false, 'holder' => 'mdat', 'units' => 0];
        $count = (int) round($with['seconds'] * $with['rate']);
        $secret = $with['private'];
        $samples = [];
        for ($i = 0; $i < $count; $i++) {
            $body = random_bytes(24).($i === 0 ? str_repeat(random_bytes(64), intdiv($with['payload'], 64)).str_repeat("\x55", $with['payload'] % 64) : '');
            $sample = $i === 0 ? str_repeat(pack('N', 1)."\x09", $with['units']) : '';
            if ($secret !== null) {
                // Supplemental message: free text, as some encoders write it.
                $note = "\x06\x05".chr(16 + strlen($secret)).random_bytes(16).$secret;
                $sample .= pack('N', strlen($note)).$note;
            }
            $sample .= pack('N', strlen($body) + 1).($i === 0 ? "\x65" : "\x41").$body;
            $samples[] = $sample;
        }
        $config = "\x01".chr($with['profile'])."\x00".chr($with['level'])."\xff\xe1".pack('n', 4)."\x67\x42\x00\x1e\x01".pack('n', 3)."\x68\xce\x38";
        $entry = self::box($with['codec'], str_repeat("\0", 6).pack('n', 1).str_repeat("\0", 16).pack('n2N3n', $with['width'], $with['height'], 0x480000, 0x480000, 0, 1)
            .str_pad($secret === null ? '' : chr(min(31, strlen($secret))).substr($secret, 0, 31), 32, "\0").pack('n2', 24, 0xFFFF)
            .self::box($with['codec'] === 'avc1' ? 'avcC' : 'hvcC', $config).self::box('pasp', pack('N2', ...$with['spacing'])));
        $sizes = $with['aliased'] ? array_fill(0, $count, strlen($samples[0])) : array_map(strlen(...), $samples);
        $track = function (string $kind, int $at) use ($with, $entry, $count, $sizes): string {
            $matrix = $with['turned'] && $kind === 'vide'
                ? pack('N9', 0, 0x10000, 0, 0xFFFF0000, 0, 0, $with['height'] << 16, 0, 0x40000000)
                : pack('N9', 0x10000, 0, 0, 0, 0x10000, 0, 0, 0, 0x40000000);
            $ticks = intdiv(1000, $with['rate']);
            $length = $count * $ticks;
            $tables = self::box('stsd', pack('N2', 0, 1).($kind === 'vide' ? $entry : self::box('mp4a', str_repeat("\0", 28))))
                .self::box('stts', pack('N4', 0, 1, $count, $ticks)).self::box('stss', pack('N3', 0, 1, 1))
                .self::box('stsc', pack('N5', 0, 1, 1, $with['aliased'] ? 1 : $count, 1)).self::box('stsz', pack('N3', 0, 0, $count).pack('N*', ...$sizes))
                .self::box('stco', $with['aliased'] ? pack('N2', 0, $count).str_repeat(pack('N', $at), $count) : pack('N3', 0, 1, $at));

            return self::box('trak', self::box('tkhd', pack('N6', 3, 0, 0, 1, 0, $length).str_repeat("\0", 16).$matrix.pack('N2', $with['width'] << 16, $with['height'] << 16))
                .self::box('edts', self::box('elst', pack('N5', 0, 1, $with['shown'] ?? $length, $with['from'], 0x10000)))
                .self::box('mdia', self::box('mdhd', pack('N5nn', 0, 3000000000, 3000000000, 1000, $length, 0x55C4, 0))
                    .self::box('hdlr', pack('N2', 0, 0).$kind.str_repeat("\0", 12)."Handler\0")
                    .self::box('minf', self::box('stbl', $tables))));
        };
        $private = $secret === null ? '' : self::box('udta', self::box("\xA9xyz", $secret)).self::box('meta', $secret);
        $header = fn (int $at): string => self::box('moov', self::box('mvhd', pack('N5', 0, 3000000000, 3000000000, 1000, $count * intdiv(1000, $with['rate'])).str_repeat("\0", 80))
            .str_repeat($track('vide', $at), $with['tracks']).($with['sound'] ? $track('soun', $at) : '').$private.($with['fragments'] ? self::box('mvex', '') : ''));
        $file = self::box('ftyp', $with['brand'].pack('N', 0).$with['brand']).($secret === null ? '' : self::box('free', $secret));
        $data = self::box($with['holder'], implode('', $samples).($secret ?? '')).($with['holder'] === 'mdat' ? '' : self::box('mdat', str_repeat("\0", 4096)));

        return $with['fast']
            ? $file.$header(strlen($file) + strlen($header(0)) + 8).$data
            : $file.$data.$header(strlen($file) + 8);
    }

    /** A film Studio stores byte for byte: already clean, and exactly this long. */
    public static function clean(int $bytes = 4096): string
    {
        $least = strlen((new Mp4(self::make()))->clean);

        return (new Mp4(self::make(['payload' => $bytes - $least])))->clean;
    }

    public static function box(string $type, string $body): string
    {
        return pack('N', strlen($body) + 8).$type.$body;
    }
}
