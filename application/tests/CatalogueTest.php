<?php

namespace Tests;

use App\Catalogue\Catalogue;
use App\Catalogue\Piece;
use App\Catalogue\Worksheet;
use App\Integrity\Operation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CatalogueTest extends AppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('products')->update(['published' => null]);
        foreach (['catalogue_events', 'edition_media', 'editions', 'verified_stock', 'skus', 'products'] as $table) {
            DB::table($table)->delete();
        }
    }

    private function sample(): string
    {
        $rows = array_fill(0, 214, '');
        foreach (range(1, 10) as $n) {
            $i = 4 + ($n - 1) * 21;
            $rows[$i] = sprintf('P%02d — Sample %d', $n, $n);
            foreach ([1 => 'Product name', 2 => 'Category', 4 => 'Regular price', 8 => 'Size chart measurements', 9 => 'Measurement basis', 10 => 'Sellable size', 11 => 'Starting stock', 17 => 'Source folder'] as $offset => $label) {
                $rows[$i + $offset] = $label."\t";
            }
        }
        $rows[8] .= '1299.09';
        $rows[15] .= 'Blue M=0; XL=, Rose S=7';
        $rows[36] .= 'Teracotta green M=4';
        $rows[57] .= 'Rose M=-4';
        $rows[71] .= '12.123';

        return implode("\n", $rows);
    }

    private function transfer(string $text, string $hash): int
    {
        return (int) (new Operation)->run('fixture', 'import', random_bytes(32), $text, fn ($id) => (string) (new Worksheet)->apply($text, $hash, $id)['saved']);
    }

    public function test_worksheet_preview_is_non_mutating_and_import_is_conditional(): void
    {
        $text = $this->sample();
        $sheet = new Worksheet;
        $folders = $sheet->preview('');
        self::assertCount(2, $folders);
        self::assertSame([], $folders[0]['data']['variants']);
        self::assertNull($folders[1]['data']['price']);
        $preview = $sheet->preview($text);
        self::assertCount(12, $preview);
        self::assertSame(0, DB::table('products')->count());
        self::assertSame(129909, $preview[0]['data']['price']);
        self::assertSame([0, null, 7], array_column($preview[0]['data']['variants'], 'count'));
        foreach ([1, 2, 3, 4, 5, 6, 7, 9] as $i) {
            self::assertNotEmpty($preview[$i]['worksheet']['issues']);
        }
        self::assertNull($preview[3]['data']['price']);
        self::assertSame([], $preview[1]['data']['variants']);
        self::assertSame('Crochet', $preview[10]['data']['name']);
        self::assertSame('Multicolour Crewneck', $preview[11]['data']['name']);
        self::assertNull($preview[11]['data']['price']);
        self::assertSame(12, $this->transfer($text, Worksheet::digest($preview)));
        self::assertSame(0, $this->transfer($text, Worksheet::digest($sheet->preview($text))));
        self::assertSame(0, DB::table('verified_stock')->count());
        $row = DB::table('products')->where('source', 'P01')->firstOrFail();
        $catalogue = new Catalogue;
        $data = $catalogue->editor($row)['data'];
        $original = $data['variants'][0]['id'];
        $changed = str_replace('1299.09', '22', $text);
        $hash = Worksheet::digest($sheet->preview($changed));
        $data['name'] = 'Edited';
        $data['variants'] = array_reverse($data['variants']);
        (new Operation)->run('fixture', 'save', random_bytes(32), 'save', fn ($id) => (string) $catalogue->save(Piece::validate($data), $id, $row));
        try {
            $this->transfer($changed, $hash);
            self::fail();
        } catch (HttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        self::assertSame('protected', $sheet->preview($changed)[0]['status']);
        $edited = $catalogue->editor(DB::table('products')->find($row->id))['data'];
        self::assertSame('Edited', $edited['name']);
        self::assertSame($original, $edited['variants'][2]['id']);
        self::assertSame(3, DB::table('skus')->count());
    }

    public function test_single_set_and_duplicate_combinations(): void
    {
        $data = ['name' => 'Pair', 'verified' => false, 'kind' => 'set', 'variants' => [[]], 'gallery' => [], 'chart' => []];
        self::assertCount(1, Piece::validate($data)['variants']);
        $data['variants'] = [['size' => 'M', 'colour' => 'Wine'], ['size' => 'm', 'colour' => 'wine']];
        $this->expectException(HttpException::class);
        Piece::validate($data);
    }
}
