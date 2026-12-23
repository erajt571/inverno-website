<?php

use App\Integrity\Definition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // No rewrite or backfill of earlier financial events. Missing pre-017
    // read snapshots fall back to validated ledger replay.
    private const TABLES = [
        'redx_entries' => <<<'SQL'
CREATE TABLE `redx_entries` (
  `seq` bigint unsigned NOT NULL,
  `operation_id` char(64) NOT NULL,
  `actor` varchar(32) NOT NULL,
  `epoch` bigint unsigned NOT NULL,
  `kind` varchar(16) NOT NULL,
  `prior` bigint unsigned DEFAULT NULL,
  `data` longtext NOT NULL,
  `created_at` datetime(6) NOT NULL,
  PRIMARY KEY (`seq`),
  UNIQUE KEY `redx_operation` (`operation_id`),
  KEY `redx_prior` (`prior`),
  CONSTRAINT `redx_operation` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `redx_prior` FOREIGN KEY (`prior`) REFERENCES `redx_entries` (`seq`),
  CONSTRAINT `redx_values` CHECK (((`seq` > 0) and (`epoch` > 0) and json_valid(`data`) and (`kind` in (_utf8mb4'batch',_utf8mb4'cost',_utf8mb4'days',_utf8mb4'blocked',_utf8mb4'correct',_utf8mb4'confirm')) and ((`prior` is null) or (`prior` < `seq`))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
        'redx_snapshots' => <<<'SQL'
CREATE TABLE `redx_snapshots` (
  `operation_id` char(64) NOT NULL,
  `shipments` longtext NOT NULL,
  PRIMARY KEY (`operation_id`),
  CONSTRAINT `redx_source` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `redx_json` CHECK (json_valid(`shipments`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL,
    ];

    private const GUARDS = [
        'redx_entries' => <<<'SQL'
BEGIN
    IF NEW.actor<>'owner:1' OR NOT EXISTS (SELECT 1 FROM operations p JOIN users u ON u.id=1 AND u.epoch=NEW.epoch
        WHERE p.id=NEW.operation_id AND p.result IS NULL
        AND p.action=IF(NEW.kind IN ('blocked','correct'),'order.change','redx.record')) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid REDX operation';
    END IF;
END
SQL,
        'redx_snapshots' => <<<'SQL'
BEGIN
    IF NOT EXISTS (SELECT 1 FROM operations p JOIN parcel_reports r ON p.id=r.operation_id
        WHERE p.id=NEW.operation_id AND p.action='order.change' AND p.result IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid shipment source';
    END IF;
END
SQL,
    ];

    public function up(): void
    {
        foreach (self::TABLES as $name => $sql) {
            if (! Schema::hasTable($name)) {
                DB::statement($sql);
            }
            if (Definition::of($name) !== $sql) {
                throw new RuntimeException("Unexpected $name definition.");
            }
            $guards = DB::select('SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=?', [$name]);
            $missing = ['INSERT' => self::GUARDS[$name], 'UPDATE' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Immutable REDX history'"];
            $missing['DELETE'] = $missing['UPDATE'];
            foreach ($guards as $guard) {
                $event = $guard->EVENT_MANIPULATION;
                if ($guard->TRIGGER_NAME !== $name.'_'.$event || $guard->ACTION_TIMING !== 'BEFORE'
                    || ($missing[$event] ?? null) !== $guard->ACTION_STATEMENT) {
                    throw new RuntimeException("Unexpected $name trigger.");
                }
                unset($missing[$event]);
            }
            foreach ($missing as $event => $body) {
                DB::unprepared("CREATE TRIGGER {$name}_$event BEFORE $event ON $name FOR EACH ROW $body");
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('redx_entries') && DB::table('redx_entries')->exists()) {
            throw new RuntimeException('Preserve REDX history.');
        }
        foreach (array_keys(self::TABLES) as $name) {
            Schema::dropIfExists($name);
        }
    }
};
