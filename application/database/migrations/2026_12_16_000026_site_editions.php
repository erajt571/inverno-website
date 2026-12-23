<?php

use App\Integrity\Definition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_films', function (Blueprint $t) {
            $t->char('id', 64)->primary();
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('id')->on('operations');
            $t->unsignedBigInteger('epoch');
            $t->unsignedInteger('bytes');
            $t->string('status', 12);
            $t->unsignedInteger('attempt')->default(0);
            $t->dateTime('updated_at');
            $t->rawColumn('files', Definition::json('files'))->nullable();
        });
        DB::statement("ALTER TABLE studio_films ADD CHECK (status IN ('queued','processing','ready','failed') AND (status='ready')=(files IS NOT NULL))");
        DB::unprepared("CREATE TRIGGER film_update BEFORE UPDATE ON studio_films FOR EACH ROW
            BEGIN IF OLD.status='ready' OR OLD.id<>NEW.id OR OLD.bytes<>NEW.bytes OR OLD.operation_id<>NEW.operation_id OR OLD.epoch<>NEW.epoch THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Preserve film identity'; END IF; END");
        Schema::create('site_editions', function (Blueprint $t) {
            $t->unsignedBigInteger('version')->primary();
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('id')->on('operations');
            $t->unsignedBigInteger('epoch');
            $t->string('action', 12);
            $t->unsignedBigInteger('restored')->nullable();
            $t->rawColumn('content', Definition::json('content'));
            $t->dateTime('created_at', 6);
        });
        Schema::create('site_state', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            foreach (['draft', 'published'] as $field) {
                $t->unsignedBigInteger($field)->nullable();
                $t->foreign($field)->references('version')->on('site_editions');
            }
        });
        DB::table('site_state')->insert(['id' => 1]);
        Schema::create('site_photos', function (Blueprint $t) {
            $t->unsignedBigInteger('version');
            $t->foreign('version')->references('version')->on('site_editions');
            $t->char('asset', 64);
            $t->foreign('asset')->references('id')->on('media');
            $t->primary(['version', 'asset']);
        });
        foreach (['site_editions', 'site_photos', 'studio_films'] as $table) {
            foreach ($table === 'studio_films' ? ['DELETE'] : ['UPDATE', 'DELETE'] as $verb) {
                DB::unprepared("CREATE TRIGGER {$table}_{$verb} BEFORE $verb ON $table FOR EACH ROW
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Preserve content history'");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('site_editions')->exists() || DB::table('studio_films')->exists()) {
            throw new RuntimeException('Preserve website history.');
        }
        foreach (['site_photos', 'site_state', 'site_editions', 'studio_films'] as $table) {
            Schema::drop($table);
        }
    }
};
