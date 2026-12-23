<?php

use App\Integrity\Definition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = <<<'SQL'
CREATE TABLE `payment_corrections` (
  `order_id` bigint unsigned NOT NULL,
  `seq` int unsigned NOT NULL,
  `anchor` int unsigned NOT NULL,
  `original` int unsigned NOT NULL,
  `prior` int unsigned DEFAULT NULL,
  `operation_id` char(64) NOT NULL,
  `epoch` bigint unsigned NOT NULL,
  `created_at` datetime(6) NOT NULL,
  `amount` bigint NOT NULL,
  `decision` varchar(12) NOT NULL,
  `reason` varchar(160) DEFAULT NULL,
  `proof` text NOT NULL,
  `event_hash` char(64) DEFAULT NULL,
  `seal` char(64) NOT NULL,
  PRIMARY KEY (`order_id`,`seq`),
  UNIQUE KEY `correction_op` (`operation_id`),
  UNIQUE KEY `correction_prior` (`order_id`,`prior`),
  KEY `correction_anchor` (`order_id`,`anchor`),
  KEY `correction_original` (`order_id`,`original`),
  CONSTRAINT `correction_anchor` FOREIGN KEY (`order_id`, `anchor`) REFERENCES `financial_events` (`order_id`, `entry`),
  CONSTRAINT `correction_op` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `correction_original` FOREIGN KEY (`order_id`, `original`) REFERENCES `financial_events` (`order_id`, `entry`),
  CONSTRAINT `correction_prior` FOREIGN KEY (`order_id`, `prior`) REFERENCES `payment_corrections` (`order_id`, `seq`),
  CONSTRAINT `correction_bounds` CHECK (((`seq` > 0) and (`original` <= `anchor`) and (`amount` between 1 and 9007199254740991) and (`epoch` > 0) and (`decision` in (_utf8mb4'applied',_utf8mb4'blocked',_utf8mb4'cleared')) and ((`decision` = _utf8mb4'applied') = (`event_hash` is not null)) and ((`decision` = _utf8mb4'blocked') = (`reason` is not null)) and ((`decision` <> _utf8mb4'cleared') or (`prior` is not null)) and ((`prior` is null) or (`prior` < `seq`))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const IMMUTABLE = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Immutable correction evidence'";

    private const INSERT = <<<'SQL'
BEGIN
    IF NOT EXISTS (SELECT 1 FROM operations p JOIN users u ON u.id=1 AND u.epoch=NEW.epoch
        JOIN financial_events f ON f.order_id=NEW.order_id AND f.entry=NEW.original
        WHERE p.id=NEW.operation_id AND p.action='order.change' AND p.result IS NULL
          AND f.kind IN ('receipt','refund') AND NEW.amount<=f.amount)
       OR NEW.anchor<>(SELECT MAX(entry) FROM financial_events WHERE order_id=NEW.order_id)
       OR NEW.seq<>(SELECT COALESCE(MAX(seq),0)+1 FROM payment_corrections WHERE order_id=NEW.order_id)
       OR (NEW.prior IS NOT NULL AND NOT EXISTS (SELECT 1 FROM payment_corrections b
           WHERE b.order_id=NEW.order_id AND b.seq=NEW.prior AND b.decision='blocked'
             AND b.original=NEW.original AND b.amount=NEW.amount))
       OR (NEW.decision='blocked' AND NEW.prior IS NOT NULL)
       OR CHAR_LENGTH(NEW.proof)=0 OR NEW.seal NOT REGEXP '^[a-f0-9]{64}$' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid correction evidence';
    END IF;
END
SQL;

    private const GUARD = <<<'SQL'
BEGIN
    IF NEW.kind='reverse' THEN
        IF NOT (JSON_VALUE(NEW.allocation,'$.version') <=> 6)
           OR NOT EXISTS (SELECT 1 FROM payment_corrections c JOIN financial_events f
             ON f.order_id=c.order_id AND f.entry=c.original
             WHERE c.operation_id=NEW.operation_id AND c.order_id=NEW.order_id AND c.original=NEW.original
               AND c.anchor=NEW.entry-1 AND c.epoch=NEW.epoch AND c.created_at=NEW.created_at
               AND c.decision='applied' AND c.amount=NEW.amount AND BINARY c.proof=BINARY NEW.proof
               AND c.amount<=f.amount-(SELECT COALESCE(SUM(r.amount),0) FROM financial_events r
                    WHERE r.order_id=c.order_id AND r.original=c.original)) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Missing matched correction';
        END IF;
    ELSEIF EXISTS (SELECT 1 FROM payment_corrections c WHERE c.operation_id=NEW.operation_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected correction operation';
    END IF;
END
SQL;

    public function up(): void
    {
        if (! Schema::hasTable('payment_corrections')) {
            DB::statement(self::TABLE);
        }
        if (Definition::of('payment_corrections') !== self::TABLE) {
            throw new RuntimeException('Unexpected payment_corrections definition.');
        }
        $guards = [
            'correction_insert' => ['payment_corrections', 'INSERT', self::INSERT],
            'correction_update' => ['payment_corrections', 'UPDATE', self::IMMUTABLE],
            'correction_delete' => ['payment_corrections', 'DELETE', self::IMMUTABLE],
            'correction_guard' => ['financial_events', 'INSERT', self::GUARD],
        ];
        foreach (DB::select("SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND (EVENT_OBJECT_TABLE='payment_corrections' OR TRIGGER_NAME='correction_guard')") as $row) {
            if ($row->ACTION_TIMING !== 'BEFORE' || ($guards[$row->TRIGGER_NAME] ?? null) !== [$row->EVENT_OBJECT_TABLE, $row->EVENT_MANIPULATION, $row->ACTION_STATEMENT]) {
                throw new RuntimeException('Unexpected correction trigger.');
            }
            unset($guards[$row->TRIGGER_NAME]);
        }
        foreach ($guards as $name => [$table, $verb, $body]) {
            DB::unprepared("CREATE TRIGGER $name BEFORE $verb ON $table FOR EACH ROW $body");
        }
    }

    public function down(): void
    {
        if ((Schema::hasTable('payment_corrections') && DB::table('payment_corrections')->exists())
            || DB::table('financial_events')->where('kind', 'reverse')->whereRaw("JSON_VALUE(allocation,'$.version')=6")->exists()) {
            throw new RuntimeException('Preserve correction history.');
        }
        DB::statement('DROP TRIGGER IF EXISTS correction_guard');
        Schema::dropIfExists('payment_corrections');
    }
};
