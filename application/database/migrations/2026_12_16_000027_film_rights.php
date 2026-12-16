<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_films', function (Blueprint $t) {
            $t->unsignedInteger('cycle_start')->default(0);
        });
        Schema::create('film_rights', function (Blueprint $t) {
            $t->id();
            $t->char('film', 64);
            $t->foreign('film')->references('id')->on('studio_films');
            $t->index(['film', 'id']);
            $t->char('operation_id', 64)->unique();
            $t->foreign('operation_id')->references('id')->on('operations');
            $t->unsignedBigInteger('actor');
            $t->unsignedBigInteger('epoch');
            $t->boolean('approved');
            $t->dateTime('created_at', 6);
        });
        DB::unprepared("CREATE TRIGGER film_rights_insert BEFORE INSERT ON film_rights FOR EACH ROW
            BEGIN IF NEW.actor<>1 OR NEW.epoch=0 OR NEW.approved NOT IN (0,1) OR NOT EXISTS
            (SELECT 1 FROM operations o JOIN users u ON u.id=NEW.actor AND u.epoch=NEW.epoch
             JOIN studio_films f ON BINARY f.id=BINARY NEW.film AND f.status='ready'
             WHERE o.id=NEW.operation_id AND o.action='catalogue.rights' AND o.result IS NULL)
            THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid film decision'; END IF; END");
        foreach (['UPDATE', 'DELETE'] as $verb) {
            DB::unprepared("CREATE TRIGGER film_rights_$verb BEFORE $verb ON film_rights FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Preserve film decisions'");
        }
        // A later grant cannot turn an old publication back on by itself.
        Schema::table('site_editions', function (Blueprint $t) {
            $t->foreignId('film_approval')->nullable()->constrained('film_rights');
        });
    }

    public function down(): void
    {
        if (DB::table('film_rights')->exists() || DB::table('studio_films')->where('cycle_start', '>', 0)->exists()) {
            throw new RuntimeException('Preserve film history.');
        }
        Schema::table('site_editions', fn (Blueprint $t) => $t->dropConstrainedForeignId('film_approval'));
        Schema::drop('film_rights');
        Schema::table('studio_films', fn (Blueprint $t) => $t->dropColumn('cycle_start'));
    }
};
