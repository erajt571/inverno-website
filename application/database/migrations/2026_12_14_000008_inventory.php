<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // P2 has no evidence of physical quantities, reservations or unique allocation.
        // Run offline. Reject even zero and independent=true before any implicit DDL commit.
        if (DB::table('verified_stock')->exists()) {
            throw new RuntimeException('Legacy availability exists. Preserve it and reconcile stock before migration.');
        }

        // A nonempty table also cannot satisfy the new mandatory mapping during ALTER.
        DB::statement(<<<'SQL'
            ALTER TABLE verified_stock
                DROP COLUMN available,
                ADD pool VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
                ADD revision INT UNSIGNED NOT NULL,
                ADD CONSTRAINT stock_mapping CHECK (pool REGEXP '^[a-z0-9][a-z0-9-]{0,63}$' AND revision > 0 AND independent IN (0, 1))
            SQL);

        Schema::create('stock_events', function (Blueprint $t) {
            $t->unsignedBigInteger('sku_id');
            $t->foreign('sku_id')->references('sku_id')->on('verified_stock')->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->primary(['sku_id', 'revision']);
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('id')->on('operations')->restrictOnDelete();
            $t->string('actor', 32);
            $t->unsignedBigInteger('epoch');
            $t->unsignedInteger('product_revision');
            $t->string('action', 16);
            $t->unsignedInteger('previous')->nullable();
            $t->unsignedInteger('physical');
            $t->string('note', 255)->nullable();
            $t->timestamp('created_at', 6)->useCurrent();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE stock_events ADD CONSTRAINT stock_transition CHECK (
                (revision = 1 AND action = 'initialize' AND previous IS NULL) OR
                (revision > 1 AND previous IS NOT NULL AND
                    (action = 'correct' OR (action = 'restock' AND physical > previous)))
            )
            SQL);
        foreach (['UPDATE', 'DELETE'] as $verb) {
            DB::unprepared("CREATE TRIGGER stock_no_{$verb} BEFORE {$verb} ON stock_events
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock events are immutable'");
        }
    }

    public function down(): void
    {
        if (DB::table('verified_stock')->exists() || DB::table('stock_events')->exists()) {
            throw new RuntimeException('Refusing to discard inventory history.');
        }
        Schema::drop('stock_events');
        DB::statement(<<<'SQL'
            ALTER TABLE verified_stock
                DROP CONSTRAINT stock_mapping,
                DROP COLUMN pool,
                DROP COLUMN revision,
                ADD available INT UNSIGNED NOT NULL AFTER sku_id
            SQL);
    }
};
