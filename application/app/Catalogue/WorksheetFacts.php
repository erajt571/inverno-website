<?php

declare(strict_types=1);

namespace App\Catalogue;

final class WorksheetFacts
{
    /** @param array<string,array{label:string,value:string,note:string}> $fields
     * @param list<string> $issues
     * @return array<string,mixed> */
    public static function read(int $start, array $fields, array &$issues): array
    {
        $cell = fn (int $i) => trim($fields['B'.($start + $i)]['value']);
        $kind = match (Piece::key($cell(2))) {
            'single' => 'single','set','packed set','factory-packed set' => 'set',default => null
        };
        if (! $kind) {
            $issues[] = 'B'.($start + 2).' — Select single or packed set.';
        }
        $basis = match (Piece::key($cell(9))) {
            'body','body measurements','body size','body (inches)' => 'body',
            'garment','garment measurements','garment size','garment (inches)','display garment size only, size measurement given in garment size' => 'garment',
            default => null
        };
        if (! $basis) {
            $issues[] = 'B'.($start + 9).' — Confirm whether the measurements describe the body or garment.';
        }
        $facts = [];
        foreach ([12 => 'Material', 13 => 'Care', 14 => 'Fit'] as $i => $label) {
            $field = $fields['B'.($start + $i)];
            $text = $cell($i);
            if ($text === '') {
                continue;
            }
            if (! str_starts_with($field['label'], $label) || preg_match('/^(?:[=+@]|n\/a$|tbd$|unknown$)|\?/i', $text) || mb_strlen($text) > 570) {
                $issues[] = 'B'.($start + $i).' — Check this note before using it in the description.';

                continue;
            }
            $facts[] = $label.' — '.$text;
        }
        $chart = self::chart($cell(8), $cell(7), $kind, 'B'.($start + 8), $issues);

        return ['kind' => $kind, 'basis' => $basis, 'chart' => $chart, 'description' => $facts ? implode("\n", $facts) : null];
    }

    /** Read explicit inch values only. Chart rows never create a variant or a count.
     * @param list<string> $issues
     * @return list<array<string,string|null>> */
    private static function chart(string $text, string $sizes, ?string $kind, string $cell, array &$issues): array
    {
        if ($text === '') {
            return [];
        }
        $declared = array_map('trim', explode(',', strtoupper($sizes)));
        $part = null;
        $result = [];
        $seen = [];
        $invalid = false;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! str_contains($line, ':')) {
                $part = null;
                if ($kind === 'set' && preg_match('/\A(?:outer wear|inner wear|cardigan|pant[s]?|top|bottom|trousers|cami|skirt)(?: \([\pL -]+\))?\z/iu', $line) && mb_strlen($line) <= 40) {
                    $part = $line;
                } else {
                    $invalid = true;
                }

                continue;
            }
            [$size,$values] = explode(':', $line, 2);
            $size = strtoupper(trim($size));
            if (($kind === 'set' && $part === null) || ! preg_match('/\A(?:XXS|XS|S|M|L|XL|XXL|XXXL|ONE SIZE|FREE SIZE)\z/', $size) || ($sizes !== '' && ! in_array($size, $declared, true))) {
                $invalid = true;

                continue;
            }
            foreach (explode(';', $values) as $pair) {
                if (! preg_match('/\A([\pL][\pL .\/-]{0,59}?)\s+(\d{1,3}(?:\.\d{1,3})?)(?:\s*[-–]\s*(\d{1,3}(?:\.\d{1,3})?))?(?:\s*(?:"|inches|in))?\z/iu', trim($pair), $m)
                    || $m[2] <= 0 || (isset($m[3]) && $m[3] < $m[2])) {
                    $invalid = true;

                    continue;
                }
                $label = trim($m[1]);
                $key = Piece::key($part).'|'.$size.'|'.Piece::key($label);
                if (isset($seen[$key])) {
                    unset($result[$key]);
                    $invalid = true;

                    continue;
                }
                $seen[$key] = true;
                $value = $m[2].(isset($m[3]) ? '–'.$m[3] : '');
                $result[$key] = compact('part', 'size', 'label', 'value');
            }
        }
        if (count($result) > 140) {
            $invalid = true;
            $result = [];
        }
        if ($invalid) {
            $issues[] = $cell.' — Some chart entries could not be matched. Check the original before verifying.';
        }

        return array_values($result);
    }
}
