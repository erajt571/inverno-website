<?php

declare(strict_types=1);

namespace App\Catalogue;

use Illuminate\Support\Facades\DB;

final class Worksheet
{
    private const CHECKS = [
        1 => ['B15 — Stock rows are candidates only. Verify the combinations.'],
        2 => ['B37 — Confirm whether Teracotta green means one or several colours.'],
        4 => ['B79 — Check Teracotta green before entering these colours.', 'B86 — Part of the chart is obscured.'],
        5 => ['B98 — Counts in the measurement field. Check missing M and unspecified colour.'],
        6 => ['B121 — Sizes only. Check colour.', 'B128 — Confirm the POLO chart applies.'],
        7 => ['B141 — Possible counts in combinations. B142 has no confirmed count.'],
        8 => ['B159 / B163 — XS–L chart and S–XL stock differ.'],
        10 => ['B212 — Confirm the POLO chart applies.'],
    ];

    /** @return list<array<string,mixed>> */
    public function preview(string $text): array
    {
        abort_if(strlen($text) > 60000 || ! mb_check_encoding($text, 'UTF-8'), 422);
        $file = fopen('php://memory', 'w+');
        if (! $file) {
            abort(500);
        }
        fwrite($file, $text);
        rewind($file);
        $rows = [];
        while (($row = fgetcsv($file, separator: "\t", escape: '')) !== false) {
            abort_if(count($row) > 3 || count($rows) >= 460, 422);
            $rows[] = $row;
        }
        fclose($file);
        $result = [];
        foreach ($text === '' ? [] : range(1, 10) as $index) {
            $start = 5 + 21 * ($index - 1);
            $code = sprintf('P%02d', $index);
            abort_unless(preg_match('/^'.$code.'\s+[—-]\s+(.+)$/u', trim($rows[$start - 1][0] ?? ''), $match), 422);
            $fields = [];
            foreach ([1 => 'Product name', 2 => 'Category', 4 => 'Regular price', 8 => 'Size chart measurements', 9 => 'Measurement basis', 10 => 'Sellable size', 11 => 'Starting stock', 17 => 'Source folder'] as $offset => $label) {
                abort_unless(str_starts_with(trim($rows[$start + $offset - 1][0] ?? ''), $label), 422);
            }
            for ($i = $start; $i < $start + 19; $i++) {
                $fields['B'.($i + 1)] = ['label' => $rows[$i][0] ?? '', 'value' => $rows[$i][1] ?? '', 'note' => $rows[$i][2] ?? ''];
            }
            $value = fn (int $offset) => trim($fields['B'.($start + $offset)]['value']);
            $issues = self::CHECKS[$index] ?? [];
            $price = $value(4);
            if ($price !== '' && Piece::price($price) === null) {
                $issues[] = 'B'.($start + 4).' — Check the price.';
                $price = '';
            }
            $name = $value(1) ?: $match[1];
            $variants = $this->counts($value(11), 'B'.($start + 11), $issues);
            $facts = WorksheetFacts::read($start, $fields, $issues);
            $suggested = [];
            if (in_array($index, [4, 6, 10], true)) {
                $suggested = $facts['chart'];
                $facts['chart'] = [];
            }
            $result[] = $this->candidate($code, $name, $fields, $issues, $value(2), $price, $variants, $facts, $suggested);
        }
        foreach (['Crochet', 'Multicolour Crewneck'] as $name) {
            $result[] = $this->candidate('folder:'.$name, $name, [], ['Folder only. Verify all facts.']);
        }

        return $result;
    }

    /** @param list<string> $issues
     * @return list<array<string,mixed>> */
    private function counts(string $cell, string $ref, array &$issues): array
    {
        $colour = null;
        $seen = [];
        $out = [];
        foreach (preg_split('/[;,\r\n]+/u', $cell) ?: [] as $raw) {
            if (trim($raw) === '') {
                continue;
            }
            if (! preg_match('/^(?:(.{1,40}?)\s+)?(XXS|XS|S|M|L|XL|XXL|XXXL)\s*=\s*(\d{0,6})$/iu', trim($raw), $m) ||
            preg_match('/teracotta\s+green|[=+\/&]/iu', $m[1])) {
                $issues[] = $ref.' — Check ambiguous or malformed colour and quantity entries. No rows transferred from this cell.';

                return [];
            }
            if ($m[1] !== '') {
                $colour = trim($m[1]);
            }
            $key = Piece::combination($m[2], $colour, null);
            if (isset($seen[$key]) || count($out) >= 100) {
                $issues[] = $ref.' — Duplicate or excessive combinations. Check the whole cell.';

                return [];
            }
            $seen[$key] = true;
            $out[] = ['size' => strtoupper($m[2]), 'colour' => $colour, 'count' => $m[3] === '' ? null : (int) $m[3]];
        }

        return $out;
    }

    /** @param array<string,mixed> $fields
     * @param list<string> $issues
     * @param list<array<string,mixed>> $variants
     * @param array<string,mixed> $facts
     * @param list<array<string,mixed>> $suggested
     * @return array<string,mixed> */
    private function candidate(string $source, string $name, array $fields, array $issues, string $category = '', string $price = '', array $variants = [], array $facts = [], array $suggested = []): array
    {
        $old = DB::table('products')->where('source', $source)->first();
        $gallery = EditionLibrary::candidates($source);
        $worksheet = compact('fields', 'issues', 'name', 'suggested', 'gallery');
        $json = json_encode($worksheet, JSON_THROW_ON_ERROR);
        $status = ! $old ? 'new' : ($old->worksheet === $json ? 'unchanged' : ($old->edited ? 'protected' : 'update'));
        $data = Piece::validate($facts + ['name' => $name, 'category' => $category ?: null, 'price' => $price === '' ? null : $price, 'verified' => false, 'variants' => $variants, 'chart' => [], 'gallery' => $gallery]);

        return compact('source', 'worksheet', 'status', 'data') + ['revision' => $old->revision ?? 0];
    }

    /** @return array{saved:int} */
    public function apply(string $text, string $fingerprint, string $op): array
    {
        $preview = $this->preview($text);
        abort_unless(hash_equals(self::digest($preview), $fingerprint), 409);
        $service = new Catalogue;
        $saved = 0;
        foreach ($preview as $entry) {
            if (! in_array($entry['status'], ['new', 'update'], true)) {
                continue;
            }
            $source = $entry['source'];
            $old = DB::table('products')->where('source', $source)->lockForUpdate()->first();
            abort_if(($old->revision ?? 0) !== $entry['revision'] || $old?->edited, 409);
            $service->save($entry['data'], $op, $old, $source, json_encode($entry['worksheet'], JSON_THROW_ON_ERROR), 'import');
            $saved++;
        }

        return ['saved' => $saved];
    }

    /** @param list<array<string,mixed>> $preview */
    public static function digest(array $preview): string
    {
        return hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR));
    }
}
