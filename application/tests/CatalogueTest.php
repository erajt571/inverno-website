<?php

namespace Tests;

use App\Catalogue\Catalogue;
use App\Catalogue\Piece;
use App\Catalogue\Worksheet;
use App\Integrity\Operation;
use App\Inventory\Inventory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CatalogueTest extends AppTestCase
{
    use DatabaseTransactions;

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

    public function test_reimport_updates_only_the_proposal_for_a_counted_set(): void
    {
        $rows = explode("\n", $this->sample());
        $rows[6] .= 'Set';
        $text = implode("\n", $rows);
        $sheet = new Worksheet;
        $this->transfer($text, Worksheet::digest($sheet->preview($text)));
        DB::table('users')->insertOrIgnore(['id' => 1]);
        $sku = DB::table('skus')->where('product_id', DB::table('products')->where('source', 'P01')->value('id'))->where('proposed', 7)->firstOrFail();
        StockFixture::initialize($sku->product_id, $sku->id, 2);
        $changed = str_replace('Rose S=7', 'Rose S=88', $text);
        self::assertSame(1, $this->transfer($changed, Worksheet::digest($sheet->preview($changed))));
        self::assertSame(88, DB::table('skus')->find($sku->id)->proposed);
        self::assertSame(2, Inventory::balances([$sku->id])[$sku->id]->physical);
        self::assertSame(1, DB::table('stock_events')->where('sku_id', $sku->id)->count());
    }

    private function transfer(string $text, string $hash): int
    {
        return (int) (new Operation)->run('fixture', 'import', random_bytes(32), $text, fn ($id) => (string) (new Worksheet)->apply($text, $hash, $id)['saved']);
    }

    public function test_worksheet_preview_is_non_mutating_and_import_is_conditional(): void
    {
        $products = DB::table('products')->count();
        $skus = DB::table('skus')->count();
        $stock = DB::table('verified_stock')->count();
        $text = $this->sample();
        $sheet = new Worksheet;
        $folders = $sheet->preview('');
        self::assertCount(2, $folders);
        self::assertSame([], $folders[0]['data']['variants']);
        self::assertNull($folders[1]['data']['price']);
        $preview = $sheet->preview($text);
        self::assertCount(12, $preview);
        self::assertSame($products, DB::table('products')->count());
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
        self::assertSame($stock, DB::table('verified_stock')->count());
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
        self::assertSame($skus + 3, DB::table('skus')->count());
    }

    public function test_multiline_prefill_keeps_unclear_charts_and_counts_separate(): void
    {
        $rows = explode("\n", $this->sample());
        $stock = DB::table('verified_stock')->count();
        foreach ([5, 26, 68, 110, 194] as $n) {
            $rows[$n + 1] .= $n === 26 ? 'Set' : 'Single';
            $rows[$n + 6] .= 'S, M';
            $rows[$n + 7] .= "\"S: Waist 23–26; Front length 21.50\nM: Waist 24 - 28; Length unknown\"";
            $rows[$n + 8] .= 'body (inches)';
        }
        $rows[13] = "Measurement basis\tDisplay garment size only, size measurement given in garment size";
        $rows[16] = "Material / fabric composition\tSample yarn";
        $rows[17] = "Care instructions\tLight wash";
        $rows[18] = "Fit / product details\tCheck this?";
        $rows[33] = "Size chart measurements\t\"Outer wear (Top)\nS: Chest 30–35; Back length 20.5\n\nInner wear (Cami)\nS: Chest 26; Waist 22–24\"";
        $rows[97] = "Measurement basis\tM=3";
        $rows[132] .= 'Ambiguous';
        $text = implode("\n", $rows);
        $sheet = new Worksheet;
        $preview = $sheet->preview($text);
        $one = $preview[0]['data'];
        self::assertSame('single', $one['kind']);
        self::assertSame('garment', $one['basis']);
        self::assertSame("Material — Sample yarn\nCare — Light wash", $one['description']);
        self::assertSame(['23–26', '21.50', '24–28'], array_column($one['chart'], 'value'));
        self::assertStringContainsString('B13', implode(' ', $preview[0]['worksheet']['issues']));
        self::assertStringContainsString('unknown', $preview[0]['worksheet']['fields']['B13']['value']);
        $set = $preview[1]['data'];
        self::assertSame('set', $set['kind']);
        self::assertSame('body', $set['basis']);
        self::assertSame(['Outer wear (Top)', 'Outer wear (Top)', 'Inner wear (Cami)', 'Inner wear (Cami)'], array_column($set['chart'], 'part'));
        self::assertSame([], $set['variants']);
        self::assertFalse($set['verified']);
        foreach ([3, 5, 9] as $i) {
            self::assertSame([], $preview[$i]['data']['chart']);
            self::assertCount(3, $preview[$i]['worksheet']['suggested']);
        }
        self::assertNull($preview[4]['data']['basis']);
        self::assertNull($preview[6]['data']['kind']);
        self::assertSame(12, $this->transfer($text, Worksheet::digest($preview)));
        self::assertSame(0, $this->transfer($text, Worksheet::digest($sheet->preview($text))));
        $stored = (new Catalogue)->editor(DB::table('products')->where('source', 'P02')->firstOrFail());
        self::assertSame($set['chart'], $stored['data']['chart']);
        self::assertSame($stock, DB::table('verified_stock')->count());
    }

    public function test_only_unambiguous_registered_pending_photos_prefill_the_corresponding_folder(): void
    {
        DB::beginTransaction();
        try {
            $photo = ['id' => hash('sha256', 'fixture 201'), 'provenance' => 'edition-ii:201 example', 'rights' => 'pending', 'bytes' => 1, 'source_hash' => hash('sha256', 'example'), 'formats' => '[]'];
            DB::table('media')->insert($photo);
            $sheet = new Worksheet;
            $preview = $sheet->preview('');
            self::assertSame([['asset' => $photo['id'], 'colour' => null, 'alt' => null]], $preview[0]['data']['gallery']);
            self::assertSame([], $preview[1]['data']['gallery']);
            self::assertFalse($preview[0]['data']['verified']);
            DB::table('media')->insert(['id' => hash('sha256', 'ambiguous 201')] + $photo);
            self::assertSame([], $sheet->preview('')[0]['data']['gallery']);
        } finally {
            DB::rollBack();
        }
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
