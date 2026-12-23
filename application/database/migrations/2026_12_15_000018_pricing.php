<?php

use App\Integrity\Definition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OFFERS = <<<'SQL'
CREATE TABLE `offer_versions` (
  `campaign` bigint unsigned NOT NULL,
  `version` int unsigned NOT NULL,
  `state` varchar(12) NOT NULL,
  `capacity` int unsigned DEFAULT NULL,
  `definition` longtext NOT NULL,
  `operation_id` char(64) NOT NULL,
  `epoch` bigint unsigned NOT NULL,
  `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`campaign`,`version`),
  UNIQUE KEY `offer_operation` (`operation_id`),
  CONSTRAINT `offer_operation` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `offer_valid` CHECK (((`campaign` > 0) and (`version` > 0) and (`epoch` > 0) and json_valid(`definition`) and ((`capacity` is null) or (`capacity` > 0)) and (`state` in (_utf8mb4'draft',_utf8mb4'published',_utf8mb4'paused',_utf8mb4'ended'))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const LEGACY = <<<'SQL'
((`revision` > 0) and (`policy_version` > 0) and (`subtotal` > 0) and (`fee_min` >= 0) and (`fee_max` >= `fee_min`) and ((`subtotal` % 100) = 0) and ((`fee_min` % 100) = 0) and ((`fee_max` % 100) = 0) and (`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`)) and (((`zone` = _utf8mb4'unknown') and (`delivery_agreed` = 0)) or ((`zone` in (_utf8mb4'inside',_utf8mb4'outside')) and (`delivery_agreed` = 1) and (`fee_min` = `fee_max`))))
SQL;

    private const TOTALS = <<<'SQL'
(((cast(`pricing_version` as char charset binary) = _utf8mb4'bdt-whole-v1') and (`pricing` is null) and (`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`))) or ((cast(`pricing_version` as char charset binary) = _utf8mb4'bdt-net-v2') and (`pricing` is not null) and json_valid(`pricing`) and (`total_min` >= `fee_min`) and (`total_max` >= `total_min`) and (`total_max` <= (`subtotal` + `fee_max`)) and (`total_max` <= 9007199254740991) and ((`total_min` % 100) = 0) and ((`total_max` % 100) = 0)))
SQL;

    private const SEAL = <<<'SQL'
BEGIN
    DECLARE rid BIGINT UNSIGNED;
    DECLARE doc LONGTEXT;
    DECLARE gross,lo,hi,fmin,fmax BIGINT;
    DECLARE n,expected,matched,unique_lines INT;
    DECLARE value_sum DECIMAL(32,0);
    SELECT id,pricing,subtotal,total_min,total_max,fee_min,fee_max,IF(delivery_agreed,1,2)
        INTO rid,doc,gross,lo,hi,fmin,fmax,expected FROM order_revisions
        WHERE order_id=NEW.order_id AND revision=NEW.revision FOR UPDATE;
    IF doc IS NOT NULL THEN
        SELECT COUNT(*) INTO n FROM JSON_TABLE(doc, '$.scenarios[*]' COLUMNS(
            ord FOR ORDINALITY, cid BIGINT PATH '$.campaign', ver INT PATH '$.version',
            raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery', fee BIGINT PATH '$.fee',
            discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
        )) x LEFT JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver AND v.state='published'
        WHERE x.payable=IF(x.ord=1,lo,hi) AND x.payable=x.net+x.fee AND x.net>=0 AND x.net+x.discount=gross
          AND x.raw_fee=x.fee+x.saving AND x.fee BETWEEN fmin AND fmax AND x.saving>=0 AND x.discount>=0
          AND x.saving MOD 100=0 AND x.fee MOD 100=0 AND x.discount MOD 100=0
          AND ((x.cid IS NULL AND x.ver IS NULL AND x.saving+x.discount=0) OR (v.campaign IS NOT NULL AND x.saving+x.discount>0));
        IF NOT (n=expected AND JSON_LENGTH(doc,'$.scenarios') <=> expected)
           OR NOT (JSON_VALUE(doc,'$.currency') <=> 'BDT') OR NOT (JSON_VALUE(doc,'$.gross') <=> gross)
           OR NOT (LEAST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmin)
           OR NOT (GREATEST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmax) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid net totals';
        END IF;
        WHILE n>0 DO
            SET n=n-1;
            SELECT COUNT(*), COUNT(DISTINCT l.id), SUM(x.price*x.qty-100*x.extra)
              INTO matched,unique_lines,value_sum
              FROM JSON_TABLE(JSON_EXTRACT(doc,CONCAT('$.scenarios[',n,'].units')), '$[*]' COLUMNS(
                sku BIGINT PATH '$.sku', edition BIGINT PATH '$.edition', qty INT PATH '$.qty',
                price BIGINT PATH '$.price', extra INT PATH '$.extra'
              )) x JOIN order_lines l ON l.revision_id=rid AND l.sku_id=x.sku AND l.edition_id=x.edition
              WHERE x.qty=l.quantity AND x.price BETWEEN 0 AND l.unit_price AND x.price MOD 100=0
                AND x.extra BETWEEN 0 AND x.qty AND (x.extra=0 OR x.price>=100) FOR UPDATE OF l;
            IF matched<>NEW.line_count OR matched<>unique_lines
               OR NOT (matched <=> JSON_LENGTH(doc,CONCAT('$.scenarios[',n,'].units')))
               OR NOT (value_sum <=> JSON_UNQUOTE(JSON_EXTRACT(doc,CONCAT('$.scenarios[',n,'].net')))) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid unit allocations';
            END IF;
        END WHILE;
    END IF;
END
SQL;

    private const FINANCE = <<<'SQL'
BEGIN
    IF NEW.kind='terms' AND NOT EXISTS (SELECT 1 FROM order_revisions r
        WHERE r.order_id=NEW.order_id AND r.revision=NEW.revision AND r.operation_id=NEW.operation_id
        AND ((r.pricing IS NULL AND JSON_VALUE(NEW.allocation,'$.version')=1)
          OR (r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=2
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256)))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unsealed financial allocation';
    END IF;
END
SQL;

    private const SOURCE = <<<'SQL'
BEGIN
    IF NOT EXISTS (SELECT 1 FROM operations p JOIN users u ON u.id=1 AND u.epoch=NEW.epoch
        WHERE p.id=NEW.operation_id AND p.action='offer.change' AND p.result IS NULL)
        OR (NEW.version>1 AND NOT EXISTS (SELECT 1 FROM offer_versions v WHERE v.campaign=NEW.campaign
          AND v.version=NEW.version-1 AND v.state<>'ended' AND v.capacity <=> NEW.capacity)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid offer source';
    END IF;
END
SQL;

    public function up(): void
    {
        if (! Schema::hasTable('offer_versions')) {
            DB::statement(self::OFFERS);
        }
        if (Definition::of('offer_versions') !== self::OFFERS) {
            throw new RuntimeException('Unexpected offer_versions definition.');
        }
        $check = str_replace('(`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`))', self::TOTALS, self::LEGACY);
        if (! Schema::hasColumn('order_revisions', 'pricing')) {
            $ddl = Definition::of('order_revisions');
            if (! str_contains($ddl, 'CONSTRAINT `order_revisions_chk_1` CHECK ('.self::LEGACY.')')) {
                throw new RuntimeException('Unexpected gross revision guard.');
            }
            DB::statement("ALTER TABLE order_revisions DROP CONSTRAINT order_revisions_chk_1, ADD pricing LONGTEXT NULL,
                ADD CONSTRAINT revision_amounts CHECK ($check)");
        }
        $ddl = Definition::of('order_revisions');
        if (! str_contains($ddl, '`pricing` longtext,') || ! str_contains($ddl, 'CONSTRAINT `revision_amounts` CHECK ('.$check.')')) {
            throw new RuntimeException('Unexpected pricing schema.');
        }
        $immutable = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Immutable offer version'";
        foreach (['offer_insert' => ['offer_versions', 'INSERT', self::SOURCE],
            'offer_update' => ['offer_versions', 'UPDATE', $immutable], 'offer_delete' => ['offer_versions', 'DELETE', $immutable],
            'net_seal' => ['order_seals', 'INSERT', self::SEAL], 'net_terms' => ['financial_events', 'INSERT', self::FINANCE]] as $name => [$table,$verb,$body]) {
            $trigger = DB::selectOne('SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?', [$name]);
            if (! $trigger) {
                DB::unprepared("CREATE TRIGGER $name BEFORE $verb ON $table FOR EACH ROW $body");
            } elseif ($trigger->EVENT_OBJECT_TABLE !== $table || $trigger->EVENT_MANIPULATION !== $verb
                || $trigger->ACTION_TIMING !== 'BEFORE' || $trigger->ACTION_STATEMENT !== $body) {
                throw new RuntimeException("Unexpected $name trigger.");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('offer_versions')->exists() || DB::table('order_revisions')->whereNotNull('pricing')->exists()) {
            throw new RuntimeException('Preserve pricing history.');
        }
        DB::statement('DROP TRIGGER net_terms');
        DB::statement('DROP TRIGGER net_seal');
        DB::statement('ALTER TABLE order_revisions DROP CONSTRAINT revision_amounts, DROP pricing, ADD CONSTRAINT order_revisions_chk_1 CHECK ('.self::LEGACY.')');
        Schema::drop('offer_versions');
    }
};
