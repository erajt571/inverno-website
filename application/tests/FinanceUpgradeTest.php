<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\Ledger;
use App\Finance\SettlementQueue;
use App\Orders\Lifecycle;
use App\Orders\Zone;
use App\Pricing\Offers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

final class FinanceUpgradeTest extends OrderTestCase
{
    #[Group('finance-upgrade')]
    public function test_populated_offline_rebuild_and_partial_ddl_refusals(): void
    {
        $migration = require database_path('migrations/2026_12_14_000014_finance.php');
        $quote = $this->orders->quote($this->manual, $this->items, Zone::Inside);
        $ref = $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($quote), Zone::Inside)->reference;
        $flow = new Lifecycle;
        $edit = ['action' => 'edit', 'version' => 2, 'revision' => 1, 'reference' => $ref, 'zone' => 'outside', 'items' => $this->items];
        $flow->perform($this->manual, random_bytes(32), $edit + ['agreed' => true,
            'fingerprint' => $flow->preview($this->manual, $edit)['proposal']['fingerprint']]);
        $header = ['revision' => 2, 'reference' => $ref];
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'pack', 'version' => 3, 'checked' => true]);
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'dispatch', 'version' => 4, 'tracking' => 'TEST', 'handed_over' => true]);
        $other = $this->orders->submit($this->web, random_bytes(32), $this->body($this->orders->quote($this->web, $this->items)));
        $flow->perform($this->manual, random_bytes(32), ['reference' => $other->reference, 'revision' => 1, 'version' => 1, 'action' => 'cancel']);

        $overrides = require database_path('migrations/2026_12_15_000020_promotional_overrides.php');
        $overrides->down();
        $advanced = require database_path('migrations/2026_12_15_000019_advanced_pricing.php');
        $advanced->down();
        $pricing = require database_path('migrations/2026_12_15_000018_pricing.php');
        DB::statement('DROP TRIGGER net_terms');
        $history = fn () => array_map(fn ($table) => DB::table($table)->get()->all(),
            ['orders', 'order_revisions', 'order_lines', 'order_seals', 'parcels', 'order_events', 'stock_events', 'operations']);
        $before = $history();
        $rows = fn () => DB::table('financial_events')->orderBy('order_id')->orderBy('entry')->get()->all();
        $expected = $rows();
        // Recreate the populated P3 schema only in this isolated, pre-payment group.
        self::assertFalse(DB::table('financial_events')->whereNotIn('kind', ['terms', 'parcel', 'cancel'])->exists());
        self::assertFalse(DB::table('outbox')->where('topic', 'like', 'finance.%')->exists());
        $cases = require database_path('migrations/2026_12_15_000016_after_sales.php');
        $delivery = require database_path('migrations/2026_12_14_000015_delivery.php');
        $cases->down();
        $delivery->down();
        Schema::drop('financial_events');
        $migration->up();
        self::assertEquals($expected, $rows());
        $parcel = DB::table('orders')->where('reference', $ref)->sole();
        self::assertSame([127000, 131000, 131000], DB::table('financial_events')->where('order_id', $parcel->id)
            ->orderBy('entry')->pluck('amount')->all());

        DB::statement('DROP TRIGGER finance_DELETE');
        DB::table('financial_events')->where('order_id', $parcel->id)->where('entry', 3)->delete();
        $migration->up();
        $migration->up();
        self::assertEquals($expected, $rows());
        self::assertCount(3, DB::select("SHOW TRIGGERS WHERE `Table`='financial_events'"));
        DB::statement('DROP TRIGGER finance_UPDATE');
        DB::unprepared('CREATE TRIGGER finance_UPDATE BEFORE UPDATE ON financial_events FOR EACH ROW SET @dummy=1');
        try {
            $migration->up();
            self::fail('Unexpected trigger accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('financial trigger', $e->getMessage());
        }
        DB::statement('DROP TRIGGER finance_UPDATE');
        $record = DB::table('financial_events')->where('order_id', $parcel->id)->where('entry', 1);
        $record->update(['amount' => 1]);
        $this->denied(409, fn () => $migration->up());
        $record->update(['amount' => 127000]);
        DB::statement('ALTER TABLE financial_events MODIFY actor VARCHAR(33) NOT NULL');
        try {
            $migration->up();
            self::fail('Wrong column accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('definition', $e->getMessage());
        }
        DB::statement('ALTER TABLE financial_events MODIFY actor VARCHAR(32) NOT NULL');
        $migration->up();
        try {
            $migration->down();
            self::fail('Destructive downgrade');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('discard financial history', $e->getMessage());
        }
        self::assertEquals($expected, $rows());
        self::assertEquals($before, $history());
        $delivery->up();
        // Exercise another offline transition with actual P4A payment history.
        $cases->up();
        $third = $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($quote), Zone::Inside)->reference;
        $header = ['revision' => 1, 'reference' => $third];
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'receipt', 'amount' => 12345,
            'version' => 2, 'finance' => 0, 'method' => 'bank', 'verified' => true]);
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'pack', 'version' => 2, 'finance' => 1, 'checked' => true]);
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'dispatch', 'version' => 3,
            'finance' => 1, 'tracking' => 'TEST2', 'handed_over' => true, 'exact_agreed' => true]);
        $expected = $rows();
        $before = $history();
        $cases->down();
        $delivery->down();
        self::assertFalse(Schema::hasTable('parcel_reports'));
        $delivery->up();
        DB::statement('DROP TRIGGER report_DELETE');
        $delivery->up();
        $delivery->up();
        self::assertCount(3, DB::select("SHOW TRIGGERS WHERE `Table`='parcel_reports'"));
        DB::statement('ALTER TABLE parcel_reports MODIFY state VARCHAR(13) NOT NULL');
        try {
            $delivery->up();
            self::fail('Altered parcel definition accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('schema', $e->getMessage());
        }
        DB::statement('ALTER TABLE parcel_reports MODIFY state VARCHAR(12) NOT NULL');
        DB::statement('DROP TRIGGER report_UPDATE');
        DB::unprepared('CREATE TRIGGER report_UPDATE BEFORE UPDATE ON parcel_reports FOR EACH ROW SET @dummy=1');
        try {
            $delivery->up();
            self::fail('Invalid report guard accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('trigger', $e->getMessage());
        }
        DB::statement('DROP TRIGGER report_UPDATE');
        $delivery->up();
        self::assertEquals($expected, $rows());
        self::assertEquals($before, $history());
        $cases->up();
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'collection', 'version' => 4,
            'finance' => 1, 'amount' => 114655, 'verified' => true]);
        $cases->down();
        try {
            $delivery->down();
            self::fail('Destructive downgrade');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Preserve delivery', $e->getMessage());
        }
        $b1 = fn () => [$rows(), DB::table('parcel_reports')->orderBy('order_id')->orderBy('entry')->get()->all(), $history()];
        $frozen = $b1();
        self::assertFalse(Schema::hasTable('replacement_holds'));
        $cases->up();
        DB::statement('DROP TRIGGER task_DELETE');
        Schema::drop('replacement_holds');
        $cases->up();
        $cases->up();
        self::assertCount(3, DB::select("SHOW TRIGGERS WHERE `Table`='case_tasks'"));
        DB::statement('ALTER TABLE case_tasks MODIFY stage VARCHAR(17) NOT NULL');
        try {
            $cases->up();
            self::fail('Unexpected case definition accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('case_tasks', $error->getMessage());
        }
        DB::statement('ALTER TABLE case_tasks MODIFY stage VARCHAR(16) NOT NULL');
        DB::statement('DROP TRIGGER hold_INSERT');
        DB::unprepared('CREATE TRIGGER hold_INSERT BEFORE INSERT ON replacement_holds FOR EACH ROW SET @dummy=1');
        try {
            $cases->up();
            self::fail('Unexpected hold trigger accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('trigger', $error->getMessage());
        }
        DB::statement('DROP TRIGGER hold_INSERT');
        $cases->up();
        self::assertEquals($frozen, $b1());
        $redx = require database_path('migrations/2026_12_15_000017_redx.php');
        $redx->down();
        $redx->up();
        DB::statement('DROP TRIGGER redx_entries_UPDATE');
        $redx->up();
        $redx->up();
        self::assertCount(3, DB::select("SHOW TRIGGERS WHERE `Table`='redx_entries'"));
        self::assertContains(114655, array_column(SettlementQueue::page()['shipments'], 'remaining'));
        self::assertEquals($frozen, $b1());
        $pricing->up();
        $pricing->down();
        $pricing->up();
        $pricing->up();
        self::assertEquals($frozen, $b1());
        DB::statement('DROP TRIGGER net_seal');
        DB::unprepared('CREATE TRIGGER net_seal BEFORE INSERT ON order_seals FOR EACH ROW SET @dummy=1');
        try {
            $pricing->up();
            self::fail('Unexpected net guard accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('net_seal', $e->getMessage());
        }
        DB::statement('DROP TRIGGER net_seal');
        $pricing->up();

        // Populate a live P4D bdt-net-v2 order on migration 018 before upgrading to 019.
        $legacyOffer = OfferFixture::publish($this->manual, $this->sku, ['name' => 'Legacy 10%', 'type' => 'percent', 'value' => 1000]);
        $v2Quote = $this->orders->quote($this->manual, $this->items, Zone::Inside);
        self::assertSame('bdt-net-v2', $v2Quote->terms['pricing_version']);
        $v2Ref = $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($v2Quote), Zone::Inside)->reference;
        $v2Order = DB::table('orders')->where('reference', $v2Ref)->sole();
        $v2SummaryBefore = Ledger::read($v2Order)->summary();
        $beforeV3 = [$rows(), DB::table('parcel_reports')->orderBy('order_id')->orderBy('entry')->get()->all(), $history(), DB::table('offer_versions')->orderBy('campaign')->orderBy('version')->get()->all()];

        // Upgrade populated historical gross-v1 + bdt-net-v2 database to migration 019.
        $advanced->up();
        $advanced->down();
        $advanced->up();
        $advanced->up();
        self::assertEquals($beforeV3, [$rows(), DB::table('parcel_reports')->orderBy('order_id')->orderBy('entry')->get()->all(), $history(), DB::table('offer_versions')->orderBy('campaign')->orderBy('version')->get()->all()]);
        self::assertSame($v2SummaryBefore, Ledger::read($v2Order)->summary());

        // Partial DDL / altered schema & trigger refusals on migration 019.
        DB::statement('DROP TRIGGER net_seal');
        DB::unprepared('CREATE TRIGGER net_seal BEFORE INSERT ON order_seals FOR EACH ROW SET @dummy=1');
        try {
            $advanced->up();
            self::fail('Unexpected v3 net_seal accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('net_seal', $e->getMessage());
        }
        DB::statement('DROP TRIGGER net_seal');
        $advanced->up();

        DB::statement('ALTER TABLE offer_compatibilities MODIFY digest CHAR(65) NOT NULL');
        try {
            $advanced->up();
            self::fail('Altered offer_compatibilities accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('offer_compatibilities', $e->getMessage());
        }
        DB::statement('ALTER TABLE offer_compatibilities MODIFY digest CHAR(64) NOT NULL');
        DB::statement('DROP TRIGGER offer_compat_delete');
        DB::unprepared('CREATE TRIGGER offer_compat_delete BEFORE DELETE ON offer_compatibilities FOR EACH ROW SET @dummy=1');
        try {
            $advanced->up();
            self::fail('Altered offer_compat_delete accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('offer_compat_delete', $e->getMessage());
        }
        DB::statement('DROP TRIGGER offer_compat_delete');
        $advanced->up();

        // Once advanced compatibility or bdt-net-v3 history exists, downgrade must refuse.
        config(['commerce.advanced_promotions' => true]);
        try {
            Offers::setCompatibility($this->manual, random_bytes(32), []);
            try {
                $advanced->down();
                self::fail('Destructive advanced downgrade accepted');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Preserve advanced pricing history', $e->getMessage());
            }

            // Populate a live bdt-net-v3 order on migration 019 before upgrading to 020.
            $v3Sku = $this->piece(119000, 10);
            $bogoDraft = Offers::changeAdvanced($this->manual, random_bytes(32), [
                'action' => 'draft',
                'rule' => [
                    'name' => 'Upgrade BOGO',
                    'type' => 'bxgy',
                    'reward_type' => 'percent',
                    'value' => 5000,
                    'buy_quantity' => 1,
                    'get_quantity' => 1,
                    'max_repetitions' => 1,
                    'qualifier' => ['skus' => [$v3Sku]],
                    'reward' => ['skus' => [$v3Sku]],
                ],
            ]);
            $v3Items = [['sku' => $v3Sku, 'quantity' => 2]];
            $review = Offers::preview($this->manual, ['items' => $v3Items, 'zone' => 'inside'] + $bogoDraft);
            $bogoLive = Offers::changeAdvanced($this->manual, random_bytes(32), [
                'action' => 'publish',
                'reviewed' => true,
                'fingerprint' => $review['fingerprint'],
                'items' => $v3Items,
                'zone' => 'inside',
            ] + $bogoDraft);
            $v3Quote = $this->orders->quote($this->manual, $v3Items, Zone::Inside);
            self::assertSame('bdt-net-v3', $v3Quote->terms['pricing_version']);
            $v3Ref = $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($v3Quote, ['items' => $v3Items]), Zone::Inside)->reference;
            $v3Order = DB::table('orders')->where('reference', $v3Ref)->sole();
            $v3SummaryBefore = Ledger::read($v3Order)->summary();
            $beforeV4 = [$rows(), DB::table('parcel_reports')->orderBy('order_id')->orderBy('entry')->get()->all(), $history(), DB::table('offer_versions')->orderBy('campaign')->orderBy('version')->get()->all()];

            // Upgrade populated gross-v1 + bdt-net-v2 + bdt-net-v3 database from 019 to 020.
            $overrides->up();
            $overrides->down();
            $overrides->up();
            $overrides->up();
            self::assertEquals($beforeV4, [$rows(), DB::table('parcel_reports')->orderBy('order_id')->orderBy('entry')->get()->all(), $history(), DB::table('offer_versions')->orderBy('campaign')->orderBy('version')->get()->all()]);
            self::assertSame($v2SummaryBefore, Ledger::read($v2Order)->summary());
            self::assertSame($v3SummaryBefore, Ledger::read($v3Order)->summary());

            // Partial trigger refusal on migration 020.
            DB::statement('DROP TRIGGER net_seal');
            DB::unprepared('CREATE TRIGGER net_seal BEFORE INSERT ON order_seals FOR EACH ROW SET @dummy=1');
            try {
                $overrides->up();
                self::fail('Unexpected v4 net_seal accepted');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('net_seal', $e->getMessage());
            }
            DB::statement('DROP TRIGGER net_seal');
            $overrides->up();

            // Populate a bdt-net-v4 override order and verify downgrade refuses to discard override history.
            $v4Items = [['sku' => $v3Sku, 'quantity' => 1]];
            $ovInput = ['mode' => 'discretionary', 'discount' => 20000, 'reason_code' => 'loyalty_goodwill'];
            $v4Quote = $this->orders->quote($this->manual, $v4Items, Zone::Inside, '', $ovInput);
            self::assertSame('bdt-net-v4', $v4Quote->terms['pricing_version']);
            $v4Ref = $this->orders->createConfirmed(
                $this->manual,
                random_bytes(32),
                $this->body($v4Quote, [
                    'items' => $v4Items,
                    'override' => $ovInput + ['customer_agreed' => true, 'higher_payable_agreed' => false, 'delivery_benefit_loss_agreed' => false],
                ]),
                Zone::Inside,
            )->reference;
            $v4Order = DB::table('orders')->where('reference', $v4Ref)->sole();
            self::assertSame(107000, Ledger::read($v4Order)->summary()['total']);
            try {
                $overrides->down();
                self::fail('Destructive override downgrade accepted');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Preserve promotional override history', $e->getMessage());
            }

            Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'end'] + $bogoLive);
            Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $legacyOffer);
        } finally {
            config(['commerce.advanced_promotions' => false]);
        }
    }
}
