<?php

use App\Integrity\Definition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LEGACY = <<<'SQL'
((`revision` > 0) and (`policy_version` > 0) and (`subtotal` > 0) and (`fee_min` >= 0) and (`fee_max` >= `fee_min`) and ((`subtotal` % 100) = 0) and ((`fee_min` % 100) = 0) and ((`fee_max` % 100) = 0) and (`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`)) and (((`zone` = _utf8mb4'unknown') and (`delivery_agreed` = 0)) or ((`zone` in (_utf8mb4'inside',_utf8mb4'outside')) and (`delivery_agreed` = 1) and (`fee_min` = `fee_max`))))
SQL;

    private const TOTALS_V4 = <<<'SQL'
(((cast(`pricing_version` as char charset binary) = _utf8mb4'bdt-whole-v1') and (`pricing` is null) and (`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`))) or ((cast(`pricing_version` as char charset binary) in (_utf8mb4'bdt-net-v2',_utf8mb4'bdt-net-v3',_utf8mb4'bdt-net-v4')) and (`pricing` is not null) and json_valid(`pricing`) and (`total_min` >= `fee_min`) and (`total_max` >= `total_min`) and (`total_max` <= (`subtotal` + `fee_max`)) and (`total_max` <= 9007199254740991) and ((`total_min` % 100) = 0) and ((`total_max` % 100) = 0)))
SQL;

    private const TOTALS_V5 = <<<'SQL'
(((cast(`pricing_version` as char charset binary) = _utf8mb4'bdt-whole-v1') and (`pricing` is null) and (`total_min` = (`subtotal` + `fee_min`)) and (`total_max` = (`subtotal` + `fee_max`))) or ((cast(`pricing_version` as char charset binary) in (_utf8mb4'bdt-net-v2',_utf8mb4'bdt-net-v3',_utf8mb4'bdt-net-v4',_utf8mb4'bdt-net-v5')) and (`pricing` is not null) and json_valid(`pricing`) and (`total_min` >= `fee_min`) and (`total_max` >= `total_min`) and (`total_max` <= (`subtotal` + `fee_max`)) and (`total_max` <= 9007199254740991) and ((`total_min` % 100) = 0) and ((`total_max` % 100) = 0)))
SQL;

    private const SEAL_V4 = <<<'SQL'
BEGIN
    DECLARE rid, latest_compat, att_epoch BIGINT UNSIGNED;
    DECLARE rev_op CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    DECLARE ord_src VARCHAR(16);
    DECLARE pver VARCHAR(24);
    DECLARE sel_mode VARCHAR(24);
    DECLARE reason_code VARCHAR(32);
    DECLARE rev_agreed_at TIMESTAMP(6);
    DECLARE doc, scen, snap_pairs, snap_rules LONGTEXT;
    DECLARE compat_ver VARCHAR(32);
    DECLARE gross, lo, hi, fmin, fmax, s_net, s_disc, s_deliv, s_bps, disc_arg BIGINT;
    DECLARE n, expected, matched, unique_lines, app_count, adv_app_count, pair_count, expected_pairs, sel_count, camp_count, ov_camp_count, deliv_rules, total_segs, valid_segs, any_higher, any_deliv_loss INT;
    DECLARE value_sum, disc_sum, sum_deliv, sum_disc, sum_bps DECIMAL(32,0);
    SELECT r.id, r.operation_id, r.pricing_version, r.pricing, r.subtotal, r.total_min, r.total_max, r.fee_min, r.fee_max, IF(r.delivery_agreed, 1, 2), r.agreed_at, o.source
        INTO rid, rev_op, pver, doc, gross, lo, hi, fmin, fmax, expected, rev_agreed_at, ord_src
        FROM order_revisions r JOIN orders o ON o.id=r.order_id
        WHERE r.order_id=NEW.order_id AND r.revision=NEW.revision FOR UPDATE;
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
        ELSEIF BINARY pver = 'bdt-net-v4' THEN
            IF NOT (BINARY ord_src <=> 'instagram') THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Promotional override allowed for Instagram orders only';
            END IF;
            SET sel_mode = JSON_VALUE(doc, '$.selection_mode');
            SET reason_code = JSON_VALUE(doc, '$.override.reason_code');
            IF NOT (BINARY JSON_VALUE(doc, '$.version') <=> 'bdt-net-v4')
               OR NOT (BINARY JSON_VALUE(doc, '$.currency') <=> 'BDT')
               OR NOT (CAST(JSON_VALUE(doc, '$.gross') AS SIGNED) <=> gross)
               OR NOT (BINARY sel_mode IN ('alternative', 'discretionary'))
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override')) <> 'OBJECT'
               OR NOT (BINARY JSON_VALUE(doc, '$.override.mode') <=> sel_mode)
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.automatic')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.automatic.scenarios')) <> 'ARRAY'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.comparison')) <> 'ARRAY'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation')) <> 'OBJECT' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid promotional override structure';
            END IF;
            IF NOT (BINARY reason_code IN ('customer_request','loyalty_goodwill','price_match','bundle_adjustment','service_recovery','other'))
               OR (BINARY reason_code = 'other' AND (JSON_TYPE(JSON_EXTRACT(doc, '$.override.reason_detail')) <> 'STRING'
                   OR CHAR_LENGTH(TRIM(JSON_VALUE(doc, '$.override.reason_detail'))) < 3))
               OR (BINARY reason_code <> 'other' AND JSON_TYPE(JSON_EXTRACT(doc, '$.override.reason_detail')) NOT IN ('NULL', 'STRING')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid promotional override reason';
            END IF;
            IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.customer_agreed')) <> 'BOOLEAN'
               OR JSON_VALUE(doc, '$.override.attestation.customer_agreed') <> 'true'
               OR NOT (BINARY JSON_VALUE(doc, '$.override.attestation.kind') <=> 'owner_attested_customer_agreement')
               OR NOT (BINARY JSON_VALUE(doc, '$.override.attestation.actor') <=> 'owner:1')
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.epoch')) <> 'INTEGER'
               OR CAST(JSON_VALUE(doc, '$.override.attestation.epoch') AS SIGNED) <= 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override attestation';
            END IF;
            SET att_epoch = CAST(JSON_VALUE(doc, '$.override.attestation.epoch') AS UNSIGNED);
            IF NOT EXISTS (SELECT 1 FROM operations p JOIN users u ON u.id=1 AND u.epoch=att_epoch
                WHERE p.id=rev_op AND p.action IN ('order.pending', 'order.change') AND p.result IS NULL) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unauthorized override operation';
            END IF;
            IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.recorded_at')) <> 'STRING'
               OR NOT (BINARY JSON_VALUE(doc, '$.override.attestation.recorded_at') <=> DATE_FORMAT(rev_agreed_at, '%Y-%m-%d %H:%i:%s.%f')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override attestation timestamp';
            END IF;
            SET app_count = COALESCE(JSON_LENGTH(doc, '$.applicable'), -1);
            IF app_count < 0 OR JSON_TYPE(JSON_EXTRACT(doc, '$.applicable')) <> 'ARRAY' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override applicable offers';
            END IF;
            IF app_count > 0 THEN
                SELECT COUNT(*), COUNT(DISTINCT v.campaign) INTO matched, unique_lines
                FROM JSON_TABLE(doc, '$.applicable[*]' COLUMNS(
                    cid BIGINT PATH '$.campaign', ver INT PATH '$.version'
                )) x JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver AND v.state='published';
                IF matched <> app_count OR unique_lines <> app_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override applicable offers';
                END IF;
            END IF;
            SET compat_ver = JSON_VALUE(doc, '$.compatibility.version');
            SET pair_count = COALESCE(JSON_LENGTH(doc, '$.compatibility.pairs'), -1);
            IF pair_count < 0 OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.pairs')) <> 'ARRAY' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override compatibility';
            END IF;
            IF compat_ver IS NULL THEN
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.version')) <> 'NULL' OR pair_count <> 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing offer compatibility anchor';
                END IF;
                SET adv_app_count = 0;
                IF app_count > 0 THEN
                    SELECT COUNT(*) INTO adv_app_count
                    FROM JSON_TABLE(doc, '$.applicable[*]' COLUMNS(cid BIGINT PATH '$.campaign', ver INT PATH '$.version')) x
                    JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver
                    WHERE JSON_VALUE(v.definition, '$.type') IN ('bxgy', 'mix_match');
                END IF;
                IF adv_app_count > 0 OR (NEW.revision = 1 AND EXISTS (SELECT 1 FROM offer_compatibilities)) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing offer compatibility anchor';
                END IF;
            ELSE
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.version')) <> 'INTEGER'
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
            IF NOT (n=expected AND JSON_LENGTH(doc,'$.scenarios') <=> expected)
               OR NOT (LEAST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmin)
               OR NOT (GREATEST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmax) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override net totals';
            END IF;
            SELECT COUNT(*) INTO matched FROM JSON_TABLE(doc, '$.automatic.scenarios[*]' COLUMNS(
                ord FOR ORDINALITY,
                raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery', fee BIGINT PATH '$.fee',
                discount BIGINT PATH '$.discount', exact_bps BIGINT PATH '$.exact_discount_bps',
                net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
            )) x
            WHERE x.payable=x.net+x.fee AND x.net>=0 AND x.net+x.discount=gross
              AND x.raw_fee=x.fee+x.saving AND x.fee>=0 AND x.saving>=0 AND x.discount>=0
              AND x.exact_bps>=0 AND x.saving MOD 100=0 AND x.fee MOD 100=0 AND x.discount MOD 100=0
              AND IF(x.exact_bps=0, 0, ((x.exact_bps-1) DIV 10000 + 1)*100) = x.discount;
            IF matched <> expected OR NOT (JSON_LENGTH(doc, '$.automatic.scenarios') <=> expected)
               OR NOT (JSON_LENGTH(doc, '$.override.comparison') <=> expected) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override automatic baseline';
            END IF;
            SELECT COUNT(*), COALESCE(MAX(c.higher), 0), COALESCE(MAX(c.rem_deliv), 0)
              INTO matched, any_higher, any_deliv_loss
              FROM JSON_TABLE(doc, '$.automatic.scenarios[*]' COLUMNS(
                  ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                  fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
              )) a
              JOIN JSON_TABLE(doc, '$.scenarios[*]' COLUMNS(
                  ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                  fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
              )) p ON p.ord=a.ord
              JOIN JSON_TABLE(doc, '$.override.comparison[*]' COLUMNS(
                  ord FOR ORDINALITY, gross_fee BIGINT PATH '$.gross_fee',
                  auto_disc BIGINT PATH '$.automatic_merchandise_discount', auto_deliv BIGINT PATH '$.automatic_delivery_benefit',
                  auto_fee BIGINT PATH '$.automatic_fee', auto_net BIGINT PATH '$.automatic_net', auto_total BIGINT PATH '$.automatic_total',
                  prop_disc BIGINT PATH '$.proposed_merchandise_discount', prop_deliv BIGINT PATH '$.proposed_delivery_benefit',
                  prop_fee BIGINT PATH '$.proposed_fee', prop_net BIGINT PATH '$.proposed_net', prop_total BIGINT PATH '$.proposed_total',
                  delta BIGINT PATH '$.payable_delta', higher TINYINT PATH '$.higher_payable',
                  rem_deliv TINYINT PATH '$.removes_delivery_benefit', deliv_lost BIGINT PATH '$.delivery_benefit_lost'
              )) c ON c.ord=a.ord
              WHERE a.raw_fee=p.raw_fee AND c.gross_fee=p.raw_fee
                AND c.auto_disc=a.discount AND c.auto_deliv=a.saving AND c.auto_fee=a.fee AND c.auto_net=a.net AND c.auto_total=a.payable
                AND c.prop_disc=p.discount AND c.prop_deliv=p.saving AND c.prop_fee=p.fee AND c.prop_net=p.net AND c.prop_total=p.payable
                AND c.delta=p.payable-a.payable
                AND c.higher=IF(p.payable>a.payable, 1, 0)
                AND c.rem_deliv=IF(a.saving>0 AND p.saving<a.saving, 1, 0)
                AND c.deliv_lost=GREATEST(0, a.saving-p.saving);
            IF matched <> expected
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.higher_payable_agreed')) <> 'BOOLEAN'
               OR (JSON_VALUE(doc, '$.override.attestation.higher_payable_agreed') = 'true') <> any_higher
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.delivery_benefit_loss_agreed')) <> 'BOOLEAN'
               OR (JSON_VALUE(doc, '$.override.attestation.delivery_benefit_loss_agreed') = 'true') <> any_deliv_loss THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override comparison or consent disclosure';
            END IF;
            IF BINARY sel_mode = 'discretionary' THEN
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.campaigns')) <> 'ARRAY'
                   OR JSON_LENGTH(doc, '$.override.campaigns') <> 0
                   OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.discretionary_discount')) <> 'INTEGER' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary override parameters';
                END IF;
                SET disc_arg = CAST(JSON_VALUE(doc, '$.override.discretionary_discount') AS SIGNED);
                IF disc_arg < 0 OR disc_arg > gross OR disc_arg MOD 100 <> 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Discretionary discount out of bounds';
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
                    IF sel_count <> 0 OR camp_count <> 0 OR s_deliv <> 0 OR s_disc <> disc_arg
                       OR s_bps <> (disc_arg DIV 100) * 10000 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary scenario totals';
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
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary line allocations';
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
                      WHERE seg.sfrom=seg.expected_from AND seg.sq>0 AND seg.sfrom+seg.sq-1<=seg.quantity
                        AND seg.unet>=0 AND seg.udisc>=0 AND seg.unet MOD 100=0 AND seg.udisc MOD 100=0 AND seg.unet+seg.udisc=seg.unit_price
                        AND seg.scid IS NULL AND seg.sver IS NULL
                        AND ((seg.srole='unused' AND seg.udisc=0) OR (seg.srole='discretionary' AND seg.udisc>0))
                        AND (seg.udisc DIV 100) BETWEEN
                            ((CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0))) DIV CAST(gross DIV 100 AS DECIMAL(38,0)))
                            AND ((CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0))) DIV CAST(gross DIV 100 AS DECIMAL(38,0)))
                                + IF(MOD(CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0)), CAST(gross DIV 100 AS DECIMAL(38,0))) > 0, 1, 0);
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
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary unit segments';
                    END IF;
                END WHILE;
            ELSE
                SET ov_camp_count = COALESCE(JSON_LENGTH(doc, '$.override.campaigns'), -1);
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.discretionary_discount')) <> 'NULL'
                   OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.campaigns')) <> 'ARRAY'
                   OR ov_camp_count < 1 OR ov_camp_count > 4 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid alternative override parameters';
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
                    IF sel_count <> ov_camp_count OR camp_count <> ov_camp_count THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Alternative override campaign mismatch';
                    END IF;
                    SELECT COUNT(*), COUNT(DISTINCT oc.cid) INTO matched, unique_lines
                    FROM JSON_TABLE(doc, '$.override.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) oc
                    JOIN JSON_TABLE(scen, '$.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) sc ON sc.cid=oc.cid;
                    IF matched <> ov_camp_count OR unique_lines <> ov_camp_count THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Alternative override campaign mismatch';
                    END IF;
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
            END IF;
        ELSE
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unsupported pricing version';
        END IF;
    END IF;
END
SQL;

    private const SEAL_V5 = <<<'SQL'
BEGIN
    DECLARE rid, latest_compat, att_epoch, origin_rev_no BIGINT UNSIGNED;
    DECLARE rev_op CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    DECLARE ord_src VARCHAR(16);
    DECLARE pver, prior_pver, origin_pver VARCHAR(24);
    DECLARE sel_mode VARCHAR(24);
    DECLARE reason_code, prov_kind, hist_status VARCHAR(32);
    DECLARE rev_agreed_at TIMESTAMP(6);
    DECLARE rev_deliv_agreed, prior_deliv_agreed, terms_changed TINYINT;
    DECLARE doc, scen, snap_pairs, snap_rules, prior_doc, origin_doc LONGTEXT;
    DECLARE compat_ver, origin_compat_ver VARCHAR(32);
    DECLARE gross, lo, hi, fmin, fmax, s_net, s_disc, s_deliv, s_bps, disc_arg, prior_gross, prior_lo, prior_hi, prior_fmin, prior_fmax, origin_gross BIGINT;
    DECLARE n, expected, matched, unique_lines, app_count, adv_app_count, pair_count, expected_pairs, sel_count, camp_count, ov_camp_count, origin_camp_count, deliv_rules, total_segs, valid_segs, any_higher, any_deliv_loss INT;
    DECLARE value_sum, disc_sum, sum_deliv, sum_disc, sum_bps DECIMAL(32,0);
    SELECT r.id, r.operation_id, r.pricing_version, r.pricing, r.subtotal, r.total_min, r.total_max, r.fee_min, r.fee_max, IF(r.delivery_agreed, 1, 2), r.delivery_agreed, r.agreed_at, o.source
        INTO rid, rev_op, pver, doc, gross, lo, hi, fmin, fmax, expected, rev_deliv_agreed, rev_agreed_at, ord_src
        FROM order_revisions r JOIN orders o ON o.id=r.order_id
        WHERE r.order_id=NEW.order_id AND r.revision=NEW.revision FOR UPDATE;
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
        ELSEIF BINARY pver = 'bdt-net-v4' THEN
            IF NOT (BINARY ord_src <=> 'instagram') THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Promotional override allowed for Instagram orders only';
            END IF;
            SET sel_mode = JSON_VALUE(doc, '$.selection_mode');
            SET reason_code = JSON_VALUE(doc, '$.override.reason_code');
            IF NOT (BINARY JSON_VALUE(doc, '$.version') <=> 'bdt-net-v4')
               OR NOT (BINARY JSON_VALUE(doc, '$.currency') <=> 'BDT')
               OR NOT (CAST(JSON_VALUE(doc, '$.gross') AS SIGNED) <=> gross)
               OR NOT (BINARY sel_mode IN ('alternative', 'discretionary'))
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override')) <> 'OBJECT'
               OR NOT (BINARY JSON_VALUE(doc, '$.override.mode') <=> sel_mode)
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.automatic')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.automatic.scenarios')) <> 'ARRAY'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.comparison')) <> 'ARRAY'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation')) <> 'OBJECT' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid promotional override structure';
            END IF;
            IF NOT (BINARY reason_code IN ('customer_request','loyalty_goodwill','price_match','bundle_adjustment','service_recovery','other'))
               OR (BINARY reason_code = 'other' AND (JSON_TYPE(JSON_EXTRACT(doc, '$.override.reason_detail')) <> 'STRING'
                   OR CHAR_LENGTH(TRIM(JSON_VALUE(doc, '$.override.reason_detail'))) < 3))
               OR (BINARY reason_code <> 'other' AND JSON_TYPE(JSON_EXTRACT(doc, '$.override.reason_detail')) NOT IN ('NULL', 'STRING')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid promotional override reason';
            END IF;
            IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.customer_agreed')) <> 'BOOLEAN'
               OR JSON_VALUE(doc, '$.override.attestation.customer_agreed') <> 'true'
               OR NOT (BINARY JSON_VALUE(doc, '$.override.attestation.kind') <=> 'owner_attested_customer_agreement')
               OR NOT (BINARY JSON_VALUE(doc, '$.override.attestation.actor') <=> 'owner:1')
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.epoch')) <> 'INTEGER'
               OR CAST(JSON_VALUE(doc, '$.override.attestation.epoch') AS SIGNED) <= 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override attestation';
            END IF;
            SET att_epoch = CAST(JSON_VALUE(doc, '$.override.attestation.epoch') AS UNSIGNED);
            IF NOT EXISTS (SELECT 1 FROM operations p JOIN users u ON u.id=1 AND u.epoch=att_epoch
                WHERE p.id=rev_op AND p.action IN ('order.pending', 'order.change') AND p.result IS NULL) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unauthorized override operation';
            END IF;
            IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.recorded_at')) <> 'STRING'
               OR NOT (BINARY JSON_VALUE(doc, '$.override.attestation.recorded_at') <=> DATE_FORMAT(rev_agreed_at, '%Y-%m-%d %H:%i:%s.%f')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override attestation timestamp';
            END IF;
            SET app_count = COALESCE(JSON_LENGTH(doc, '$.applicable'), -1);
            IF app_count < 0 OR JSON_TYPE(JSON_EXTRACT(doc, '$.applicable')) <> 'ARRAY' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override applicable offers';
            END IF;
            IF app_count > 0 THEN
                SELECT COUNT(*), COUNT(DISTINCT v.campaign) INTO matched, unique_lines
                FROM JSON_TABLE(doc, '$.applicable[*]' COLUMNS(
                    cid BIGINT PATH '$.campaign', ver INT PATH '$.version'
                )) x JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver AND v.state='published';
                IF matched <> app_count OR unique_lines <> app_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override applicable offers';
                END IF;
            END IF;
            SET compat_ver = JSON_VALUE(doc, '$.compatibility.version');
            SET pair_count = COALESCE(JSON_LENGTH(doc, '$.compatibility.pairs'), -1);
            IF pair_count < 0 OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.pairs')) <> 'ARRAY' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override compatibility';
            END IF;
            IF compat_ver IS NULL THEN
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.version')) <> 'NULL' OR pair_count <> 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing offer compatibility anchor';
                END IF;
                SET adv_app_count = 0;
                IF app_count > 0 THEN
                    SELECT COUNT(*) INTO adv_app_count
                    FROM JSON_TABLE(doc, '$.applicable[*]' COLUMNS(cid BIGINT PATH '$.campaign', ver INT PATH '$.version')) x
                    JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver
                    WHERE JSON_VALUE(v.definition, '$.type') IN ('bxgy', 'mix_match');
                END IF;
                IF adv_app_count > 0 OR (NEW.revision = 1 AND EXISTS (SELECT 1 FROM offer_compatibilities)) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing offer compatibility anchor';
                END IF;
            ELSE
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.version')) <> 'INTEGER'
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
            IF NOT (n=expected AND JSON_LENGTH(doc,'$.scenarios') <=> expected)
               OR NOT (LEAST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmin)
               OR NOT (GREATEST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmax) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override net totals';
            END IF;
            SELECT COUNT(*) INTO matched FROM JSON_TABLE(doc, '$.automatic.scenarios[*]' COLUMNS(
                ord FOR ORDINALITY,
                raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery', fee BIGINT PATH '$.fee',
                discount BIGINT PATH '$.discount', exact_bps BIGINT PATH '$.exact_discount_bps',
                net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
            )) x
            WHERE x.payable=x.net+x.fee AND x.net>=0 AND x.net+x.discount=gross
              AND x.raw_fee=x.fee+x.saving AND x.fee>=0 AND x.saving>=0 AND x.discount>=0
              AND x.exact_bps>=0 AND x.saving MOD 100=0 AND x.fee MOD 100=0 AND x.discount MOD 100=0
              AND IF(x.exact_bps=0, 0, ((x.exact_bps-1) DIV 10000 + 1)*100) = x.discount;
            IF matched <> expected OR NOT (JSON_LENGTH(doc, '$.automatic.scenarios') <=> expected)
               OR NOT (JSON_LENGTH(doc, '$.override.comparison') <=> expected) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override automatic baseline';
            END IF;
            SELECT COUNT(*), COALESCE(MAX(c.higher), 0), COALESCE(MAX(c.rem_deliv), 0)
              INTO matched, any_higher, any_deliv_loss
              FROM JSON_TABLE(doc, '$.automatic.scenarios[*]' COLUMNS(
                  ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                  fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
              )) a
              JOIN JSON_TABLE(doc, '$.scenarios[*]' COLUMNS(
                  ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                  fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
              )) p ON p.ord=a.ord
              JOIN JSON_TABLE(doc, '$.override.comparison[*]' COLUMNS(
                  ord FOR ORDINALITY, gross_fee BIGINT PATH '$.gross_fee',
                  auto_disc BIGINT PATH '$.automatic_merchandise_discount', auto_deliv BIGINT PATH '$.automatic_delivery_benefit',
                  auto_fee BIGINT PATH '$.automatic_fee', auto_net BIGINT PATH '$.automatic_net', auto_total BIGINT PATH '$.automatic_total',
                  prop_disc BIGINT PATH '$.proposed_merchandise_discount', prop_deliv BIGINT PATH '$.proposed_delivery_benefit',
                  prop_fee BIGINT PATH '$.proposed_fee', prop_net BIGINT PATH '$.proposed_net', prop_total BIGINT PATH '$.proposed_total',
                  delta BIGINT PATH '$.payable_delta', higher TINYINT PATH '$.higher_payable',
                  rem_deliv TINYINT PATH '$.removes_delivery_benefit', deliv_lost BIGINT PATH '$.delivery_benefit_lost'
              )) c ON c.ord=a.ord
              WHERE a.raw_fee=p.raw_fee AND c.gross_fee=p.raw_fee
                AND c.auto_disc=a.discount AND c.auto_deliv=a.saving AND c.auto_fee=a.fee AND c.auto_net=a.net AND c.auto_total=a.payable
                AND c.prop_disc=p.discount AND c.prop_deliv=p.saving AND c.prop_fee=p.fee AND c.prop_net=p.net AND c.prop_total=p.payable
                AND c.delta=p.payable-a.payable
                AND c.higher=IF(p.payable>a.payable, 1, 0)
                AND c.rem_deliv=IF(a.saving>0 AND p.saving<a.saving, 1, 0)
                AND c.deliv_lost=GREATEST(0, a.saving-p.saving);
            IF matched <> expected
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.higher_payable_agreed')) <> 'BOOLEAN'
               OR (JSON_VALUE(doc, '$.override.attestation.higher_payable_agreed') = 'true') <> any_higher
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.attestation.delivery_benefit_loss_agreed')) <> 'BOOLEAN'
               OR (JSON_VALUE(doc, '$.override.attestation.delivery_benefit_loss_agreed') = 'true') <> any_deliv_loss THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid override comparison or consent disclosure';
            END IF;
            IF BINARY sel_mode = 'discretionary' THEN
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.campaigns')) <> 'ARRAY'
                   OR JSON_LENGTH(doc, '$.override.campaigns') <> 0
                   OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.discretionary_discount')) <> 'INTEGER' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary override parameters';
                END IF;
                SET disc_arg = CAST(JSON_VALUE(doc, '$.override.discretionary_discount') AS SIGNED);
                IF disc_arg < 0 OR disc_arg > gross OR disc_arg MOD 100 <> 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Discretionary discount out of bounds';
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
                    IF sel_count <> 0 OR camp_count <> 0 OR s_deliv <> 0 OR s_disc <> disc_arg
                       OR s_bps <> (disc_arg DIV 100) * 10000 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary scenario totals';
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
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary line allocations';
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
                      WHERE seg.sfrom=seg.expected_from AND seg.sq>0 AND seg.sfrom+seg.sq-1<=seg.quantity
                        AND seg.unet>=0 AND seg.udisc>=0 AND seg.unet MOD 100=0 AND seg.udisc MOD 100=0 AND seg.unet+seg.udisc=seg.unit_price
                        AND seg.scid IS NULL AND seg.sver IS NULL
                        AND ((seg.srole='unused' AND seg.udisc=0) OR (seg.srole='discretionary' AND seg.udisc>0))
                        AND (seg.udisc DIV 100) BETWEEN
                            ((CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0))) DIV CAST(gross DIV 100 AS DECIMAL(38,0)))
                            AND ((CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0))) DIV CAST(gross DIV 100 AS DECIMAL(38,0)))
                                + IF(MOD(CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0)), CAST(gross DIV 100 AS DECIMAL(38,0))) > 0, 1, 0);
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
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary unit segments';
                    END IF;
                END WHILE;
            ELSE
                SET ov_camp_count = COALESCE(JSON_LENGTH(doc, '$.override.campaigns'), -1);
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.discretionary_discount')) <> 'NULL'
                   OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.campaigns')) <> 'ARRAY'
                   OR ov_camp_count <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Alternative override must select exactly one campaign';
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
                    IF sel_count <> ov_camp_count OR camp_count <> ov_camp_count THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Alternative override campaign mismatch';
                    END IF;
                    SELECT COUNT(*), COUNT(DISTINCT oc.cid) INTO matched, unique_lines
                    FROM JSON_TABLE(doc, '$.override.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) oc
                    JOIN JSON_TABLE(scen, '$.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) sc ON sc.cid=oc.cid;
                    IF matched <> ov_camp_count OR unique_lines <> ov_camp_count THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Alternative override campaign mismatch';
                    END IF;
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
            END IF;
        ELSEIF BINARY pver = 'bdt-net-v5' THEN
            IF NOT (BINARY ord_src <=> 'instagram') OR NEW.revision <= 1 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Preserved override allowed for amended Instagram orders only';
            END IF;
            SET sel_mode = JSON_VALUE(doc, '$.selection_mode');
            SET prov_kind = JSON_VALUE(doc, '$.provenance.kind');
            SET reason_code = JSON_VALUE(doc, '$.override.reason_code');
            IF NOT (BINARY JSON_VALUE(doc, '$.version') <=> 'bdt-net-v5')
               OR NOT (BINARY JSON_VALUE(doc, '$.currency') <=> 'BDT')
               OR NOT (CAST(JSON_VALUE(doc, '$.gross') AS SIGNED) <=> gross)
               OR NOT (BINARY sel_mode IN ('alternative', 'discretionary'))
               OR NOT (BINARY prov_kind IN ('preserved_override', 'preserved_override_winners'))
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.origin_attestation')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.amendment_attestation')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override')) <> 'OBJECT'
               OR NOT (BINARY JSON_VALUE(doc, '$.override.mode') <=> sel_mode)
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.origin_comparison')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.prior_comparison')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.historical_automatic')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.scenarios')) <> 'ARRAY' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved override structure';
            END IF;
            IF JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.amendment_attestation.commercial_terms_changed')) <> 'BOOLEAN'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.amendment_attestation.renewed_agreement_recorded')) <> 'BOOLEAN'
               OR NOT (BINARY JSON_VALUE(doc, '$.provenance.amendment_attestation.actor') <=> 'owner:1')
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.amendment_attestation.epoch')) <> 'INTEGER'
               OR CAST(JSON_VALUE(doc, '$.provenance.amendment_attestation.epoch') AS SIGNED) <= 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved amendment attestation';
            END IF;
            SET terms_changed = (JSON_VALUE(doc, '$.provenance.amendment_attestation.commercial_terms_changed') = 'true');
            IF (JSON_VALUE(doc, '$.provenance.amendment_attestation.renewed_agreement_recorded') = 'true') <> terms_changed
               OR NOT (BINARY JSON_VALUE(doc, '$.provenance.amendment_attestation.kind') <=> IF(terms_changed = 1, 'owner_attested_preserved_amendment', 'owner_recorded_preserved_amendment')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved amendment attestation';
            END IF;
            SET att_epoch = CAST(JSON_VALUE(doc, '$.provenance.amendment_attestation.epoch') AS UNSIGNED);
            IF NOT EXISTS (SELECT 1 FROM operations p JOIN users u ON u.id=1 AND u.epoch=att_epoch
                WHERE p.id=rev_op AND p.action='order.change' AND p.result IS NULL) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unauthorized preserved override operation';
            END IF;
            IF JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.amendment_attestation.recorded_at')) <> 'STRING'
               OR NOT (BINARY JSON_VALUE(doc, '$.provenance.amendment_attestation.recorded_at') <=> DATE_FORMAT(rev_agreed_at, '%Y-%m-%d %H:%i:%s.%f')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved amendment timestamp';
            END IF;
            IF JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.prior_revision')) <> 'INTEGER'
               OR CAST(JSON_VALUE(doc, '$.provenance.prior_revision') AS UNSIGNED) <> NEW.revision - 1
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.origin_revision')) <> 'INTEGER' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved override provenance';
            END IF;
            SET prior_pver = NULL;
            SET prior_doc = NULL;
            SELECT pricing_version, pricing, subtotal, total_min, total_max, fee_min, fee_max, delivery_agreed
                INTO prior_pver, prior_doc, prior_gross, prior_lo, prior_hi, prior_fmin, prior_fmax, prior_deliv_agreed
                FROM order_revisions WHERE order_id = NEW.order_id AND revision = NEW.revision - 1;
            IF prior_doc IS NULL OR NOT (BINARY prior_pver IN ('bdt-net-v4', 'bdt-net-v5'))
               OR NOT (BINARY JSON_VALUE(doc, '$.provenance.prior_seal') <=> SHA2(prior_doc, 256)) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved prior provenance';
            END IF;
            IF (gross <> prior_gross OR fmin <> prior_fmin OR fmax <> prior_fmax OR lo <> prior_lo OR hi <> prior_hi OR rev_deliv_agreed <> prior_deliv_agreed)
               AND terms_changed = 0 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Commercial amendment requires renewed agreement';
            END IF;
            SET origin_rev_no = CAST(JSON_VALUE(doc, '$.provenance.origin_revision') AS UNSIGNED);
            IF origin_rev_no < 1 OR origin_rev_no > NEW.revision - 1 THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved origin provenance';
            END IF;
            SET origin_pver = NULL;
            SET origin_doc = NULL;
            SELECT pricing_version, pricing, subtotal
                INTO origin_pver, origin_doc, origin_gross
                FROM order_revisions WHERE order_id = NEW.order_id AND revision = origin_rev_no;
            IF origin_doc IS NULL OR NOT (BINARY origin_pver <=> 'bdt-net-v4')
               OR NOT (BINARY JSON_VALUE(doc, '$.provenance.origin_seal') <=> SHA2(origin_doc, 256)) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved origin provenance';
            END IF;
            IF (BINARY prior_pver = 'bdt-net-v4' AND origin_rev_no <> NEW.revision - 1)
               OR (BINARY prior_pver = 'bdt-net-v5'
                   AND (origin_rev_no <> CAST(JSON_VALUE(prior_doc, '$.provenance.origin_revision') AS UNSIGNED)
                        OR NOT (BINARY JSON_VALUE(doc, '$.provenance.origin_seal') <=> JSON_VALUE(prior_doc, '$.provenance.origin_seal')))) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved origin chain';
            END IF;
            IF JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.origin_attestation.customer_agreed')) <> 'BOOLEAN'
               OR JSON_VALUE(doc, '$.provenance.origin_attestation.customer_agreed') <> 'true'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.origin_attestation.higher_payable_agreed')) <> 'BOOLEAN'
               OR NOT ((JSON_VALUE(doc, '$.provenance.origin_attestation.higher_payable_agreed') = 'true') <=> (JSON_VALUE(origin_doc, '$.override.attestation.higher_payable_agreed') = 'true'))
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.origin_attestation.delivery_benefit_loss_agreed')) <> 'BOOLEAN'
               OR NOT ((JSON_VALUE(doc, '$.provenance.origin_attestation.delivery_benefit_loss_agreed') = 'true') <=> (JSON_VALUE(origin_doc, '$.override.attestation.delivery_benefit_loss_agreed') = 'true'))
               OR NOT (BINARY JSON_VALUE(doc, '$.provenance.origin_attestation.kind') <=> JSON_VALUE(origin_doc, '$.override.attestation.kind'))
               OR NOT (BINARY JSON_VALUE(doc, '$.provenance.origin_attestation.actor') <=> JSON_VALUE(origin_doc, '$.override.attestation.actor'))
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.provenance.origin_attestation.epoch')) <> 'INTEGER'
               OR NOT (CAST(JSON_VALUE(doc, '$.provenance.origin_attestation.epoch') AS UNSIGNED) <=> CAST(JSON_VALUE(origin_doc, '$.override.attestation.epoch') AS UNSIGNED))
               OR NOT (BINARY JSON_VALUE(doc, '$.provenance.origin_attestation.recorded_at') <=> JSON_VALUE(origin_doc, '$.override.attestation.recorded_at')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Tampered preserved origin attestation';
            END IF;
            IF NOT (BINARY sel_mode <=> JSON_VALUE(origin_doc, '$.selection_mode'))
               OR NOT (BINARY reason_code <=> JSON_VALUE(origin_doc, '$.override.reason_code'))
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.reason_detail')) <> JSON_TYPE(JSON_EXTRACT(origin_doc, '$.override.reason_detail'))
               OR NOT (BINARY JSON_VALUE(doc, '$.override.reason_detail') <=> JSON_VALUE(origin_doc, '$.override.reason_detail'))
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.discretionary_discount')) <> JSON_TYPE(JSON_EXTRACT(origin_doc, '$.override.discretionary_discount'))
               OR NOT (JSON_VALUE(doc, '$.override.discretionary_discount') <=> JSON_VALUE(origin_doc, '$.override.discretionary_discount')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Tampered preserved override terms';
            END IF;
            SET ov_camp_count = COALESCE(JSON_LENGTH(doc, '$.override.campaigns'), -1);
            SET origin_camp_count = COALESCE(JSON_LENGTH(origin_doc, '$.override.campaigns'), -1);
            IF ov_camp_count <> origin_camp_count THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Tampered preserved override terms';
            END IF;
            IF ov_camp_count > 0 THEN
                SELECT COUNT(*), COUNT(DISTINCT nc.cid) INTO matched, unique_lines
                FROM JSON_TABLE(doc, '$.override.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) nc
                JOIN JSON_TABLE(origin_doc, '$.override.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) oc ON oc.cid = nc.cid;
                IF matched <> ov_camp_count OR unique_lines <> ov_camp_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Tampered preserved override terms';
                END IF;
            END IF;
            SET app_count = COALESCE(JSON_LENGTH(doc, '$.applicable'), -1);
            IF app_count < 0 OR JSON_TYPE(JSON_EXTRACT(doc, '$.applicable')) <> 'ARRAY' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved applicable offers';
            END IF;
            IF app_count > 0 THEN
                SELECT COUNT(*), COUNT(DISTINCT v.campaign) INTO matched, unique_lines
                FROM JSON_TABLE(doc, '$.applicable[*]' COLUMNS(
                    cid BIGINT PATH '$.campaign', ver INT PATH '$.version'
                )) x JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver AND v.state='published';
                IF matched <> app_count OR unique_lines <> app_count THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved applicable offers';
                END IF;
            END IF;
            SET compat_ver = JSON_VALUE(doc, '$.compatibility.version');
            SET origin_compat_ver = JSON_VALUE(origin_doc, '$.compatibility.version');
            SET pair_count = COALESCE(JSON_LENGTH(doc, '$.compatibility.pairs'), -1);
            IF pair_count < 0 OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility')) <> 'OBJECT'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.pairs')) <> 'ARRAY'
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.version')) <> JSON_TYPE(JSON_EXTRACT(origin_doc, '$.compatibility.version'))
               OR NOT (compat_ver <=> origin_compat_ver) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved compatibility';
            END IF;
            IF compat_ver IS NULL THEN
                IF pair_count <> 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing offer compatibility anchor';
                END IF;
                SET adv_app_count = 0;
                IF app_count > 0 THEN
                    SELECT COUNT(*) INTO adv_app_count
                    FROM JSON_TABLE(doc, '$.applicable[*]' COLUMNS(cid BIGINT PATH '$.campaign', ver INT PATH '$.version')) x
                    JOIN offer_versions v ON v.campaign=x.cid AND v.version=x.ver
                    WHERE JSON_VALUE(v.definition, '$.type') IN ('bxgy', 'mix_match');
                END IF;
                IF adv_app_count > 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing offer compatibility anchor';
                END IF;
            ELSE
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.compatibility.version')) <> 'INTEGER'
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
            IF NOT (n=expected AND JSON_LENGTH(doc,'$.scenarios') <=> expected)
               OR NOT (LEAST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmin)
               OR NOT (GREATEST(CAST(JSON_VALUE(doc,'$.scenarios[0].fee') AS SIGNED),CAST(JSON_VALUE(doc,'$.scenarios[last].fee') AS SIGNED)) <=> fmax) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved net totals';
            END IF;
            IF NOT (CAST(JSON_VALUE(doc, '$.origin_comparison.origin_gross') AS SIGNED) <=> origin_gross)
               OR NOT (JSON_LENGTH(doc, '$.origin_comparison.automatic_scenarios') <=> expected)
               OR NOT (JSON_LENGTH(doc, '$.origin_comparison.agreed_scenarios') <=> expected)
               OR NOT (JSON_LENGTH(doc, '$.origin_comparison.comparison') <=> expected) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved origin comparison';
            END IF;
            SELECT COUNT(*) INTO matched
              FROM JSON_TABLE(doc, '$.origin_comparison.automatic_scenarios[*]' COLUMNS(
                  ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                  fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
              )) a
              JOIN JSON_TABLE(doc, '$.origin_comparison.agreed_scenarios[*]' COLUMNS(
                  ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                  fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
              )) g ON g.ord=a.ord
              JOIN JSON_TABLE(doc, '$.origin_comparison.comparison[*]' COLUMNS(
                  ord FOR ORDINALITY, gross_fee BIGINT PATH '$.gross_fee',
                  auto_disc BIGINT PATH '$.automatic_merchandise_discount', auto_deliv BIGINT PATH '$.automatic_delivery_benefit',
                  auto_fee BIGINT PATH '$.automatic_fee', auto_net BIGINT PATH '$.automatic_net', auto_total BIGINT PATH '$.automatic_total',
                  prop_disc BIGINT PATH '$.proposed_merchandise_discount', prop_deliv BIGINT PATH '$.proposed_delivery_benefit',
                  prop_fee BIGINT PATH '$.proposed_fee', prop_net BIGINT PATH '$.proposed_net', prop_total BIGINT PATH '$.proposed_total',
                  delta BIGINT PATH '$.payable_delta', higher TINYINT PATH '$.higher_payable',
                  rem_deliv TINYINT PATH '$.removes_delivery_benefit', deliv_lost BIGINT PATH '$.delivery_benefit_lost'
              )) c ON c.ord=a.ord
              JOIN JSON_TABLE(doc, '$.scenarios[*]' COLUMNS(
                  ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee'
              )) s ON s.ord=a.ord
              WHERE a.raw_fee=s.raw_fee AND g.raw_fee=s.raw_fee AND c.gross_fee=s.raw_fee
                AND EXISTS (SELECT 1 FROM JSON_TABLE(origin_doc, '$.automatic.scenarios[*]' COLUMNS(
                    raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery', fee BIGINT PATH '$.fee',
                    discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
                )) oa WHERE oa.raw_fee=a.raw_fee AND oa.saving=a.saving AND oa.fee=a.fee AND oa.discount=a.discount AND oa.net=a.net AND oa.payable=a.payable)
                AND EXISTS (SELECT 1 FROM JSON_TABLE(origin_doc, '$.scenarios[*]' COLUMNS(
                    raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery', fee BIGINT PATH '$.fee',
                    discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
                )) og WHERE og.raw_fee=g.raw_fee AND og.saving=g.saving AND og.fee=g.fee AND og.discount=g.discount AND og.net=g.net AND og.payable=g.payable)
                AND c.auto_disc=a.discount AND c.auto_deliv=a.saving AND c.auto_fee=a.fee AND c.auto_net=a.net AND c.auto_total=a.payable
                AND c.prop_disc=g.discount AND c.prop_deliv=g.saving AND c.prop_fee=g.fee AND c.prop_net=g.net AND c.prop_total=g.payable
                AND c.delta=g.payable-a.payable
                AND c.higher=IF(g.payable>a.payable, 1, 0)
                AND c.rem_deliv=IF(a.saving>0 AND g.saving<a.saving, 1, 0)
                AND c.deliv_lost=GREATEST(0, a.saving-g.saving);
            IF matched <> expected THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved origin comparison';
            END IF;
            IF NOT (CAST(JSON_VALUE(doc, '$.prior_comparison.prior_gross') AS SIGNED) <=> prior_gross)
               OR JSON_TYPE(JSON_EXTRACT(doc, '$.prior_comparison.prior_delivery_agreed')) <> 'BOOLEAN'
               OR NOT ((JSON_VALUE(doc, '$.prior_comparison.prior_delivery_agreed') = 'true') <=> prior_deliv_agreed)
               OR NOT (CAST(JSON_VALUE(doc, '$.prior_comparison.prior_total_min') AS SIGNED) <=> prior_lo)
               OR NOT (CAST(JSON_VALUE(doc, '$.prior_comparison.prior_total_max') AS SIGNED) <=> prior_hi)
               OR NOT (JSON_LENGTH(doc, '$.prior_comparison.comparison') <=> expected) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved prior comparison';
            END IF;
            SELECT COUNT(*) INTO matched
              FROM JSON_TABLE(doc, '$.scenarios[*]' COLUMNS(
                  ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                  fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
              )) p
              JOIN JSON_TABLE(doc, '$.prior_comparison.comparison[*]' COLUMNS(
                  ord FOR ORDINALITY, gross_fee BIGINT PATH '$.gross_fee',
                  pr_disc BIGINT PATH '$.prior_merchandise_discount', pr_deliv BIGINT PATH '$.prior_delivery_benefit',
                  pr_fee BIGINT PATH '$.prior_fee', pr_net BIGINT PATH '$.prior_net', pr_total BIGINT PATH '$.prior_total',
                  prop_disc BIGINT PATH '$.proposed_merchandise_discount', prop_deliv BIGINT PATH '$.proposed_delivery_benefit',
                  prop_fee BIGINT PATH '$.proposed_fee', prop_net BIGINT PATH '$.proposed_net', prop_total BIGINT PATH '$.proposed_total',
                  delta BIGINT PATH '$.payable_delta', higher TINYINT PATH '$.higher_payable',
                  rem_deliv TINYINT PATH '$.removes_delivery_benefit', deliv_lost BIGINT PATH '$.delivery_benefit_lost'
              )) c ON c.ord=p.ord
              WHERE c.gross_fee=p.raw_fee
                AND EXISTS (SELECT 1 FROM JSON_TABLE(prior_doc, '$.scenarios[*]' COLUMNS(
                    raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery', fee BIGINT PATH '$.fee',
                    discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
                )) ps WHERE ps.raw_fee=c.gross_fee AND ps.saving=c.pr_deliv AND ps.fee=c.pr_fee AND ps.discount=c.pr_disc AND ps.net=c.pr_net AND ps.payable=c.pr_total)
                AND c.pr_total=c.pr_net+c.pr_fee AND c.pr_net+c.pr_disc=prior_gross
                AND c.prop_disc=p.discount AND c.prop_deliv=p.saving AND c.prop_fee=p.fee AND c.prop_net=p.net AND c.prop_total=p.payable
                AND c.delta=p.payable-c.pr_total
                AND c.higher=IF(p.payable>c.pr_total, 1, 0)
                AND c.rem_deliv=IF(c.pr_deliv>0 AND p.saving<c.pr_deliv, 1, 0)
                AND c.deliv_lost=GREATEST(0, c.pr_deliv-p.saving);
            IF matched <> expected THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved prior comparison';
            END IF;
            SET hist_status = JSON_VALUE(doc, '$.historical_automatic.status');
            IF BINARY hist_status = 'basis_differs' THEN
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.historical_automatic.scenarios')) <> 'NULL'
                   OR JSON_TYPE(JSON_EXTRACT(doc, '$.historical_automatic.comparison')) <> 'NULL' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved historical comparison';
                END IF;
            ELSEIF BINARY hist_status = 'equivalent' THEN
                SELECT COUNT(*) INTO matched FROM JSON_TABLE(doc, '$.historical_automatic.scenarios[*]' COLUMNS(
                    ord FOR ORDINALITY,
                    raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery', fee BIGINT PATH '$.fee',
                    discount BIGINT PATH '$.discount', exact_bps BIGINT PATH '$.exact_discount_bps',
                    net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
                )) x
                WHERE x.payable=x.net+x.fee AND x.net>=0 AND x.net+x.discount=gross
                  AND x.raw_fee=x.fee+x.saving AND x.fee>=0 AND x.saving>=0 AND x.discount>=0
                  AND x.exact_bps>=0 AND x.saving MOD 100=0 AND x.fee MOD 100=0 AND x.discount MOD 100=0
                  AND IF(x.exact_bps=0, 0, ((x.exact_bps-1) DIV 10000 + 1)*100) = x.discount;
                IF matched <> expected
                   OR NOT (JSON_LENGTH(doc, '$.historical_automatic.scenarios') <=> expected)
                   OR NOT (JSON_LENGTH(doc, '$.historical_automatic.comparison') <=> expected) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved historical comparison';
                END IF;
                SELECT COUNT(*) INTO matched
                  FROM JSON_TABLE(doc, '$.historical_automatic.scenarios[*]' COLUMNS(
                      ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                      fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
                  )) a
                  JOIN JSON_TABLE(doc, '$.scenarios[*]' COLUMNS(
                      ord FOR ORDINALITY, raw_fee BIGINT PATH '$.gross_fee', saving BIGINT PATH '$.delivery',
                      fee BIGINT PATH '$.fee', discount BIGINT PATH '$.discount', net BIGINT PATH '$.net', payable BIGINT PATH '$.total'
                  )) p ON p.ord=a.ord
                  JOIN JSON_TABLE(doc, '$.historical_automatic.comparison[*]' COLUMNS(
                      ord FOR ORDINALITY, gross_fee BIGINT PATH '$.gross_fee',
                      auto_disc BIGINT PATH '$.automatic_merchandise_discount', auto_deliv BIGINT PATH '$.automatic_delivery_benefit',
                      auto_fee BIGINT PATH '$.automatic_fee', auto_net BIGINT PATH '$.automatic_net', auto_total BIGINT PATH '$.automatic_total',
                      prop_disc BIGINT PATH '$.proposed_merchandise_discount', prop_deliv BIGINT PATH '$.proposed_delivery_benefit',
                      prop_fee BIGINT PATH '$.proposed_fee', prop_net BIGINT PATH '$.proposed_net', prop_total BIGINT PATH '$.proposed_total',
                      delta BIGINT PATH '$.payable_delta', higher TINYINT PATH '$.higher_payable',
                      rem_deliv TINYINT PATH '$.removes_delivery_benefit', deliv_lost BIGINT PATH '$.delivery_benefit_lost'
                  )) c ON c.ord=a.ord
                  WHERE a.raw_fee=p.raw_fee AND c.gross_fee=p.raw_fee
                    AND c.auto_disc=a.discount AND c.auto_deliv=a.saving AND c.auto_fee=a.fee AND c.auto_net=a.net AND c.auto_total=a.payable
                    AND c.prop_disc=p.discount AND c.prop_deliv=p.saving AND c.prop_fee=p.fee AND c.prop_net=p.net AND c.prop_total=p.payable
                    AND c.delta=p.payable-a.payable
                    AND c.higher=IF(p.payable>a.payable, 1, 0)
                    AND c.rem_deliv=IF(a.saving>0 AND p.saving<a.saving, 1, 0)
                    AND c.deliv_lost=GREATEST(0, a.saving-p.saving);
                IF matched <> expected THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved historical comparison';
                END IF;
            ELSE
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved historical comparison';
            END IF;
            IF BINARY sel_mode = 'discretionary' THEN
                IF NOT (BINARY prov_kind <=> 'preserved_override')
                   OR gross <> origin_gross
                   OR ov_camp_count <> 0
                   OR JSON_TYPE(JSON_EXTRACT(doc, '$.override.discretionary_discount')) <> 'INTEGER' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved discretionary parameters';
                END IF;
                SET disc_arg = CAST(JSON_VALUE(doc, '$.override.discretionary_discount') AS SIGNED);
                IF disc_arg < 0 OR disc_arg > gross OR disc_arg MOD 100 <> 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Discretionary discount out of bounds';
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
                    IF sel_count <> 0 OR camp_count <> 0 OR s_deliv <> 0 OR s_disc <> disc_arg
                       OR s_bps <> (disc_arg DIV 100) * 10000 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary scenario totals';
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
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary line allocations';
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
                      WHERE seg.sfrom=seg.expected_from AND seg.sq>0 AND seg.sfrom+seg.sq-1<=seg.quantity
                        AND seg.unet>=0 AND seg.udisc>=0 AND seg.unet MOD 100=0 AND seg.udisc MOD 100=0 AND seg.unet+seg.udisc=seg.unit_price
                        AND seg.scid IS NULL AND seg.sver IS NULL
                        AND ((seg.srole='unused' AND seg.udisc=0) OR (seg.srole='discretionary' AND seg.udisc>0))
                        AND (seg.udisc DIV 100) BETWEEN
                            ((CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0))) DIV CAST(gross DIV 100 AS DECIMAL(38,0)))
                            AND ((CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0))) DIV CAST(gross DIV 100 AS DECIMAL(38,0)))
                                + IF(MOD(CAST(seg.unit_price DIV 100 AS DECIMAL(38,0)) * CAST(disc_arg DIV 100 AS DECIMAL(38,0)), CAST(gross DIV 100 AS DECIMAL(38,0))) > 0, 1, 0);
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
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid discretionary unit segments';
                    END IF;
                END WHILE;
            ELSE
                IF JSON_TYPE(JSON_EXTRACT(doc, '$.override.discretionary_discount')) <> 'NULL'
                   OR ov_camp_count < 1 OR ov_camp_count > 4 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid preserved alternative parameters';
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
                    IF sel_count <> ov_camp_count OR camp_count <> ov_camp_count THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Preserved override campaign mismatch';
                    END IF;
                    SELECT COUNT(*), COUNT(DISTINCT oc.cid) INTO matched, unique_lines
                    FROM JSON_TABLE(doc, '$.override.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) oc
                    JOIN JSON_TABLE(scen, '$.campaigns[*]' COLUMNS(cid BIGINT PATH '$')) sc ON sc.cid=oc.cid;
                    IF matched <> ov_camp_count OR unique_lines <> ov_camp_count THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Preserved override campaign mismatch';
                    END IF;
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
            END IF;
        ELSE
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unsupported pricing version';
        END IF;
    END IF;
END
SQL;

    private const FINANCE_V4 = <<<'SQL'
BEGIN
    IF NEW.kind='terms' AND NOT EXISTS (SELECT 1 FROM order_revisions r
        WHERE r.order_id=NEW.order_id AND r.revision=NEW.revision AND r.operation_id=NEW.operation_id
        AND ((BINARY r.pricing_version='bdt-whole-v1' AND r.pricing IS NULL AND JSON_VALUE(NEW.allocation,'$.version')=1)
          OR (BINARY r.pricing_version='bdt-net-v2' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=2
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256))
          OR (BINARY r.pricing_version='bdt-net-v3' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=3
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256))
          OR (BINARY r.pricing_version='bdt-net-v4' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=4
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256)))) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unsealed financial allocation';
    END IF;
END
SQL;

    private const FINANCE_V5 = <<<'SQL'
BEGIN
    IF NEW.kind='terms' AND NOT EXISTS (SELECT 1 FROM order_revisions r
        WHERE r.order_id=NEW.order_id AND r.revision=NEW.revision AND r.operation_id=NEW.operation_id
        AND ((BINARY r.pricing_version='bdt-whole-v1' AND r.pricing IS NULL AND JSON_VALUE(NEW.allocation,'$.version')=1)
          OR (BINARY r.pricing_version='bdt-net-v2' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=2
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256))
          OR (BINARY r.pricing_version='bdt-net-v3' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=3
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256))
          OR (BINARY r.pricing_version='bdt-net-v4' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=4
            AND BINARY JSON_VALUE(NEW.allocation,'$.seal')=SHA2(r.pricing,256))
          OR (BINARY r.pricing_version='bdt-net-v5' AND r.pricing IS NOT NULL AND JSON_VALUE(NEW.allocation,'$.version')=5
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
        $v4Check = self::checkExpression(self::TOTALS_V4);
        $v5Check = self::checkExpression(self::TOTALS_V5);
        $ddl = Definition::of('order_revisions');
        if (str_contains($ddl, 'CONSTRAINT `revision_amounts` CHECK ('.$v4Check.')')) {
            DB::statement("ALTER TABLE order_revisions DROP CONSTRAINT revision_amounts, ADD CONSTRAINT revision_amounts CHECK ($v5Check)");
            $ddl = Definition::of('order_revisions');
        }
        if (! str_contains($ddl, '`pricing` longtext,')
            || ! str_contains($ddl, 'CONSTRAINT `revision_amounts` CHECK ('.$v5Check.')')) {
            throw new RuntimeException('Unexpected preserved override schema.');
        }

        foreach ([
            'net_seal' => ['order_seals', 'INSERT', self::SEAL_V5, self::SEAL_V4],
            'net_terms' => ['financial_events', 'INSERT', self::FINANCE_V5, self::FINANCE_V4],
        ] as $name => [$table, $verb, $body, $previous]) {
            $trigger = DB::selectOne('SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?', [$name]);
            if ($trigger && $trigger->EVENT_OBJECT_TABLE === $table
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
        if (DB::table('order_revisions')->where('pricing_version', 'bdt-net-v5')->exists()) {
            throw new RuntimeException('Preserve preserved override history.');
        }
        DB::statement('DROP TRIGGER net_terms');
        DB::statement('DROP TRIGGER net_seal');
        $v4Check = self::checkExpression(self::TOTALS_V4);
        DB::statement("ALTER TABLE order_revisions DROP CONSTRAINT revision_amounts, ADD CONSTRAINT revision_amounts CHECK ($v4Check)");
        DB::unprepared('CREATE TRIGGER net_seal BEFORE INSERT ON order_seals FOR EACH ROW '.self::SEAL_V4);
        DB::unprepared('CREATE TRIGGER net_terms BEFORE INSERT ON financial_events FOR EACH ROW '.self::FINANCE_V4);
    }
};
