<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Offline MariaDB 11.4. A report is the immutable parcel source of exactly
    // one financial entry. Keep the original operation uniqueness and FK.
    private const REPORTS = <<<'SQL'
CREATE TABLE `parcel_reports` (
  `order_id` bigint(20) unsigned NOT NULL,
  `entry` int(10) unsigned NOT NULL,
  `parcel` char(64) NOT NULL,
  `operation_id` char(64) NOT NULL,
  `kind` varchar(12) NOT NULL,
  `amount` bigint(20) DEFAULT NULL,
  `details` longtext NOT NULL,
  `state` varchar(12) NOT NULL,
  `returning_units` int(10) unsigned NOT NULL,
  `missing_units` int(10) unsigned NOT NULL,
  `gross` bigint(20) DEFAULT NULL,
  `expected` bigint(20) NOT NULL,
  `due` bigint(20) NOT NULL,
  `created_at` datetime(6) NOT NULL,
  PRIMARY KEY (`order_id`,`entry`),
  UNIQUE KEY `report_operation` (`operation_id`),
  KEY `report_parcel` (`parcel`,`entry`),
  KEY `report_state` (`state`,`order_id`),
  CONSTRAINT `report_operation` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `report_parcel` FOREIGN KEY (`parcel`) REFERENCES `parcels` (`operation_id`),
  CONSTRAINT `report_kind` CHECK (`kind` in ('outcome','collection','receipt','refund','reverse') and json_valid(`details`) and `state` in ('pending','delivered','partial','failed')),
  CONSTRAINT `report_values` CHECK (`entry` > 1 and `expected` >= 0 and `due` >= 0 and (`gross` is null or `gross` >= 0) and (`amount` is not null and `amount` >= 0 or `kind` = 'collection' and `amount` is null))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const SOURCE = <<<'SQL'
BEGIN
    IF NOT EXISTS (SELECT 1 FROM parcels t JOIN orders o ON o.id=t.order_id
        JOIN operations p ON p.id=NEW.operation_id
        WHERE t.operation_id=NEW.parcel AND t.order_id=NEW.order_id AND t.revision=o.revision
        AND o.status='dispatched' AND o.payment_state='none' AND p.action='order.change' AND p.result IS NULL)
        OR NOT EXISTS (SELECT 1 FROM financial_events f WHERE f.order_id=NEW.order_id AND f.entry=NEW.entry-1
            AND (f.kind='parcel' AND f.operation_id=NEW.parcel OR EXISTS
                (SELECT 1 FROM parcel_reports r WHERE r.operation_id=f.operation_id AND r.parcel=NEW.parcel))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid parcel source';
    END IF;
END
SQL;

    private const BRANCH = <<<'SQL'
    IF NEW.kind IN ('collection','outcome') OR (NEW.kind IN ('receipt','refund','reverse')
        AND EXISTS (SELECT 1 FROM parcels t WHERE t.order_id=NEW.order_id)) THEN
        IF NOT EXISTS (SELECT 1 FROM parcel_reports r JOIN parcels t ON t.operation_id=r.parcel
            JOIN operations p ON p.id=r.operation_id JOIN users u ON u.id=1 AND u.epoch=NEW.epoch
            WHERE r.operation_id=NEW.operation_id AND r.order_id=NEW.order_id AND r.entry=NEW.entry
            AND t.order_id=r.order_id AND t.revision=NEW.revision AND r.kind=NEW.kind AND r.amount <=> NEW.amount
            AND r.created_at=NEW.created_at AND NEW.actor='owner:1' AND p.result IS NULL AND p.action='order.change') THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing matched parcel report';
        END IF;
    ELSEIF NEW.kind IN ('receipt','refund','reverse') THEN
SQL;

    private const GUARD = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable parcel report'";

    public function up(): void
    {
        $this->change(true);
    }

    public function down(): void
    {
        $this->change(false);
    }

    private function change(bool $up): void
    {
        $old = require __DIR__.'/2026_12_14_000014_finance.php';
        $new = str_replace(["'parcel','receipt'", "`kind` = 'terms' or", "'terms','cancel','parcel') or"],
            ["'parcel','outcome','collection','receipt'", "`kind` in ('terms','collection') or", "'terms','cancel','parcel','outcome','collection') or"], $old::TABLE);
        $source = str_replace("    IF NEW.kind IN ('receipt','refund','reverse') THEN", self::BRANCH, $old::SOURCE);
        $shape = DB::selectOne('SHOW CREATE TABLE financial_events')->{'Create Table'};
        $reports = Schema::hasTable('parcel_reports');
        if (! in_array($shape, [$old::TABLE, $new], true)
            || ($reports && DB::selectOne('SHOW CREATE TABLE parcel_reports')->{'Create Table'} !== self::REPORTS)) {
            throw new RuntimeException('Unexpected financial or parcel schema.');
        }
        $triggers = [];
        foreach (DB::select("SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
            AND (EVENT_OBJECT_TABLE IN ('financial_events','parcel_reports') OR TRIGGER_NAME IN
                ('report_INSERT','report_UPDATE','report_DELETE','finance_INSERT','finance_UPDATE','finance_DELETE'))") as $row) {
            $finance = $row->EVENT_OBJECT_TABLE === 'financial_events';
            $verb = $row->EVENT_MANIPULATION;
            $expected = $finance ? ($verb === 'INSERT' ? [$old::SOURCE, $source] : [$old::GUARD])
                : [$verb === 'INSERT' ? self::SOURCE : self::GUARD];
            $name = ($finance ? 'finance_' : 'report_').$verb;
            if ($row->TRIGGER_NAME !== $name || $row->ACTION_TIMING !== 'BEFORE'
                || ! in_array($row->ACTION_STATEMENT, $expected, true)) {
                throw new RuntimeException('Unexpected financial or parcel trigger.');
            }
            $triggers[$name] = $row->ACTION_STATEMENT;
        }
        if (! isset($triggers['finance_INSERT'], $triggers['finance_UPDATE'], $triggers['finance_DELETE'])) {
            throw new RuntimeException('Missing P4A guard.');
        }
        if (($reports && DB::table('parcel_reports')->exists())
            || DB::table('financial_events')->whereIn('kind', ['outcome', 'collection'])->exists()
            || DB::selectOne("SELECT f.entry FROM financial_events f JOIN financial_events t
                ON t.order_id=f.order_id AND t.kind='parcel' AND f.entry>t.entry LIMIT 1")) {
            throw new RuntimeException('Preserve delivery history.');
        }
        if (DB::selectOne("SELECT o.id FROM orders o LEFT JOIN parcels p ON p.order_id=o.id
            LEFT JOIN financial_events f ON f.order_id=o.id AND f.kind='parcel'
            WHERE o.status='building' OR o.payment_state<>'none' OR (o.status='dispatched')<>(p.order_id IS NOT NULL)
            OR (p.order_id IS NULL)<>(f.order_id IS NULL) OR p.cod<>f.amount OR p.operation_id<>f.operation_id
            OR p.revision<>f.revision OR NOT EXISTS (SELECT 1 FROM financial_events a WHERE a.order_id=o.id
                AND a.kind='terms' AND a.revision=o.revision) LIMIT 1")) {
            throw new RuntimeException('Reconcile P4A orders before upgrading.');
        }
        if ($up) {
            if (! $reports) {
                DB::statement(self::REPORTS);
            }
            foreach (['INSERT' => self::SOURCE, 'UPDATE' => self::GUARD, 'DELETE' => self::GUARD] as $verb => $guard) {
                if (! isset($triggers["report_$verb"])) {
                    DB::unprepared("CREATE TRIGGER report_$verb BEFORE $verb ON parcel_reports FOR EACH ROW ".$guard);
                }
            }
        }
        $target = $up ? $new : $old::TABLE;
        if ($shape !== $target) {
            preg_match('/CONSTRAINT `financial_kind` CHECK .*(?=,\n)/', $target, $match);
            preg_match('/CONSTRAINT `financial_method` CHECK .*/', $target, $method);
            // Re-add the unchanged final check in the same atomic ALTER so SHOW
            // CREATE remains deterministic on both upgrade and empty rollback.
            DB::statement('ALTER TABLE financial_events DROP CONSTRAINT financial_kind, DROP CONSTRAINT financial_method, ADD '.$match[0].', ADD '.$method[0]);
        }
        $guard = $up ? $source : $old::SOURCE;
        if ($triggers['finance_INSERT'] !== $guard) {
            DB::unprepared('CREATE OR REPLACE TRIGGER finance_INSERT BEFORE INSERT ON financial_events FOR EACH ROW '.$guard);
        }
        if (! $up && $reports) {
            Schema::drop('parcel_reports');
        }
        if (DB::selectOne('SHOW CREATE TABLE financial_events')->{'Create Table'} !== $target
            || ($up && DB::selectOne('SHOW CREATE TABLE parcel_reports')->{'Create Table'} !== self::REPORTS)) {
            throw new RuntimeException('Unexpected delivery migration result.');
        }
    }
};
