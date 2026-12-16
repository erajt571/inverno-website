<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Each step is one DDL statement and is skipped when already present, so an
    // interrupted run resumes. Outbox rows become append-only with a one-way
    // processed mark; there is still no consumer and nothing is marked delivered.
    private const TRIGGERS = [
        'outbox_no_DELETE' => "CREATE TRIGGER outbox_no_DELETE BEFORE DELETE ON outbox FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Outbox history is retained'",
        'outbox_lifecycle' => "CREATE TRIGGER outbox_lifecycle BEFORE UPDATE ON outbox FOR EACH ROW
            BEGIN
                IF NEW.id <> OLD.id OR BINARY NEW.operation_id <> BINARY OLD.operation_id
                   OR BINARY NEW.topic <> BINARY OLD.topic OR NEW.created_at <> OLD.created_at
                   OR OLD.processed_at IS NOT NULL OR NEW.processed_at IS NULL THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Outbox entries are marked processed once';
                END IF;
            END",
    ];

    public function up(): void
    {
        if (! Schema::hasTable('ops_heartbeats')) {
            Schema::create('ops_heartbeats', function (Blueprint $t) {
                $t->string('name', 16)->primary();
                $t->timestamp('ok_at', 6)->nullable();
                $t->timestamp('failed_at', 6)->nullable();
                $t->string('code', 48)->nullable();
                $t->unsignedBigInteger('runs');
            });
        }
        if (! Schema::hasTable('security_tallies')) {
            Schema::create('security_tallies', function (Blueprint $t) {
                $t->dateTime('hour');
                $t->string('event', 24);
                $t->unsignedBigInteger('count');
                $t->primary(['hour', 'event']);
            });
        }
        $present = array_column(DB::select('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ?', ['outbox']), 'TRIGGER_NAME');
        foreach (self::TRIGGERS as $name => $sql) {
            if (! in_array($name, $present, true)) {
                DB::unprepared($sql);
            }
        }
    }

    public function down(): void
    {
        if (DB::table('outbox')->exists()) {
            throw new RuntimeException('Refusing to remove outbox history protection.');
        }
        foreach (array_keys(self::TRIGGERS) as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS $name");
        }
        Schema::dropIfExists('security_tallies');
        Schema::dropIfExists('ops_heartbeats');
    }
};
