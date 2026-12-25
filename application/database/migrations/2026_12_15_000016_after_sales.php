<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Offline only. The original parcel remains the root of the order stream.
    // Request and replacement handover entries are stable child identities.
    private const HOLDS = <<<'SQL'
CREATE TABLE `replacement_holds` (
  `sku_id` bigint(20) unsigned NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `case_no` int(10) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  PRIMARY KEY (`sku_id`,`order_id`,`case_no`),
  UNIQUE KEY `held_case` (`order_id`,`case_no`),
  CONSTRAINT `held_case` FOREIGN KEY (`order_id`, `case_no`) REFERENCES `parcel_reports` (`order_id`, `entry`),
  CONSTRAINT `held_sku` FOREIGN KEY (`sku_id`) REFERENCES `skus` (`id`),
  CONSTRAINT `held_quantity` CHECK (`quantity` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const TASKS = <<<'SQL'
CREATE TABLE `case_tasks` (
  `order_id` bigint(20) unsigned NOT NULL,
  `entry` int(10) unsigned NOT NULL,
  `case_no` int(10) unsigned NOT NULL,
  `stage` varchar(16) NOT NULL,
  `shipment` int(10) unsigned DEFAULT NULL,
  `replacement_sku` bigint(20) unsigned DEFAULT NULL,
  `deadline` datetime(6) DEFAULT NULL,
  `refund` bigint(20) NOT NULL,
  `due` bigint(20) NOT NULL,
  PRIMARY KEY (`order_id`,`entry`,`case_no`),
  KEY `case_request` (`order_id`,`case_no`,`entry`),
  KEY `case_shipment` (`order_id`,`shipment`),
  KEY `case_sku` (`replacement_sku`),
  KEY `case_queue` (`stage`,`deadline`),
  CONSTRAINT `case_event` FOREIGN KEY (`order_id`, `entry`) REFERENCES `financial_events` (`order_id`, `entry`),
  CONSTRAINT `case_request` FOREIGN KEY (`order_id`, `case_no`) REFERENCES `parcel_reports` (`order_id`, `entry`),
  CONSTRAINT `case_shipment` FOREIGN KEY (`order_id`, `shipment`) REFERENCES `parcel_reports` (`order_id`, `entry`),
  CONSTRAINT `case_sku` FOREIGN KEY (`replacement_sku`) REFERENCES `skus` (`id`),
  CONSTRAINT `case_bounds` CHECK (`entry` >= `case_no` and `refund` >= 0 and `due` >= 0 and (`refund` = 0 or `deadline` is not null))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const IMMUTABLE = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable case history'";

    private const REQUEST = <<<'SQL'
BEGIN
    IF NOT EXISTS (SELECT 1 FROM parcel_reports r WHERE r.order_id=NEW.order_id AND r.entry=NEW.case_no
        AND r.kind='case' AND JSON_VALUE(r.details,'$.step')='request') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing case request';
    END IF;
END
SQL;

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
        $a = require __DIR__.'/2026_12_14_000014_finance.php';
        $b = require __DIR__.'/2026_12_14_000015_delivery.php';
        $old = str_replace(["'parcel','receipt'", "`kind` = 'terms' or", "'terms','cancel','parcel') or"],
            ["'parcel','outcome','collection','receipt'", "`kind` in ('terms','collection') or", "'terms','cancel','parcel','outcome','collection') or"], $a::TABLE);
        $guard = str_replace("    IF NEW.kind IN ('receipt','refund','reverse') THEN", $b::BRANCH, $a::SOURCE);
        $extended = str_replace("IF NEW.kind IN ('collection','outcome')", "IF NEW.kind IN ('collection','outcome','case')", $guard);
        $tables = ['financial_events' => $old, 'parcel_reports' => $b::REPORTS];
        $extra = ['case_tasks' => self::TASKS, 'replacement_holds' => self::HOLDS];
        $changes = [];
        foreach ($tables + $extra as $table => $initial) {
            $shape = Schema::hasTable($table) ? DB::selectOne("SHOW CREATE TABLE `$table`")->{'Create Table'} : null;
            $next = isset($extra[$table]) ? $initial : str_replace("'outcome','collection'", "'outcome','collection','case'", $initial);
            if ((! in_array($shape, [$initial, $next], true) && ! ($shape === null && isset($extra[$table])))) {
                throw new RuntimeException("Unexpected $table schema.");
            }
            if (isset($extra[$table]) && $shape !== null && DB::table($table)->exists()) {
                throw new RuntimeException('Preserve after-sales history.');
            }
            $target = $up ? $next : ($tables[$table] ?? null);
            if ($shape !== $target) {
                $changes[$table] = $target;
            }
        }
        if (DB::table('parcel_reports')->where('kind', 'case')->exists()
            || DB::table('financial_events')->where('kind', 'case')->exists()
            || DB::selectOne('SELECT r.entry FROM parcel_reports r LEFT JOIN financial_events f
                ON f.order_id=r.order_id AND f.entry=r.entry AND f.operation_id=r.operation_id
                JOIN parcels p ON p.operation_id=r.parcel WHERE f.entry IS NULL OR p.order_id<>r.order_id
                OR f.kind<>r.kind OR NOT (f.amount <=> r.amount) LIMIT 1')
            || DB::selectOne("SELECT f.entry FROM financial_events f JOIN financial_events p
                ON p.order_id=f.order_id AND p.kind='parcel' AND f.entry>p.entry
                LEFT JOIN parcel_reports r ON r.operation_id=f.operation_id WHERE r.entry IS NULL LIMIT 1")) {
            throw new RuntimeException('Reconcile parcel history.');
        }
        $expected = ['finance' => ['financial_events', $guard, $a::GUARD], 'report' => ['parcel_reports', $b::SOURCE, $b::GUARD],
            'task' => ['case_tasks', self::REQUEST, self::IMMUTABLE], 'hold' => ['replacement_holds', self::REQUEST, null]];
        $found = [];
        foreach (DB::select("SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
            AND (EVENT_OBJECT_TABLE IN ('financial_events','parcel_reports','case_tasks','replacement_holds')
            OR TRIGGER_NAME REGEXP '^(task|hold|finance|report)_(INSERT|UPDATE|DELETE)$')") as $row) {
            $prefix = explode('_', $row->TRIGGER_NAME)[0];
            $verb = $row->EVENT_MANIPULATION;
            $name = $prefix.'_'.$verb;
            $body = $expected[$prefix][$verb === 'INSERT' ? 1 : 2] ?? null;
            if (! $body || $row->EVENT_OBJECT_TABLE !== $expected[$prefix][0] || $row->ACTION_TIMING !== 'BEFORE'
                || $row->TRIGGER_NAME !== $name || ($body !== $row->ACTION_STATEMENT
                    && ! ($name === 'finance_INSERT' && $extended === $row->ACTION_STATEMENT))) {
                throw new RuntimeException('Unexpected after-sales trigger.');
            }
            $found[$name] = $row->ACTION_STATEMENT;
        }
        foreach (['finance', 'report'] as $prefix) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $verb) {
                if (! isset($found[$prefix.'_'.$verb])) {
                    throw new RuntimeException('Missing historical guard.');
                }
            }
        }
        foreach ($changes as $table => $target) {
            if (isset($extra[$table])) {
                if ($target === null) {
                    Schema::drop($table);
                } else {
                    DB::statement($target);
                }
            } else {
                $names = $table === 'financial_events' ? ['financial_kind', 'financial_method'] : ['report_kind', 'report_values'];
                $alter = [];
                foreach ($names as $name) {
                    preg_match("/CONSTRAINT `$name` CHECK .*\)/", $target, $match);
                    $alter[] = "DROP CONSTRAINT `$name`, ADD ".$match[0];
                }
                DB::statement("ALTER TABLE $table ".implode(', ', $alter));
            }
            if ($target !== null && DB::selectOne("SHOW CREATE TABLE `$table`")->{'Create Table'} !== $target) {
                throw new RuntimeException("Check $table after partial DDL.");
            }
        }
        if ($up) {
            foreach (['task', 'hold'] as $prefix) {
                [$table, $insert, $immutable] = $expected[$prefix];
                foreach (['INSERT' => $insert, 'UPDATE' => $immutable, 'DELETE' => $immutable] as $verb => $body) {
                    $name = $prefix.'_'.$verb;
                    if ($body && ! isset($found[$name])) {
                        DB::unprepared("CREATE TRIGGER $name BEFORE $verb ON $table FOR EACH ROW ".$body);
                    }
                }
            }
        }
        $target = $up ? $extended : $guard;
        if ($found['finance_INSERT'] !== $target) {
            DB::unprepared('CREATE OR REPLACE TRIGGER finance_INSERT BEFORE INSERT ON financial_events FOR EACH ROW '.$target);
        }
    }
};
