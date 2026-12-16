<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Derived lookup projections under independently held, versioned keys. Sealed
    // revisions, their legacy phone_index, order_names and orders.duplicate_key stay
    // untouched: generation 0 is the legacy index. Every step is skipped when present.
    private const GENERATIONS = "CREATE TRIGGER lookup_generations_guard BEFORE UPDATE ON lookup_generations FOR EACH ROW
        BEGIN
            IF NEW.version <> OLD.version OR BINARY NEW.key_check <> BINARY OLD.key_check OR NEW.created_at <> OLD.created_at
               OR NEW.revisions_done < OLD.revisions_done OR NEW.orders_done < OLD.orders_done
               OR NOT (NEW.state = OLD.state OR (OLD.state = 'building' AND NEW.state = 'active')
                   OR (OLD.state = 'active' AND NEW.state = 'retired')) THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lookup generations only move forward';
            END IF;
        END";

    public function up(): void
    {
        if (! Schema::hasTable('lookup_state')) {
            Schema::create('lookup_state', function (Blueprint $t) {
                $t->unsignedTinyInteger('id')->primary();
            });
            DB::table('lookup_state')->insert(['id' => 1]);
        }
        if (! Schema::hasTable('lookup_generations')) {
            Schema::create('lookup_generations', function (Blueprint $t) {
                $t->unsignedSmallInteger('version')->primary();
                $t->char('key_check', 64);
                $t->string('state', 8);
                $t->unsignedBigInteger('revisions_done')->default(0);
                $t->unsignedBigInteger('orders_done')->default(0);
                $t->timestamp('created_at', 6)->useCurrent();
                $t->timestamp('activated_at', 6)->nullable();
            });
            DB::statement("ALTER TABLE lookup_generations ADD CONSTRAINT lookup_generation_state CHECK (version > 0 AND state IN ('building','active','retired'))");
        }
        if (! Schema::hasTable('lookup_digests')) {
            Schema::create('lookup_digests', function (Blueprint $t) {
                $t->unsignedSmallInteger('generation');
                $t->string('purpose', 5);
                $t->char('digest', 64);
                $t->foreignId('revision_id')->constrained('order_revisions')->restrictOnDelete();
                $t->primary(['generation', 'purpose', 'digest', 'revision_id']);
                $t->index(['revision_id', 'generation']);
                $t->foreign('generation')->references('version')->on('lookup_generations')->restrictOnDelete();
            });
            DB::statement("ALTER TABLE lookup_digests ADD CONSTRAINT lookup_digest_purpose CHECK (purpose IN ('phone','name'))");
        }
        if (! Schema::hasTable('order_duplicates')) {
            Schema::create('order_duplicates', function (Blueprint $t) {
                $t->unsignedSmallInteger('generation');
                $t->foreignId('order_id')->constrained()->restrictOnDelete();
                $t->char('digest', 64);
                $t->primary(['generation', 'order_id']);
                $t->index(['generation', 'digest']);
                $t->foreign('generation')->references('version')->on('lookup_generations')->restrictOnDelete();
            });
        }
        if (! Schema::hasTable('ops_state')) {
            Schema::create('ops_state', function (Blueprint $t) {
                $t->unsignedTinyInteger('id')->primary();
                // Lowest GUEST_RESTORE_EPOCH this database accepts. A restore raises it.
                $t->unsignedInteger('guest_epoch_floor')->default(1);
            });
            DB::statement('ALTER TABLE ops_state ADD CONSTRAINT ops_state_single CHECK (id = 1 AND guest_epoch_floor > 0)');
            DB::table('ops_state')->insert(['id' => 1]);
        }
        $present = array_column(DB::select("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'lookup_generations_%'"), 'TRIGGER_NAME');
        if (! in_array('lookup_generations_guard', $present, true)) {
            DB::unprepared(self::GENERATIONS);
        }
        if (! in_array('lookup_generations_no_DELETE', $present, true)) {
            DB::unprepared("CREATE TRIGGER lookup_generations_no_DELETE BEFORE DELETE ON lookup_generations FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lookup generations only move forward'");
        }
        if (! DB::selectOne("SELECT 1 AS present FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'ops_state_floor'")) {
            DB::unprepared("CREATE TRIGGER ops_state_floor BEFORE UPDATE ON ops_state FOR EACH ROW
                IF NEW.guest_epoch_floor < OLD.guest_epoch_floor THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The guest restore floor only rises';
                END IF");
        }
    }

    public function down(): void
    {
        if (DB::table('lookup_generations')->exists() || DB::table('ops_state')->where('guest_epoch_floor', '>', 1)->exists()) {
            throw new RuntimeException('Refusing to discard lookup generations or a raised restore floor.');
        }
        DB::unprepared('DROP TRIGGER IF EXISTS lookup_generations_guard');
        DB::unprepared('DROP TRIGGER IF EXISTS lookup_generations_no_DELETE');
        DB::unprepared('DROP TRIGGER IF EXISTS ops_state_floor');
        foreach (['ops_state', 'order_duplicates', 'lookup_digests', 'lookup_generations', 'lookup_state'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
