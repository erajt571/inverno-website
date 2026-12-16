<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// P4F owner reminder settings and alert read state. Settings are append-only
// versions; alert reads change visibility only, never an underlying task.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_settings', function (Blueprint $t) {
            $t->unsignedInteger('version')->primary();
            $t->unsignedSmallInteger('pending_hours');
            $t->unsignedSmallInteger('confirmed_hours');
            $t->unsignedTinyInteger('low_stock');
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('id')->on('operations');
            $t->unsignedBigInteger('epoch');
            $t->dateTime('created_at', 6);
        });
        DB::statement('ALTER TABLE studio_settings ADD CONSTRAINT studio_settings_values CHECK (version > 0
            AND pending_hours BETWEEN 1 AND 168 AND confirmed_hours BETWEEN 1 AND 336 AND low_stock <= 20 AND epoch > 0)');
        foreach (['UPDATE', 'DELETE'] as $verb) {
            DB::unprepared("CREATE TRIGGER studio_settings_$verb BEFORE $verb ON studio_settings FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Settings history is immutable'");
        }
        Schema::create('alert_reads', function (Blueprint $t) {
            $t->string('alert', 24)->primary();
            $t->char('fingerprint', 64);
            $t->dateTime('read_at', 6);
        });
    }

    public function down(): void
    {
        if (DB::table('studio_settings')->exists()) {
            throw new RuntimeException('Settings history exists.');
        }
        Schema::drop('alert_reads');
        Schema::drop('studio_settings');
    }
};
