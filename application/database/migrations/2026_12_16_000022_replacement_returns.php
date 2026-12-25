<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Additive immutable lineage table and SQL guards for accepted replacement
    // returns and exchanges (P4X1). Preserves all historical financial_events,
    // parcel_reports, case_tasks, replacement_holds and order_seals untouched.
    private const ORIGINS = <<<'SQL'
CREATE TABLE `case_origins` (
  `order_id` bigint(20) unsigned NOT NULL,
  `case_no` int(10) unsigned NOT NULL,
  `parent_case` int(10) unsigned NOT NULL,
  `source_shipment` int(10) unsigned NOT NULL,
  `source_outcome` int(10) unsigned NOT NULL,
  `sku_id` bigint(20) unsigned NOT NULL,
  `edition_id` bigint(20) unsigned NOT NULL,
  `unit_price` bigint(20) NOT NULL,
  `accepted_quantity` int(10) unsigned NOT NULL,
  `claimed_quantity` int(10) unsigned NOT NULL,
  `source_day` date NOT NULL,
  `depth` tinyint(3) unsigned NOT NULL,
  `operation_id` char(64) NOT NULL,
  `origin_seal` char(64) NOT NULL,
  PRIMARY KEY (`order_id`,`case_no`),
  UNIQUE KEY `origin_operation` (`operation_id`),
  KEY `origin_parent` (`order_id`,`parent_case`,`case_no`),
  KEY `origin_shipment` (`order_id`,`source_shipment`),
  KEY `origin_outcome` (`order_id`,`source_outcome`),
  KEY `origin_sku` (`sku_id`),
  KEY `origin_edition` (`edition_id`),
  CONSTRAINT `origin_case` FOREIGN KEY (`order_id`, `case_no`) REFERENCES `parcel_reports` (`order_id`, `entry`),
  CONSTRAINT `origin_edition` FOREIGN KEY (`edition_id`) REFERENCES `editions` (`id`),
  CONSTRAINT `origin_operation` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `origin_outcome` FOREIGN KEY (`order_id`, `source_outcome`) REFERENCES `parcel_reports` (`order_id`, `entry`),
  CONSTRAINT `origin_parent` FOREIGN KEY (`order_id`, `parent_case`) REFERENCES `parcel_reports` (`order_id`, `entry`),
  CONSTRAINT `origin_shipment` FOREIGN KEY (`order_id`, `source_shipment`) REFERENCES `parcel_reports` (`order_id`, `entry`),
  CONSTRAINT `origin_sku` FOREIGN KEY (`sku_id`) REFERENCES `skus` (`id`),
  CONSTRAINT `origin_bounds` CHECK (`parent_case` < `source_shipment` and `source_shipment` < `source_outcome` and `source_outcome` < `case_no` and `unit_price` > 0 and `unit_price` <= 9007199254740991 and `unit_price` MOD 100 = 0 and `accepted_quantity` > 0 and `claimed_quantity` > 0 and `claimed_quantity` <= `accepted_quantity` and `depth` between 1 and 16)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const IMMUTABLE = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable case origin history'";

    private const ORIGIN_INSERT = <<<'SQL'
BEGIN
    DECLARE req_details, app_details, out_details LONGTEXT;
    DECLARE parent_depth, expected_depth TINYINT UNSIGNED;
    IF NOT EXISTS (SELECT 1 FROM operations p
        WHERE p.id = NEW.operation_id AND p.action = 'order.change' AND p.result IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid case origin operation';
    END IF;
    SET req_details = NULL;
    SELECT details INTO req_details FROM parcel_reports
    WHERE order_id = NEW.order_id AND entry = NEW.case_no AND operation_id = NEW.operation_id AND kind = 'case'
    LIMIT 1;
    IF req_details IS NULL
       OR NOT (BINARY JSON_VALUE(req_details, '$.step') <=> 'request')
       OR NOT (BINARY JSON_VALUE(req_details, '$.payload.source') <=> 'accepted')
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin')) <> 'OBJECT'
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.version')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.version') AS UNSIGNED) <> 1
       OR NOT (BINARY JSON_VALUE(req_details, '$.payload.origin.kind') <=> 'replacement')
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.order_id')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.order_id') AS UNSIGNED) <> NEW.order_id
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.parent_case')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.parent_case') AS UNSIGNED) <> NEW.parent_case
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.shipment')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.shipment') AS UNSIGNED) <> NEW.source_shipment
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.outcome')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.outcome') AS UNSIGNED) <> NEW.source_outcome
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.line')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.line') AS UNSIGNED) <> NEW.source_shipment
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.sku_id')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.sku_id') AS UNSIGNED) <> NEW.sku_id
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.edition_id')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.edition_id') AS UNSIGNED) <> NEW.edition_id
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.unit_price')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.unit_price') AS SIGNED) <> NEW.unit_price
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.accepted_quantity')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.accepted_quantity') AS UNSIGNED) <> NEW.accepted_quantity
       OR NOT (BINARY JSON_VALUE(req_details, '$.payload.origin.source_day') <=> DATE_FORMAT(NEW.source_day, '%Y-%m-%d'))
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.origin.depth')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.origin.depth') AS UNSIGNED) <> NEW.depth
       OR JSON_LENGTH(req_details, '$.payload.items') <> 1
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.items[0].line')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.items[0].line') AS UNSIGNED) <> NEW.source_shipment
       OR JSON_TYPE(JSON_EXTRACT(req_details, '$.payload.items[0].quantity')) <> 'INTEGER'
       OR CAST(JSON_VALUE(req_details, '$.payload.items[0].quantity') AS UNSIGNED) <> NEW.claimed_quantity
       OR NOT (BINARY NEW.origin_seal <=> SHA2(req_details, 256)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid case origin payload';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM parcel_reports pr
        WHERE pr.order_id = NEW.order_id AND pr.entry = NEW.parent_case
          AND pr.kind = 'case' AND BINARY JSON_VALUE(pr.details, '$.step') = 'request') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Missing parent case request';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM parcel_reports sh
        WHERE sh.order_id = NEW.order_id AND sh.entry = NEW.source_shipment
          AND sh.kind = 'case' AND BINARY JSON_VALUE(sh.details, '$.step') = 'dispatch'
          AND CAST(JSON_VALUE(sh.details, '$.case_no') AS UNSIGNED) = NEW.parent_case) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Missing parent replacement shipment';
    END IF;
    SET app_details = NULL;
    SELECT details INTO app_details FROM parcel_reports
    WHERE order_id = NEW.order_id AND entry > NEW.parent_case AND entry < NEW.source_shipment
      AND kind = 'case' AND BINARY JSON_VALUE(details, '$.step') = 'approve'
      AND CAST(JSON_VALUE(details, '$.case_no') AS UNSIGNED) = NEW.parent_case
    ORDER BY entry DESC LIMIT 1;
    IF app_details IS NULL
       OR JSON_TYPE(JSON_EXTRACT(app_details, '$.payload.line')) <> 'OBJECT'
       OR CAST(JSON_VALUE(app_details, '$.payload.line.sku_id') AS UNSIGNED) <> NEW.sku_id
       OR CAST(JSON_VALUE(app_details, '$.payload.line.edition_id') AS UNSIGNED) <> NEW.edition_id
       OR CAST(JSON_VALUE(app_details, '$.payload.line.unit_price') AS SIGNED) <> NEW.unit_price THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Mismatched parent replacement edition';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM skus s JOIN editions e ON e.id = NEW.edition_id
        WHERE s.id = NEW.sku_id AND s.product_id = e.product_id AND e.price = NEW.unit_price) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Mismatched historical edition price';
    END IF;
    SET out_details = NULL;
    SELECT details INTO out_details FROM parcel_reports
    WHERE order_id = NEW.order_id AND entry = NEW.source_outcome
      AND kind = 'case' AND BINARY JSON_VALUE(details, '$.step') = 'outcome'
      AND CAST(JSON_VALUE(details, '$.case_no') AS UNSIGNED) = NEW.parent_case
    LIMIT 1;
    IF out_details IS NULL
       OR NOT (BINARY JSON_VALUE(out_details, '$.payload.day') <=> DATE_FORMAT(NEW.source_day, '%Y-%m-%d'))
       OR JSON_LENGTH(out_details, '$.payload.lines') <> 1
       OR CAST(JSON_VALUE(out_details, '$.payload.lines[0].line') AS UNSIGNED) <> NEW.source_shipment
       OR CAST(JSON_VALUE(out_details, '$.payload.lines[0].accepted') AS UNSIGNED) <> NEW.accepted_quantity THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid parent replacement outcome';
    END IF;
    IF EXISTS (SELECT 1 FROM parcel_reports later
        WHERE later.order_id = NEW.order_id AND later.kind = 'case'
          AND later.entry > NEW.source_outcome AND later.entry < NEW.case_no
          AND CAST(JSON_VALUE(later.details, '$.case_no') AS UNSIGNED) = NEW.parent_case
          AND BINARY JSON_VALUE(later.details, '$.step') = 'outcome') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stale replacement outcome';
    END IF;
    SET parent_depth = NULL;
    SELECT depth INTO parent_depth FROM case_origins
    WHERE order_id = NEW.order_id AND case_no = NEW.parent_case
    LIMIT 1;
    SET expected_depth = IF(parent_depth IS NULL, 1, parent_depth + 1);
    IF NEW.depth <> expected_depth THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid case origin depth';
    END IF;
END
SQL;

    private const CASE_ORIGIN_GUARD = <<<'SQL'
BEGIN
    DECLARE r_details LONGTEXT;
    DECLARE step_name VARCHAR(24);
    DECLARE target_case, o_parent, o_shipment, o_accepted, o_claimed, already_claimed INT UNSIGNED;
    DECLARE o_seal CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    IF NEW.kind = 'case' THEN
        SET r_details = NULL;
        SELECT details INTO r_details FROM parcel_reports
        WHERE order_id = NEW.order_id AND entry = NEW.entry AND operation_id = NEW.operation_id AND kind = 'case'
        LIMIT 1;
        IF r_details IS NOT NULL THEN
            SET step_name = JSON_VALUE(r_details, '$.step');
            IF BINARY step_name = 'request' THEN
                IF JSON_EXTRACT(r_details, '$.payload.origin') IS NOT NULL THEN
                    SET o_parent = NULL;
                    SET o_shipment = NULL;
                    SET o_accepted = NULL;
                    SET o_claimed = NULL;
                    SET o_seal = NULL;
                    SELECT parent_case, source_shipment, accepted_quantity, claimed_quantity, origin_seal
                      INTO o_parent, o_shipment, o_accepted, o_claimed, o_seal
                    FROM case_origins
                    WHERE order_id = NEW.order_id AND case_no = NEW.entry AND operation_id = NEW.operation_id
                    LIMIT 1;
                    IF o_parent IS NULL OR NOT (BINARY o_seal <=> SHA2(r_details, 256)) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Missing sealed case origin';
                    END IF;
                    IF NOT (CAST(JSON_VALUE(NEW.allocation, '$.version') AS UNSIGNED) <=> 5)
                       OR JSON_EXTRACT(NEW.allocation, '$.promotion_adjustment') IS NOT NULL THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid replacement return allocation';
                    END IF;
                    SELECT COALESCE(SUM(co.claimed_quantity), 0) INTO already_claimed
                    FROM case_origins co
                    JOIN case_tasks ct ON ct.order_id = co.order_id AND ct.case_no = co.case_no AND ct.entry = NEW.entry - 1
                    WHERE co.order_id = NEW.order_id
                      AND co.case_no < NEW.entry
                      AND co.parent_case = o_parent
                      AND co.source_shipment = o_shipment
                      AND ct.stage NOT IN ('declined', 'cancelled');
                    IF already_claimed + o_claimed > o_accepted THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Replacement quantity oversubscribed';
                    END IF;
                ELSEIF EXISTS (SELECT 1 FROM case_origins WHERE order_id = NEW.order_id AND case_no = NEW.entry) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Unexpected case origin';
                END IF;
            ELSE
                SET target_case = CAST(JSON_VALUE(r_details, '$.case_no') AS UNSIGNED);
                IF EXISTS (SELECT 1 FROM case_origins WHERE order_id = NEW.order_id AND case_no = target_case) THEN
                    IF NOT (CAST(JSON_VALUE(NEW.allocation, '$.version') AS UNSIGNED) <=> 5)
                       OR JSON_EXTRACT(NEW.allocation, '$.promotion_adjustment') IS NOT NULL THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid replacement return allocation';
                    END IF;
                END IF;
                IF BINARY step_name = 'outcome' AND EXISTS (
                    SELECT 1 FROM case_origins co
                    JOIN case_tasks ct ON ct.order_id = co.order_id AND ct.case_no = co.case_no AND ct.entry = NEW.entry - 1
                    WHERE co.order_id = NEW.order_id AND co.parent_case = target_case
                      AND ct.stage NOT IN ('declined', 'cancelled')
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Child case depends on replacement outcome';
                END IF;
            END IF;
        END IF;
    ELSEIF NEW.kind = 'refund' THEN
        SET r_details = NULL;
        SELECT details INTO r_details FROM parcel_reports
        WHERE order_id = NEW.order_id AND entry = NEW.entry AND operation_id = NEW.operation_id AND kind = 'refund'
        LIMIT 1;
        IF r_details IS NOT NULL AND JSON_TYPE(JSON_EXTRACT(r_details, '$.case_no')) = 'INTEGER' THEN
            SET target_case = CAST(JSON_VALUE(r_details, '$.case_no') AS UNSIGNED);
            IF EXISTS (SELECT 1 FROM case_origins WHERE order_id = NEW.order_id AND case_no = target_case)
               AND NOT (CAST(JSON_VALUE(NEW.allocation, '$.version') AS UNSIGNED) <=> 5) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid replacement return allocation';
            END IF;
        END IF;
    END IF;
END
SQL;

    public function up(): void
    {
        if (! Schema::hasTable('case_origins')) {
            DB::statement(self::ORIGINS);
        }
        if (DB::selectOne('SHOW CREATE TABLE `case_origins`')->{'Create Table'} !== self::ORIGINS) {
            throw new RuntimeException('Unexpected case_origins definition.');
        }

        $expectedOriginTriggers = [
            'origin_INSERT' => ['INSERT', self::ORIGIN_INSERT],
            'origin_UPDATE' => ['UPDATE', self::IMMUTABLE],
            'origin_DELETE' => ['DELETE', self::IMMUTABLE],
        ];
        $existing = DB::select("SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE='case_origins'");
        foreach ($existing as $row) {
            $spec = $expectedOriginTriggers[$row->TRIGGER_NAME] ?? null;
            if (! $spec || $row->ACTION_TIMING !== 'BEFORE' || $row->EVENT_MANIPULATION !== $spec[0] || $row->ACTION_STATEMENT !== $spec[1]) {
                throw new RuntimeException('Unexpected case_origins trigger.');
            }
            unset($expectedOriginTriggers[$row->TRIGGER_NAME]);
        }
        foreach ($expectedOriginTriggers as $name => [$verb, $body]) {
            DB::unprepared("CREATE TRIGGER $name BEFORE $verb ON case_origins FOR EACH ROW $body");
        }

        $guard = DB::selectOne("SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='case_origin_guard'");
        if (! $guard) {
            DB::unprepared('CREATE TRIGGER case_origin_guard BEFORE INSERT ON financial_events FOR EACH ROW '.self::CASE_ORIGIN_GUARD);
        } elseif ($guard->EVENT_OBJECT_TABLE !== 'financial_events'
            || $guard->EVENT_MANIPULATION !== 'INSERT'
            || $guard->ACTION_TIMING !== 'BEFORE'
            || $guard->ACTION_STATEMENT !== self::CASE_ORIGIN_GUARD) {
            throw new RuntimeException('Unexpected case_origin_guard trigger.');
        }
    }

    public function down(): void
    {
        if ((Schema::hasTable('case_origins') && DB::table('case_origins')->exists())
            || (Schema::hasTable('parcel_reports') && DB::table('parcel_reports')->whereRaw("JSON_EXTRACT(details, '$.payload.origin') IS NOT NULL")->exists())) {
            throw new RuntimeException('Preserve replacement return history.');
        }
        DB::statement('DROP TRIGGER IF EXISTS case_origin_guard');
        Schema::dropIfExists('case_origins');
    }
};
