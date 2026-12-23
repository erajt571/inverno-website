<?php

use App\Integrity\Definition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COMPAT = <<<'SQL'
CREATE TABLE `offer_compatibilities` (
  `version` bigint unsigned NOT NULL,
  `pairs` longtext NOT NULL,
  `declared` longtext NOT NULL,
  `rules` longtext NOT NULL,
  `digest` char(64) NOT NULL,
  `operation_id` char(64) NOT NULL,
  `epoch` bigint unsigned NOT NULL,
  `created_at` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`version`),
  UNIQUE KEY `offer_compat_operation` (`operation_id`),
  CONSTRAINT `offer_compat_operation` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `offer_compat_valid` CHECK (((`version` > 0) and (`epoch` > 0) and json_valid(`pairs`) and json_valid(`declared`) and json_valid(`rules`) and (char_length(`digest`) = 64)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const LEGACY = <<<'SQL'
((`revision` > 0) and (`policy_version` > 0) and (`subtotal` > 0) and (`fee_min` >= 0) and (`fee_max` >= `fee_min`) and ((`subtotal` % 100) = 0) and ((`fee_min` % 100) = 0) and ((`fee_max` % 100) = 0) and (`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`)) and (((`zone` = _utf8mb4'unknown') and (`delivery_agreed` = 0)) or ((`zone` in (_utf8mb4'inside',_utf8mb4'outside')) and (`delivery_agreed` = 1) and (`fee_min` = `fee_max`))))
SQL;

    private const TOTALS_V2 = <<<'SQL'
(((cast(`pricing_version` as char charset binary) = _utf8mb4'bdt-whole-v1') and (`pricing` is null) and (`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`))) or ((cast(`pricing_version` as char charset binary) = _utf8mb4'bdt-net-v2') and (`pricing` is not null) and json_valid(`pricing`) and (`total_min` >= `fee_min`) and (`total_max` >= `total_min`) and (`total_max` <= (`subtotal` + `fee_max`)) and (`total_max` <= 9007199254740991) and ((`total_min` % 100) = 0) and ((`total_max` % 100) = 0)))
SQL;

    private const TOTALS_V3 = <<<'SQL'
(((cast(`pricing_version` as char charset binary) = _utf8mb4'bdt-whole-v1') and (`pricing` is null) and (`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`))) or ((cast(`pricing_version` as char charset binary) in (_utf8mb4'bdt-net-v2',_utf8mb4'bdt-net-v3')) and (`pricing` is not null) and json_valid(`pricing`) and (`total_min` >= `fee_min`) and (`total_max` >= `total_min`) and (`total_max` <= (`subtotal` + `fee_max`)) and (`total_max` <= 9007199254740991) and ((`total_min` % 100) = 0) and ((`total_max` % 100) = 0)))
SQL;

    private const COMPAT_INSERT = <<<'SQL'
BEGIN
    DECLARE rule_count, matched_rules, unique_rules, pair_count, matched_pairs, unique_pairs INT;
    IF NOT EXISTS (SELECT 1 FROM operations p JOIN users u ON u.id=1 AND u.epoch=NEW.epoch
        WHERE p.id=NEW.operation_id AND p.action='offer.change' AND p.result IS NULL)
        OR (NEW.version=1 AND EXISTS (SELECT 1 FROM offer_compatibilities))
        OR (NEW.version>1 AND NOT EXISTS (SELECT 1 FROM offer_compatibilities c WHERE c.version=NEW.version-1)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid offer compatibility source';
    END IF;
    SET rule_count = COALESCE(JSON_LENGTH(NEW.rules), -1);
    SET pair_count = COALESCE(JSON_LENGTH(NEW.pairs), -1);
    IF rule_count < 0 OR pair_count < 0 OR JSON_TYPE(NEW.pairs)<>'ARRAY'
        OR JSON_TYPE(NEW.declared)<>'ARRAY' OR JSON_TYPE(NEW.rules)<>'ARRAY' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid offer compatibility payload';
    END IF;
    IF rule_count > 0 THEN
        SELECT COUNT(*), COUNT(DISTINCT v.campaign) INTO matched_rules, unique_rules
        FROM JSON_TABLE(NEW.rules, '$[*]' COLUMNS(
            cid BIGINT PATH '$.campaign', ver INT PATH '$.version'
        )) x JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver AND v.state='published';
        IF matched_rules <> rule_count OR unique_rules <> rule_count THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid offer compatibility rules';
        END IF;
    END IF;
    IF pair_count > 0 THEN
        SELECT COUNT(*), COUNT(DISTINCT CONCAT(p.a, ':', p.b)) INTO matched_pairs, unique_pairs
        FROM JSON_TABLE(NEW.pairs, '$[*]' COLUMNS(
            a BIGINT PATH '$[0]', b BIGINT PATH '$[1]'
        )) p
        JOIN JSON_TABLE(NEW.rules, '$[*]' COLUMNS(cid BIGINT PATH '$.campaign')) ra ON ra.cid=p.a
        JOIN JSON_TABLE(NEW.rules, '$[*]' COLUMNS(cid BIGINT PATH '$.campaign')) rb ON rb.cid=p.b
        WHERE p.a > 0 AND p.b > p.a;
        IF matched_pairs <> pair_count OR unique_pairs <> pair_count THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid offer compatibility pairs';
        END IF;
    END IF;
    IF BINARY NEW.digest <> SHA2(CONCAT(NEW.pairs, ':', NEW.rules), 256) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid offer compatibility digest';
    END IF;
END
SQL;

    private const SEAL_V2 = <<<'SQL'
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

    private const SEAL_V3 = <<<'SQL'
BEGIN
    DECLARE rid, latest_compat BIGINT UNSIGNED;
    DECLARE pver VARCHAR(24);
    DECLARE doc, scen, snap_pairs, snap_rules LONGTEXT;
    DECLARE compat_ver VARCHAR(32);
    DECLARE gross, lo, hi, fmin, fmax, s_net, s_disc, s_deliv, s_bps BIGINT;
    DECLARE n, expected, matched, unique_lines, app_count, pair_count, expected_pairs, sel_count, camp_count, deliv_rules, total_segs, valid_segs INT;
    DECLARE value_sum, disc_sum, sum_deliv, sum_disc, sum_bps DECIMAL(32,0);
    SELECT id, pricing_version, pricing, subtotal, total_min, total_max, fee_min, fee_max, IF(delivery_agreed, 1, 2)
        INTO rid, pver, doc, gross, lo, hi, fmin, fmax, expected FROM order_revisions
        WHERE order_id=NEW.order_id AND revision=NEW.revision FOR UPDATE;
    IF doc IS NOT NULL THEN
        IF BINARY pver = 'bdt-net-v2' THEN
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
        ELSEIF BINARY pver = 'bdt-net-v3' THEN
            SET app_count = COALESCE(JSON_LENGTH(doc, '$.applicable'), -1);
            IF app_count < 0 OR JSON_TYPE(JSON_EXTRACT(doc, '$.applicable')) <> 'ARRAY' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid advanced applicable offers';
            END IF;
            IF app_count > 0 THEN
                SELECT COUNT(*), COUNT(DISTINCT v.campaign) INTO matched, unique_lines
                FROM JSON_TABLE(doc, '$.applicable[*]' COLUMNS(
                    cid BIGINT PATH '$.campaign', ver INT PATH '$.version'
                )) x JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver AND v.state='published';
                IF matched <> app_count OR unique_lines <> app_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid advanced applicable offers';
                END IF;
            END IF;
            SET compat_ver = JSON_VALUE(doc, '$.compatibility.version');
            SET pair_count = COALESCE(JSON_LENGTH(doc, '$.compatibility.pairs'), -1);
            IF pair_count < 0 OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.pairs')) <> 'ARRAY' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid advanced compatibility';
            END IF;
            IF compat_ver IS NULL
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.version')) <> 'INTEGER'
               OR CAST(compat_ver AS SIGNED) <= 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing offer compatibility anchor';
            END IF;
            SET snap_pairs = NULL;
            SET snap_rules = NULL;
            SELECT MAX(pairs), MAX(rules) INTO snap_pairs, snap_rules
            FROM offer_compatibilities WHERE version = CAST(compat_ver AS UNSIGNED);
            IF snap_pairs IS NULL THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unknown offer compatibility version';
            END IF;
            IF NEW.revision = 1 THEN
                SELECT MAX(version) INTO latest_compat FROM offer_compatibilities;
                IF latest_compat IS NULL OR CAST(compat_ver AS UNSIGNED) <> latest_compat THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Stale initial compatibility snapshot';
                END IF;
            END IF;
            IF app_count > 0 THEN
                SELECT COUNT(*) INTO matched
                FROM JSON_TABLE(doc, '$.applicable[*]' COLUMNS(
                    cid BIGINT PATH '$.campaign', ver INT PATH '$.version'
                )) a JOIN JSON_TABLE(snap_rules, '$[*]' COLUMNS(
                    cid BIGINT PATH '$.campaign', ver INT PATH '$.version'
                )) r ON r.cid=a.cid AND r.ver=a.ver;
                IF matched <> app_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incompatible rule version binding';
                END IF;
            END IF;
            SET expected_pairs = 0;
            IF app_count > 1 THEN
                SELECT COUNT(*) INTO expected_pairs
                FROM JSON_TABLE(snap_pairs, '$[*]' COLUMNS(a BIGINT PATH '$[0]', b BIGINT PATH '$[1]')) sp
                JOIN JSON_TABLE(doc, '$.applicable[*]' COLUMNS(cid BIGINT PATH '$.campaign')) aa ON aa.cid=sp.a
                JOIN JSON_TABLE(doc, '$.applicable[*]' COLUMNS(cid BIGINT PATH '$.campaign')) ab ON ab.cid=sp.b;
            END IF;
            IF pair_count <> expected_pairs THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incomplete compatibility pairs';
            END IF;
            IF pair_count > 0 THEN
                SELECT COUNT(*), COUNT(DISTINCT CONCAT(p.a, ':', p.b)) INTO matched, unique_lines
                FROM JSON_TABLE(doc, '$.compatibility.pairs[*]' COLUMNS(
                    a BIGINT PATH '$[0]', b BIGINT PATH '$[1]'
                )) p
                JOIN JSON_TABLE(doc, '$.applicable[*]' COLUMNS(cid BIGINT PATH '$.campaign')) aa ON aa.cid=p.a
                JOIN JSON_TABLE(doc, '$.applicable[*]' COLUMNS(cid BIGINT PATH '$.campaign')) ab ON ab.cid=p.b
                JOIN JSON_TABLE(snap_pairs, '$[*]' COLUMNS(a BIGINT PATH '$[0]', b BIGINT PATH '$[1]')) sp ON sp.a=p.a AND sp.b=p.b
                WHERE p.a > 0 AND p.b > p.a;
                IF matched <> pair_count OR unique_lines <> pair_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unauthorized compatibility pairs';
                END IF;
            END IF;
            SELECT COUNT(*) INTO n FROM JSON_TABLE(doc, '$.scenarios[*]' COLUMNS(
                ord FOR ORDINALITY,
                raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery', fee BIGINT PATH '$.fee',
                discount BIGINT PATH '$.discount', exact_bps BIGINT PATH '$.exact_discount_bps',
                net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
            )) x
            WHERE x.payable=IF(x.ord=1,lo,hi) AND x.payable=x.net+x.fee AND x.net>=0 AND x.net+x.discount=gross
              AND x.raw_fee=x.fee+x.saving AND x.fee BETWEEN fmin AND fmax AND x.saving>=0 AND x.discount>=0
              AND x.exact_bps>=0 AND x.saving MOD 100=0 AND x.fee MOD 100=0 AND x.discount MOD 100=0
              AND IF(x.exact_bps=0, 0, ((x.exact_bps-1) DIV 10000 + 1)*100) = x.discount;
            IF NOT (BINARY JSON_VALUE(doc,'$.version') <=> 'bdt-net-v3')
               OR NOT (BINARY JSON_VALUE(doc,'$.currency') <=> 'BDT')
               OR NOT (CAST(JSON_VALUE(doc,'$.gross') AS SIGNED) <=> gross)
               OR NOT (n=expected AND JSON_LENGTH(doc,'$.scenarios') <=> expected)
               OR NOT (LEAST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmin)
               OR NOT (GREATEST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmax) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid advanced net totals';
            END IF;
            WHILE n>0 DO
                SET n=n-1;
                SET scen = JSON_EXTRACT(doc, CONCAT('$.scenarios[', n, ']'));
                SET s_net = CAST(JSON_VALUE(scen, '$.net') AS SIGNED);
                SET s_disc = CAST(JSON_VALUE(scen, '$.discount') AS SIGNED);
                SET s_deliv = CAST(JSON_VALUE(scen, '$.delivery') AS SIGNED);
                SET s_bps = CAST(JSON_VALUE(scen, '$.exact_discount_bps') AS SIGNED);
                SET sel_count = COALESCE(JSON_LENGTH(scen, '$.selected'), -1);
                SET camp_count = COALESCE(JSON_LENGTH(scen, '$.campaigns'), -1);
                SET deliv_rules = 0;
                IF sel_count < 0 OR sel_count <> camp_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid selected campaigns';
                END IF;
                IF sel_count = 0 THEN
                    IF s_disc <> 0 OR s_deliv <> 0 OR s_bps <> 0 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unattributed advanced discount';
                    END IF;
                ELSE
                    SELECT COUNT(*), COUNT(DISTINCT s.cid),
                           COALESCE(SUM(IF(s.scope='delivery', 1, 0)), 0),
                           COALESCE(SUM(IF(s.scope='delivery', s.disc, 0)), 0),
                           COALESCE(SUM(IF(s.scope='merchandise', s.disc, 0)), 0),
                           COALESCE(SUM(IF(s.scope='merchandise', s.ebps, 0)), 0)
                      INTO matched, unique_lines, deliv_rules, sum_deliv, sum_disc, sum_bps
                      FROM JSON_TABLE(scen, '$.selected[*]' COLUMNS(
                          cid BIGINT PATH '$.campaign', ver INT PATH '$.version',
                          scope VARCHAR(16) PATH '$.scope', reps INT PATH '$.repetitions',
                          qu INT PATH '$.qualifier_units', ru INT PATH '$.reward_units',
                          ebps BIGINT PATH '$.exact_benefit_bps', disc BIGINT PATH '$.discount'
                      )) s
                      JOIN JSON_TABLE(doc, '$.applicable[*]' COLUMNS(cid BIGINT PATH '$.campaign', ver INT PATH '$.version')) a
                        ON a.cid=s.cid AND a.ver=s.ver
                      JOIN JSON_TABLE(scen, '$.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) c
                        ON c.cid=s.cid
                      WHERE s.reps>=1 AND s.disc>=0 AND s.disc MOD 100=0 AND s.ebps>=0 AND s.qu>=0 AND s.ru>=0
                        AND ((s.scope='delivery' AND s.disc>0 AND s.qu=0 AND s.ru=0)
                          OR (s.scope='merchandise' AND s.ebps>0 AND s.ru>0
                              AND s.disc BETWEEN (s.ebps DIV 10000)*100 AND ((s.ebps-1) DIV 10000 + 1)*100));
                    IF matched <> sel_count OR unique_lines <> sel_count OR deliv_rules > 1
                       OR sum_deliv <> s_deliv OR sum_disc <> s_disc OR sum_bps <> s_bps THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid selected campaign attribution';
                    END IF;
                    IF sel_count > 1 THEN
                        SELECT COUNT(*) INTO matched
                        FROM JSON_TABLE(scen, '$.campaigns[*]' COLUMNS(a BIGINT PATH '$')) c1
                        JOIN JSON_TABLE(scen, '$.campaigns[*]' COLUMNS(b BIGINT PATH '$')) c2 ON c1.a < c2.b
                        LEFT JOIN JSON_TABLE(doc, '$.compatibility.pairs[*]' COLUMNS(a BIGINT PATH '$[0]', b BIGINT PATH '$[1]')) p
                          ON p.a=c1.a AND p.b=c2.b
                        WHERE p.a IS NULL;
                        IF matched > 0 THEN
                            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incompatible selected campaigns';
                        END IF;
                    END IF;
                END IF;
                SELECT COUNT(*), COUNT(DISTINCT l.id), COALESCE(SUM(x.net), 0), COALESCE(SUM(x.disc), 0)
                  INTO matched, unique_lines, value_sum, disc_sum
                  FROM JSON_TABLE(scen, '$.lines[*]' COLUMNS(
                      sku BIGINT PATH '$.sku', edition BIGINT PATH '$.edition', qty INT PATH '$.qty',
                      up BIGINT PATH '$.unit_price', gr BIGINT PATH '$.gross', disc BIGINT PATH '$.discount', net BIGINT PATH '$.net'
                  )) x JOIN order_lines l ON l.revision_id=rid AND l.sku_id=x.sku AND l.edition_id=x.edition
                  WHERE x.qty=l.quantity AND x.up=l.unit_price AND x.gr=l.line_total
                    AND x.net>=0 AND x.disc>=0 AND x.net MOD 100=0 AND x.disc MOD 100=0 AND x.net+x.disc=x.gr FOR UPDATE OF l;
                IF matched <> NEW.line_count OR matched <> unique_lines
                   OR NOT (matched <=> JSON_LENGTH(scen, '$.lines'))
                   OR value_sum <> s_net OR disc_sum <> s_disc THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid advanced line allocations';
                END IF;
                SELECT COUNT(*) INTO total_segs
                  FROM JSON_TABLE(scen, '$.lines[*]' COLUMNS(
                      NESTED PATH '$.segments[*]' COLUMNS(sq INT PATH '$.qty')
                  )) t;
                SELECT COUNT(*) INTO valid_segs
                  FROM (
                      SELECT l.id, l.quantity, l.unit_price, s.sfrom, s.sq, s.unet, s.udisc, s.srole, s.scid, s.sver,
                             1 + COALESCE(SUM(s.sq) OVER (PARTITION BY l.id ORDER BY s.seg_ord ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), 0) AS expected_from
                      FROM JSON_TABLE(scen, '$.lines[*]' COLUMNS(
                          sku BIGINT PATH '$.sku', edition BIGINT PATH '$.edition',
                          NESTED PATH '$.segments[*]' COLUMNS(
                              seg_ord FOR ORDINALITY, sfrom INT PATH '$.from', sq INT PATH '$.qty', unet BIGINT PATH '$.unit_net',
                              udisc BIGINT PATH '$.unit_discount', srole VARCHAR(16) PATH '$.role',
                              scid BIGINT PATH '$.campaign', sver INT PATH '$.version'
                          )
                      )) s
                      JOIN order_lines l ON l.revision_id=rid AND l.sku_id=s.sku AND l.edition_id=s.edition
                  ) seg
                  LEFT JOIN JSON_TABLE(scen, '$.selected[*]' COLUMNS(
                      cid BIGINT PATH '$.campaign', ver INT PATH '$.version', scope VARCHAR(16) PATH '$.scope'
                  )) sel ON sel.cid=seg.scid AND sel.ver=seg.sver AND sel.scope='merchandise'
                  WHERE seg.sfrom=seg.expected_from AND seg.sq>0 AND seg.sfrom+seg.sq-1<=seg.quantity
                    AND seg.unet>=0 AND seg.udisc>=0 AND seg.unet MOD 100=0 AND seg.udisc MOD 100=0 AND seg.unet+seg.udisc=seg.unit_price
                    AND ((seg.srole='unused' AND seg.udisc=0 AND seg.scid IS NULL AND seg.sver IS NULL)
                      OR (seg.srole='qualifier' AND seg.udisc=0 AND sel.cid IS NOT NULL)
                      OR (seg.srole='reward' AND sel.cid IS NOT NULL));
                SELECT COUNT(*) INTO matched FROM (
                    SELECT l.id
                    FROM JSON_TABLE(scen, '$.lines[*]' COLUMNS(
                        sku BIGINT PATH '$.sku', edition BIGINT PATH '$.edition',
                        lnet BIGINT PATH '$.net', ldisc BIGINT PATH '$.discount',
                        NESTED PATH '$.segments[*]' COLUMNS(
                            sq INT PATH '$.qty', unet BIGINT PATH '$.unit_net', udisc BIGINT PATH '$.unit_discount'
                        )
                    )) s
                    JOIN order_lines l ON l.revision_id=rid AND l.sku_id=s.sku AND l.edition_id=s.edition
                    GROUP BY l.id, l.quantity, s.lnet, s.ldisc
                    HAVING SUM(s.sq)=l.quantity
                       AND SUM(CAST(s.sq AS DECIMAL(32,0))*s.unet)=s.lnet
                       AND SUM(CAST(s.sq AS DECIMAL(32,0))*s.udisc)=s.ldisc
                ) ok;
                IF total_segs <= 0 OR valid_segs <> total_segs OR matched <> NEW.line_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid advanced unit segments';
                END IF;
                IF sel_count > deliv_rules THEN
                    SELECT COUNT(*) INTO matched FROM (
                        SELECT sel.cid
                        FROM JSON_TABLE(scen, '$.selected[*]' COLUMNS(
                            cid BIGINT PATH '$.campaign', ver INT PATH '$.version', scope VARCHAR(16) PATH '$.scope',
                            qu INT PATH '$.qualifier_units', ru INT PATH '$.reward_units', disc BIGINT PATH '$.discount'
                        )) sel
                        LEFT JOIN JSON_TABLE(scen, '$.lines[*]' COLUMNS(
                            NESTED PATH '$.segments[*]' COLUMNS(
                                sq INT PATH '$.qty', udisc BIGINT PATH '$.unit_discount',
                                srole VARCHAR(16) PATH '$.role', scid BIGINT PATH '$.campaign', sver INT PATH '$.version'
                            )
                        )) seg ON seg.scid=sel.cid AND seg.sver=sel.ver
                        WHERE sel.scope='merchandise'
                        GROUP BY sel.cid, sel.qu, sel.ru, sel.disc
                        HAVING COALESCE(SUM(IF(seg.srole='qualifier', seg.sq, 0)), 0) = sel.qu
                           AND COALESCE(SUM(IF(seg.srole='reward', seg.sq, 0)), 0) = sel.ru
                           AND COALESCE(SUM(IF(seg.srole='reward', CAST(seg.sq AS DECIMAL(32,0))*seg.udisc, 0)), 0) = sel.disc
                    ) attr_ok;
                    IF matched <> sel_count - deliv_rules THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid campaign segment attribution';
                    END IF;
                END IF;
            END WHILE;
        ELSE
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unsupported pricing version';
        END IF;
    END IF;
END
SQL;

    private const FINANCE_V2 = <<<'SQL'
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

    private const FINANCE_V3 = <<<'SQL'
BEGIN
    IF NEW.kind='terms' AND NOT EXISTS (SELECT 1 FROM order_revisions r
        WHERE r.order_id=NEW.order_id AND r.revision=NEW.revision AND r.operation_id=NEW.operation_id
        AND ((BINARY r.pricing_version='bdt-whole-v1' AND r.pricing IS NULL AND JSON_VALUE(NEW.allocation,'$.version')=1)
          OR (BINARY r.pricing_version='bdt-net-v2' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=2
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256))
          OR (BINARY r.pricing_version='bdt-net-v3' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=3
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256)))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unsealed financial allocation';
    END IF;
END
SQL;

    private static function checkExpression(string $totals): string
    {
        return str_replace('(`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`))', $totals, self::LEGACY);
    }

    public function up(): void
    {
        if (! Schema::hasTable('offer_compatibilities')) {
            DB::statement(self::COMPAT);
        }
        if (Definition::of('offer_compatibilities') !== self::COMPAT) {
            throw new RuntimeException('Unexpected offer_compatibilities definition.');
        }

        $v2Check = self::checkExpression(self::TOTALS_V2);
        $v3Check = self::checkExpression(self::TOTALS_V3);
        $ddl = Definition::of('order_revisions');
        if (str_contains($ddl, 'CONSTRAINT `revision_amounts` CHECK ('.$v2Check.')')) {
            DB::statement("ALTER TABLE order_revisions DROP CONSTRAINT revision_amounts, ADD CONSTRAINT revision_amounts CHECK ($v3Check)");
            $ddl = Definition::of('order_revisions');
        }
        if (! str_contains($ddl, '`pricing` longtext,')
            || ! str_contains($ddl, 'CONSTRAINT `revision_amounts` CHECK ('.$v3Check.')')) {
            throw new RuntimeException('Unexpected advanced pricing schema.');
        }

        $immutable = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Immutable offer compatibility'";
        foreach ([
            'offer_compat_insert' => ['offer_compatibilities', 'INSERT', self::COMPAT_INSERT, null],
            'offer_compat_update' => ['offer_compatibilities', 'UPDATE', $immutable, null],
            'offer_compat_delete' => ['offer_compatibilities', 'DELETE', $immutable, null],
            'net_seal' => ['order_seals', 'INSERT', self::SEAL_V3, self::SEAL_V2],
            'net_terms' => ['financial_events', 'INSERT', self::FINANCE_V3, self::FINANCE_V2],
        ] as $name => [$table, $verb, $body, $previous]) {
            $trigger = DB::selectOne('SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?', [$name]);
            if ($trigger && $previous !== null && $trigger->EVENT_OBJECT_TABLE === $table
                && $trigger->EVENT_MANIPULATION === $verb && $trigger->ACTION_TIMING === 'BEFORE'
                && $trigger->ACTION_STATEMENT === $previous) {
                DB::statement("DROP TRIGGER $name");
                $trigger = null;
            }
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
        if (DB::table('offer_compatibilities')->exists()
            || DB::table('order_revisions')->where('pricing_version', 'bdt-net-v3')->exists()
            || DB::table('offer_versions')->whereRaw("JSON_VALUE(definition, '$.type') IN ('bxgy','mix_match')")->exists()) {
            throw new RuntimeException('Preserve advanced pricing history.');
        }
        DB::statement('DROP TRIGGER net_terms');
        DB::statement('DROP TRIGGER net_seal');
        $v2Check = self::checkExpression(self::TOTALS_V2);
        DB::statement("ALTER TABLE order_revisions DROP CONSTRAINT revision_amounts, ADD CONSTRAINT revision_amounts CHECK ($v2Check)");
        DB::unprepared('CREATE TRIGGER net_seal BEFORE INSERT ON order_seals FOR EACH ROW '.self::SEAL_V2);
        DB::unprepared('CREATE TRIGGER net_terms BEFORE INSERT ON financial_events FOR EACH ROW '.self::FINANCE_V2);
        Schema::drop('offer_compatibilities');
    }
};
