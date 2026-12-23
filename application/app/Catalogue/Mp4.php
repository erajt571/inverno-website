<?php

declare(strict_types=1);

namespace App\Catalogue;

// Reads one prepared H.264 film (MP4, or the MOV an iPhone writes) and writes a clean copy without
// re-encoding a frame. The copy is built from an allowlist: a new header, then the picture samples of
// the one video track. Sound, location, device, dates, titles, timed metadata, supplemental messages
// and unreferenced bytes are not carried over. The decoder settings and the picture units kept are
// copied as they are, without being decoded. The new header comes first, so playback starts before
// the whole file arrives.
final class Mp4
{
    private const EXPORT = 'Export it as MP4 (H.264), upright, up to 1080 × 1920, then upload again.';

    private const DAMAGED = 'This film is incomplete or damaged. Export it again as MP4 (H.264).';

    // Picture slices, parameter sets, delimiters and end markers. Supplemental messages (6), which can
    // hold free text, and every other unit are left out.
    private const UNITS = [1, 2, 3, 4, 5, 7, 8, 9, 10, 11];

    private const SAMPLES = 2600;

    // A 20 second film holds a few units a frame. Far more would only cost time to read.
    private const PARTS = 65536;

    public readonly string $clean;

    public readonly int $width;

    public readonly int $height;

    public readonly float $duration;

    public function __construct(private readonly string $raw)
    {
        $top = $this->boxes(0, strlen($raw));
        if (isset($top['moof'])) {
            throw new FilmRefused('This film was saved in streaming pieces. '.self::EXPORT);
        }
        $moov = $this->boxes(...$this->one($top, 'moov'));
        if (isset($moov['mvex'])) {
            throw new FilmRefused('This film was saved in streaming pieces. '.self::EXPORT);
        }
        $movie = $this->header('mvhd', $this->one($moov, 'mvhd'), 12);
        $track = null;
        foreach ($moov['trak'] ?? [] as $trak) {
            $boxes = $this->boxes(...$trak);
            $media = $this->boxes(...$this->one($boxes, 'mdia'));
            [$start] = $this->one($media, 'hdlr', 12);
            if (substr($this->raw, $start + 8, 4) === 'vide') {
                if ($track !== null) {
                    throw new FilmRefused('This film holds more than one picture track. '.self::EXPORT);
                }
                $track = [$boxes, $media];
            }
        }
        if ($track === null) {
            throw new FilmRefused('This file has no moving picture. '.self::EXPORT);
        }
        [$boxes, $media] = $track;
        $table = $this->boxes(...$this->one($this->boxes(...$this->one($media, 'minf')), 'stbl'));
        [$entry, $codedWidth, $codedHeight, $units] = $this->entry($this->one($table, 'stsd', 16));
        [$matrix, $turned] = $this->orientation($this->one($boxes, 'tkhd'));
        $this->width = $turned ? $codedHeight : $codedWidth;
        $this->height = $turned ? $codedWidth : $codedHeight;
        if ($this->height < $this->width * 1.25) {
            throw new FilmRefused('The opening film must be upright. Crop it to 9:16 portrait and export it again.');
        }
        if ($this->width < 480) {
            throw new FilmRefused('This film is too small to look sharp. Export it at least 480 pixels wide.');
        }
        if ($this->width > 1080 || $this->height > 2400) {
            throw new FilmRefused('This film is larger than the website needs. Export it at 1080 × 1920 or smaller.');
        }
        $scale = $this->header('mdhd', $this->one($media, 'mdhd'), 12)['scale'];
        $sizes = $this->sizes($table);
        $count = count($sizes);
        $times = $this->runs($table, 'stts', $count);
        $length = 0;
        foreach ($times as [$run, $delta]) {
            $length += $run * $delta;
        }
        $this->duration = $length / $scale;
        if ($this->duration < 1 || $this->duration > 20.5) {
            throw new FilmRefused('Choose a film between 1 and 20 seconds long.');
        }
        $offset = $this->offset($boxes, $movie['scale'], $scale, $length);
        [$samples, $sizes] = $this->samples($this->positions($table, $sizes, $top['mdat'] ?? []), $units);

        $shown = (int) round($this->duration * $movie['scale']);
        $tables = self::box('stsd', pack('N2', 0, 1).$entry)
            .self::box('stts', pack('N2', 0, count($times)).self::pairs($times));
        if (isset($table['ctts'])) {
            $order = $this->runs($table, 'ctts', $count);
            [$start] = $this->one($table, 'ctts', 8);
            $tables .= self::box('ctts', substr($this->raw, $start, 4).pack('N', count($order)).self::pairs($order));
        }
        if (isset($table['stss'])) {
            $tables .= self::box('stss', pack('N', 0).$this->keyframes($this->one($table, 'stss', 8), $count));
        }
        $tables .= self::box('stsc', pack('N5', 0, 1, 1, $count, 1)).self::box('stsz', pack('N3', 0, 0, $count).pack('N*', ...$sizes));
        $file = self::box('ftyp', 'isom'.pack('N', 512).'isomiso2avc1mp41');
        // The one chunk offset depends on the header's length, which it does not change.
        $header = fn (int $at): string => self::box('moov',
            self::box('mvhd', pack('N5', 0, 0, 0, $movie['scale'], $shown).pack('NnnN2', 0x10000, 0x100, 0, 0, 0)
                .pack('N9', 0x10000, 0, 0, 0, 0x10000, 0, 0, 0, 0x40000000).str_repeat("\0", 24).pack('N', 2))
            .self::box('trak',
                self::box('tkhd', pack('N6', 3, 0, 0, 1, 0, $shown).str_repeat("\0", 16).$matrix.pack('N2', $codedWidth << 16, $codedHeight << 16))
                .self::box('edts', self::box('elst', pack('N5', 0, 1, $shown, $offset, 0x10000)))
                .self::box('mdia',
                    self::box('mdhd', pack('N5nn', 0, 0, 0, $scale, $length, 0x55C4, 0))
                    .self::box('hdlr', pack('N2', 0, 0).'vide'.str_repeat("\0", 12)."VideoHandler\0")
                    .self::box('minf',
                        self::box('vmhd', pack('Nn4', 1, 0, 0, 0, 0))
                        .self::box('dinf', self::box('dref', pack('N2', 0, 1).self::box('url ', pack('N', 1))))
                        .self::box('stbl', $tables.self::box('stco', pack('N3', 0, 1, $at)))))));
        $at = strlen($file) + strlen($header(0)) + 8;
        $this->clean = $file.$header($at).self::box('mdat', $samples);
    }

    private static function box(string $type, string $body): string
    {
        return pack('N', strlen($body) + 8).$type.$body;
    }

    /** @param list<array{int,int}> $rows */
    private static function pairs(array $rows): string
    {
        return implode('', array_map(fn (array $row): string => pack('N2', ...$row), $rows));
    }

    private function int(int $at): int
    {
        return (int) unpack('N', $this->raw, $at)[1];
    }

    /** @return array<string,list<array{int,int}>> the body range of each box, by type */
    private function boxes(int $at, int $end): array
    {
        $found = [];
        // A QuickTime list may end with four zero bytes.
        for ($seen = 0; $end - $at >= 8; $at += $size) {
            $size = $this->int($at);
            $head = 8;
            if ($size === 1 && $end - $at >= 16) {
                $size = (int) unpack('J', $this->raw, $at + 8)[1];
                $head = 16;
            } elseif ($size === 0) {
                $size = $end - $at;
            }
            if ($size < $head || $size > $end - $at || ++$seen > 200) {
                throw new FilmRefused(self::DAMAGED);
            }
            $found[substr($this->raw, $at + 4, 4)][] = [$at + $head, $at + $size];
        }

        return $found;
    }

    /** @param array<string,list<array{int,int}>> $boxes
     * @return array{int,int} */
    private function one(array $boxes, string $type, int $least = 0): array
    {
        $found = $boxes[$type] ?? [];
        if (count($found) !== 1 || $found[0][1] - $found[0][0] < $least) {
            throw new FilmRefused(self::DAMAGED);
        }

        return $found[0];
    }

    /** @param array{int,int} $box
     * @return array{scale:int} */
    private function header(string $type, array $box, int $at): array
    {
        [$start, $end] = $box;
        $at = $start + (ord($this->raw[$start] ?? "\0") === 1 ? $at + 8 : $at);
        $scale = $at + 4 <= $end ? $this->int($at) : 0;
        // Durations of a 20 second film then stay inside 32 bits.
        if ($scale < 1 || $scale > 10_000_000) {
            throw new FilmRefused(self::DAMAGED);
        }

        return ['scale' => $scale];
    }

    /** @param array{int,int} $box
     * @return array{string,int,int,int} the clean sample entry, coded width and height, and unit length size */
    private function entry(array $box): array
    {
        [$start, $end] = $box;
        $type = substr($this->raw, $start + 12, 4);
        if (in_array($type, ['hvc1', 'hev1', 'dvh1', 'dvhe'], true)) {
            throw new FilmRefused('This film uses HEVC, which many phones and computers cannot play. On iPhone choose Settings, Camera, Formats, Most Compatible before filming. For an existing clip: '.lcfirst(self::EXPORT));
        }
        if ($type !== 'avc1') {
            throw new FilmRefused('This film is not in H.264 format. '.self::EXPORT);
        }
        $size = $this->int($start + 8);
        if ($this->int($start + 4) !== 1 || $size < 86 || $start + 8 + $size > $end) {
            throw new FilmRefused(self::DAMAGED);
        }
        ['w' => $width, 'h' => $height] = unpack('nw/nh', $this->raw, $start + 40);
        $parts = $this->boxes($start + 94, $start + 8 + $size);
        [$at, $stop] = $this->one($parts, 'avcC', 7);
        $config = substr($this->raw, $at, $stop - $at);
        if (ord($config[0]) !== 1 || strlen($config) > 4096 || (ord($config[5]) & 31) < 1) {
            throw new FilmRefused(self::DAMAGED);
        }
        if (! in_array(ord($config[1]), [66, 77, 100], true) || ord($config[3]) > 51) {
            throw new FilmRefused('This film uses an H.264 setting that phones cannot play, such as 10-bit or HDR. Export it as standard 8-bit MP4 (H.264).');
        }
        $extra = '';
        if (isset($parts['colr'])) {
            [$at, $stop] = $this->one($parts, 'colr', 10);
            // Colour numbers only. An embedded profile, which can carry text, is left out.
            if (in_array(substr($this->raw, $at, 4), ['nclx', 'nclc'], true)) {
                $full = substr($this->raw, $at, 4) === 'nclx' && $stop - $at >= 11 ? $this->raw[$at + 10] : "\0";
                $extra .= self::box('colr', 'nclx'.substr($this->raw, $at + 4, 6).$full);
            }
        }
        if (isset($parts['pasp'])) {
            [$at] = $this->one($parts, 'pasp', 8);
            if ($this->int($at) !== $this->int($at + 4)) {
                throw new FilmRefused('This film has stretched pixels. '.self::EXPORT);
            }
        }

        return [self::box('avc1', pack('Nn2', 0, 0, 1).str_repeat("\0", 16).pack('n2N3n', $width, $height, 0x480000, 0x480000, 0, 1)
            .str_repeat("\0", 32).pack('n2', 24, 0xFFFF).self::box('avcC', $config).$extra), $width, $height, (ord($config[4]) & 3) + 1];
    }

    /** @param array{int,int} $box
     * @return array{string,bool} the display matrix and whether it turns the picture by a quarter */
    private function orientation(array $box): array
    {
        [$start, $end] = $box;
        $at = $start + (ord($this->raw[$start] ?? "\0") === 1 ? 52 : 40);
        if ($at + 44 > $end) {
            throw new FilmRefused(self::DAMAGED);
        }
        $matrix = substr($this->raw, $at, 36);
        ['a' => $a, 'b' => $b, 'c' => $c, 'd' => $d] = unpack('Na/Nb/Nu/Nc/Nd', $matrix);
        $unit = [0x10000, 0xFFFF0000];
        $plain = in_array($a, $unit, true) && in_array($d, $unit, true) && $b === 0 && $c === 0;
        $turned = in_array($b, $unit, true) && in_array($c, $unit, true) && $a === 0 && $d === 0;
        if (! $plain && ! $turned) {
            throw new FilmRefused('This film is tilted or scaled in a way browsers ignore. '.self::EXPORT);
        }

        return [$matrix, $turned];
    }

    /** @param array<string,list<array{int,int}>> $table
     * @return list<int> */
    private function sizes(array $table): array
    {
        [$start, $end] = $this->one($table, 'stsz', 12);
        $fixed = $this->int($start + 4);
        $count = $this->int($start + 8);
        if ($count < 1 || $count > self::SAMPLES || ($fixed === 0 && $end - $start !== 12 + 4 * $count)) {
            throw new FilmRefused($count > self::SAMPLES ? 'Choose a film between 1 and 20 seconds long, at up to 60 frames a second.' : self::DAMAGED);
        }

        return $fixed ? array_fill(0, $count, $fixed) : array_values((array) unpack("N$count", $this->raw, $start + 12));
    }

    /** Run-length pairs that cover every sample exactly.
     * @param array<string,list<array{int,int}>> $table
     * @return list<array{int,int}> */
    private function runs(array $table, string $type, int $samples): array
    {
        [$start, $end] = $this->one($table, $type, 8);
        $count = $this->int($start + 4);
        $rows = [];
        $total = 0;
        if ($count < 1 || $count > $samples || $end - $start !== 8 + 8 * $count) {
            throw new FilmRefused(self::DAMAGED);
        }
        for ($i = 0; $i < $count; $i++) {
            $rows[] = $row = [$this->int($start + 8 + 8 * $i), $this->int($start + 12 + 8 * $i)];
            $total += $row[0];
        }
        if ($total !== $samples) {
            throw new FilmRefused(self::DAMAGED);
        }

        return $rows;
    }

    /** @param array{int,int} $box */
    private function keyframes(array $box, int $samples): string
    {
        [$start, $end] = $box;
        $count = $this->int($start + 4);
        if ($count < 1 || $count > $samples || $end - $start !== 8 + 4 * $count) {
            throw new FilmRefused(self::DAMAGED);
        }
        $last = 0;
        foreach (unpack("N$count", $this->raw, $start + 8) as $number) {
            if ($number <= $last || $number > $samples) {
                throw new FilmRefused(self::DAMAGED);
            }
            $last = $number;
        }

        return substr($this->raw, $start + 4, $end - $start - 4);
    }

    /**
     * Where the picture starts. Reordered frames need a start a frame or two in; a clip trimmed on a phone
     * uses the same list to hide the part cut away, which would still be downloadable, so it is refused.
     *
     * @param  array<string,list<array{int,int}>>  $boxes
     */
    private function offset(array $boxes, int $movieScale, int $scale, int $length): int
    {
        if (! isset($boxes['edts'])) {
            return 0;
        }
        [$start, $end] = $this->one($this->boxes(...$this->one($boxes, 'edts')), 'elst', 8);
        $wide = ord($this->raw[$start]) === 1;
        $size = $wide ? 20 : 12;
        $count = $this->int($start + 4);
        if ($count < 1 || $count > 8 || $end - $start < 8 + $size * $count) {
            throw new FilmRefused(self::DAMAGED);
        }
        $edits = [];
        for ($i = 0; $i < $count; $i++) {
            $at = $start + 8 + $size * $i;
            ['d' => $shown, 't' => $from] = $wide ? unpack('Jd/Jt', $this->raw, $at) : unpack('Nd/Nt', $this->raw, $at);
            // An empty edit only delays the picture against the sound.
            if ($from !== ($wide ? -1 : 0xFFFFFFFF)) {
                $edits[] = [$shown, $from, $this->int($at + $size - 4)];
            }
        }
        if (count($edits) !== 1 || $edits[0][2] !== 0x10000 || $edits[0][1] < 0 || $edits[0][1] > $scale / 4
            || ($edits[0][0] !== 0 && abs($edits[0][0] / $movieScale - $length / $scale) > 0.5)) {
            throw new FilmRefused('This film still contains parts that were trimmed away. '.self::EXPORT);
        }

        return $edits[0][1];
    }

    /** Every sample's place: inside the picture data, and none sharing a byte with another. The copy
     * and the work to make it therefore never grow beyond the file.
     *
     * @param array<string,list<array{int,int}>> $table
     * @param list<int> $sizes
     * @param list<array{int,int}> $data the body range of each mdat box
     * @return list<array{int,int}> */
    private function positions(array $table, array $sizes, array $data): array
    {
        $wide = isset($table['co64']);
        [$start, $end] = $this->one($table, $wide ? 'co64' : 'stco', 8);
        $chunks = $this->int($start + 4);
        [$map, $stop] = $this->one($table, 'stsc', 8);
        $rows = $this->int($map + 4);
        if ($chunks < 1 || $chunks > count($sizes) || $end - $start !== 8 + ($wide ? 8 : 4) * $chunks
            || $rows < 1 || $rows > $chunks || $stop - $map !== 8 + 12 * $rows || $this->int($map + 8) !== 1) {
            throw new FilmRefused(self::DAMAGED);
        }
        $places = [];
        $row = 0;
        for ($chunk = 1; $chunk <= $chunks; $chunk++) {
            if ($row + 1 < $rows && $this->int($map + 8 + 12 * ($row + 1)) === $chunk) {
                $row++;
            }
            $at = $wide ? (int) unpack('J', $this->raw, $start + 8 * $chunk)[1] : $this->int($start + 4 + 4 * $chunk);
            for ($left = $this->int($map + 12 + 12 * $row); $left > 0; $left--) {
                $size = $sizes[count($places)] ?? 0;
                if ($size < 1 || ! array_any($data, fn (array $box): bool => $at >= $box[0] && $at + $size <= $box[1])) {
                    throw new FilmRefused(self::DAMAGED);
                }
                $places[] = [$at, $size];
                $at += $size;
            }
        }
        if (count($places) !== count($sizes)) {
            throw new FilmRefused(self::DAMAGED);
        }
        $ordered = $places;
        sort($ordered);
        $end = 0;
        foreach ($ordered as [$at, $size]) {
            if ($at < $end) {
                throw new FilmRefused(self::DAMAGED);
            }
            $end = $at + $size;
        }

        return $places;
    }

    /** The picture samples, each checked unit by unit, with only the allowed units kept.
     * @param list<array{int,int}> $places
     * @return array{string,list<int>} */
    private function samples(array $places, int $prefix): array
    {
        $body = '';
        $sizes = [];
        $parts = 0;
        foreach ($places as $i => [$at, $size]) {
            $end = $at + $size;
            $sample = '';
            $picture = false;
            while ($at < $end) {
                $length = 0;
                for ($byte = 0; $byte < $prefix && $at + $byte < $end; $byte++) {
                    $length = $length << 8 | ord($this->raw[$at + $byte]);
                }
                if ($length < 1 || $at + $prefix + $length > $end || ++$parts > self::PARTS) {
                    throw new FilmRefused(self::DAMAGED);
                }
                $unit = ord($this->raw[$at + $prefix]) & 31;
                if (in_array($unit, self::UNITS, true)) {
                    $sample .= substr($this->raw, $at, $prefix + $length);
                    // The first frame must stand on its own.
                    $picture = $picture || $unit === 5 || ($i > 0 && $unit === 1);
                }
                $at += $prefix + $length;
            }
            if (! $picture) {
                throw new FilmRefused(self::DAMAGED);
            }
            $body .= $sample;
            $sizes[] = strlen($sample);
        }

        return [$body, $sizes];
    }
}
