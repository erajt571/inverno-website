<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Frozen MariaDB 11.4 definitions. Each CREATE is a single DDL statement.
    // Compare SHOW CREATE before resuming, including indexes, FKs and checks.
    private const NAMES = <<<'SQL'
CREATE TABLE `order_names` (
  `revision_id` bigint(20) unsigned NOT NULL,
  `digest` char(64) NOT NULL,
  PRIMARY KEY (`digest`,`revision_id`),
  KEY `order_names_revision_id_foreign` (`revision_id`),
  CONSTRAINT `order_names_revision_id_foreign` FOREIGN KEY (`revision_id`) REFERENCES `order_revisions` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const EVENTS = <<<'SQL'
CREATE TABLE `link_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `operation_id` char(64) NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `revision` int(10) unsigned NOT NULL,
  `actor` varchar(32) NOT NULL,
  `owner_epoch` int(10) unsigned NOT NULL,
  `credential_epoch` int(10) unsigned NOT NULL,
  `action` varchar(12) NOT NULL,
  `contact_verified` tinyint(1) NOT NULL,
  `created_at` timestamp(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `link_events_operation_id_unique` (`operation_id`),
  KEY `link_events_order_id_foreign` (`order_id`),
  CONSTRAINT `link_events_operation_id_foreign` FOREIGN KEY (`operation_id`) REFERENCES `operations` (`id`),
  CONSTRAINT `link_events_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`),
  CONSTRAINT `CONSTRAINT_1` CHECK (`action` = 'revoke' or `action` in ('copy','replace') and `contact_verified` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL;

    private const IMMUTABLE = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable link history'";

    public function up(): void
    {
        // Offline only. A wrong key or invalid name must fail before any DDL.
        $this->names(false);
        $column = DB::selectOne("SHOW FULL COLUMNS FROM order_revisions WHERE Field = 'bag_revision'");
        if ($column && ($column->Type !== 'uuid' || $column->Null !== 'YES' || $column->Default !== null
            || $column->Extra !== '' || $column->Key !== '' || $column->Comment !== '')) {
            throw new RuntimeException('Unexpected bag_revision definition.');
        }
        $names = $this->definition('order_names');
        if ($names !== null && $names !== self::NAMES) {
            throw new RuntimeException('Unexpected order_names definition.');
        }
        $events = $this->definition('link_events');
        $beforeCheck = preg_replace('/,\n  CONSTRAINT `CONSTRAINT_1` CHECK .*\n/', "\n", self::EVENTS);
        if ($events !== null && ! in_array($events, [self::EVENTS, $beforeCheck], true)) {
            throw new RuntimeException('Unexpected link_events definition.');
        }
        $triggers = [];
        foreach (DB::select("SELECT * FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
            AND (EVENT_OBJECT_TABLE = 'link_events' OR TRIGGER_NAME IN ('link_events_no_UPDATE','link_events_no_DELETE'))") as $row) {
            $verb = $row->EVENT_MANIPULATION;
            if ($row->EVENT_OBJECT_TABLE !== 'link_events' || ! in_array($verb, ['UPDATE', 'DELETE'], true)
                || $row->TRIGGER_NAME !== "link_events_no_$verb" || $row->ACTION_TIMING !== 'BEFORE'
                || $row->ACTION_STATEMENT !== self::IMMUTABLE) {
                throw new RuntimeException('Unexpected link_events trigger.');
            }
            $triggers[$verb] = true;
        }
        if (! $column) {
            Schema::table('order_revisions', fn (Blueprint $t) => $t->uuid('bag_revision')->nullable());
        }
        if ($names === null) {
            DB::statement(self::NAMES);
        }
        if ($events === null) {
            DB::statement(self::EVENTS);
        } elseif ($events === $beforeCheck) {
            DB::statement("ALTER TABLE link_events ADD CHECK (action = 'revoke' OR (action IN ('copy','replace') AND contact_verified = 1))");
        }
        foreach (['UPDATE', 'DELETE'] as $verb) {
            if (! isset($triggers[$verb])) {
                DB::unprepared("CREATE TRIGGER link_events_no_$verb BEFORE $verb ON link_events FOR EACH ROW ".self::IMMUTABLE);
            }
        }
        $this->names(true);
    }

    private function definition(string $table): ?string
    {
        if (! Schema::hasTable($table)) {
            return null;
        }

        return preg_replace('/ AUTO_INCREMENT=\d+/', '', DB::selectOne("SHOW CREATE TABLE `$table`")->{'Create Table'});
    }

    private function names(bool $write): void
    {
        DB::table('order_revisions as r')->join('orders as o', fn ($join) => $join->on('o.id', 'r.order_id')->on('o.revision', 'r.revision'))
            ->select('r.id', 'r.contact', 'r.phone_index')->chunkById(100, function ($rows) use ($write) {
                foreach ($rows as $row) {
                    $contact = json_decode(Crypt::decryptString($row->contact), true, flags: JSON_THROW_ON_ERROR);
                    $name = $contact['name'] ?? null;
                    if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 100 || ! is_string($contact['phone'] ?? null)
                        || ! hash_equals($row->phone_index, hash_hmac('sha256', "phone\0".$contact['phone'], Crypt::getKey()))) {
                        throw new RuntimeException('Invalid sealed contact or index key.');
                    }
                    if (! $write) {
                        continue;
                    }
                    $keys = array_unique(array_map(fn ($word) => hash_hmac('sha256', "name\0".mb_strtolower(
                        trim((string) preg_replace('/\s+/u', ' ', $word))), Crypt::getKey()), [$name, ...explode(' ', $name)]));
                    $existing = DB::table('order_names')->where('revision_id', $row->id)->pluck('digest')->all();
                    if (array_diff($existing, $keys)) {
                        throw new RuntimeException('Unexpected order_names digest.');
                    }
                    foreach (array_diff($keys, $existing) as $digest) {
                        DB::table('order_names')->insert(['revision_id' => $row->id, 'digest' => $digest]);
                    }
                }
            }, 'r.id', 'id');
    }

    public function down(): void
    {
        if (DB::table('link_events')->exists() || DB::table('order_revisions')->whereNotNull('bag_revision')->exists()) {
            throw new RuntimeException('Preserve link history and receipt identity.');
        }
        Schema::drop('link_events');
        Schema::drop('order_names');
        Schema::table('order_revisions', fn (Blueprint $t) => $t->dropColumn('bag_revision'));
    }
};
