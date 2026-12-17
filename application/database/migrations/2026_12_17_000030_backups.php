<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Backup records hold ids, times, sizes and a short code only. A restored copy
    // stays paused until an operator verifies it. Every step is skipped when present.
    public function up(): void
    {
        if (! Schema::hasTable('ops_backups')) {
            Schema::create('ops_backups', function (Blueprint $t) {
                $t->string('id', 32)->primary();
                $t->string('state', 8);
                $t->timestamp('started_at', 6);
                $t->timestamp('snapshot_at', 6)->nullable();
                $t->timestamp('finished_at', 6)->nullable();
                $t->unsignedBigInteger('bytes')->nullable();
                $t->string('code', 16)->nullable();
            });
            DB::statement("ALTER TABLE ops_backups ADD CONSTRAINT ops_backup_state CHECK (state IN ('running','verified','failed','pruned'))");
        }
        if (! Schema::hasColumn('ops_state', 'paused')) {
            Schema::table('ops_state', function (Blueprint $t) {
                $t->boolean('paused')->default(false);
                $t->string('restored_from', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('ops_backups')->exists() || DB::table('ops_state')->where('paused', true)->orWhereNotNull('restored_from')->exists()) {
            throw new RuntimeException('Refusing to discard backup records or a restore pause.');
        }
        if (Schema::hasColumn('ops_state', 'paused')) {
            Schema::table('ops_state', fn (Blueprint $t) => $t->dropColumn(['paused', 'restored_from']));
        }
        Schema::dropIfExists('ops_backups');
    }
};
