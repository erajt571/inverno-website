<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A permanent lock target exists even before the first user does.
        Schema::create('first_owner', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->char('verifier', 64)->nullable();
            $table->char('binding', 64)->nullable();
            $table->unsignedBigInteger('expires')->default(0);
        });
        DB::table('first_owner')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('first_owner');
    }
};
