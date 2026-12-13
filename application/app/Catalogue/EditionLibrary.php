<?php

declare(strict_types=1);

namespace App\Catalogue;

final class EditionLibrary
{
    // Private source identities, independent of slugs, editor labels and sellable combinations.
    private const GALLERIES = [
        'P01' => [58, 57, 55, 56], 'P02' => [321, 68, 323, 322, 66, 324, 62, 69], 'P03' => [73, 74, 75, 76],
        'P04' => [320, 87, 82, 83, 79, 80], 'P05' => [117, 118], 'P06' => [121, 119, 120],
        'P07' => [129, 124, 125], 'P08' => [148, 151, 152, 153], 'P09' => [154, 155, 156], 'P10' => [160, 158, 159],
        'folder:Crochet' => [201, 301, 302, 303, 204, 304, 305, 306],
        'folder:Multicolour Crewneck' => [310, 311, 312, 314, 313, 202],
    ];

    /** @return list<int> */
    public static function frames(?string $source): array
    {
        if (! is_file(storage_path('app/prepared/sources.json'))) {
            return [];
        }

        return self::GALLERIES[$source] ?? [];
    }

    /** @return array{Photograph,string,string} */
    public static function prepare(int $ref): array
    {
        $path = storage_path('app/prepared/');
        abort_unless(is_file($path.'sources.json') && in_array($ref, array_merge(...array_values(self::GALLERIES)), true), 404);
        $sources = json_decode((string) file_get_contents($path.'sources.json'), true, flags: JSON_THROW_ON_ERROR);
        $record = $sources[$ref] ?? abort(404);
        $raw = (string) file_get_contents($path.$ref);
        abort_unless(hash_equals($record['prepared'], hash('sha256', $raw)), 422);
        $rights = ($record['rights'] ?? 'pending') === 'approved' ? 'approved' : 'pending';

        return [Photograph::prepare($raw, $ref === 202 ? 'image/webp' : 'image/jpeg'), "edition-ii:$ref ".$record['source'].' '.$record['review'], $rights];
    }
}
