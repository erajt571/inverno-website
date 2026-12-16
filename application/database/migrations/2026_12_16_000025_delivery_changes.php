<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_changes', function (Blueprint $t) {
            $t->char('operation_id', 64)->primary();
            $t->foreign('operation_id')->references('id')->on('operations');
            $t->unsignedBigInteger('epoch');
            $t->unsignedInteger('version');
            foreach (['inside', 'outside', 'before_inside', 'before_outside'] as $field) {
                $t->unsignedBigInteger($field);
            }
            $t->dateTime('created_at', 6);
        });
        foreach (['UPDATE', 'DELETE'] as $verb) {
            DB::unprepared("CREATE TRIGGER delivery_changes_$verb BEFORE $verb ON delivery_changes FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Delivery history is immutable'");
        }
    }

    public function down(): void
    {
        if (DB::table('delivery_changes')->exists()) {
            throw new RuntimeException('Delivery history exists.');
        }
        Schema::drop('delivery_changes');
    }
};
