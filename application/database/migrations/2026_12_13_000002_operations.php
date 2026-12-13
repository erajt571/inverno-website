<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operations', function (Blueprint $table) {
            $table->char('id', 64)->primary();
            $table->char('request_digest', 64);
            $table->string('action', 64);
            $table->longText('result')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('outbox', function (Blueprint $table) {
            $table->id();
            $table->char('operation_id', 64);
            $table->foreign('operation_id')->references('id')->on('operations')->restrictOnDelete();
            $table->string('topic', 64);
            $table->unique(['operation_id', 'topic']);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('processed_at')->nullable()->index();
        });
        DB::statement('ALTER TABLE outbox ADD CONSTRAINT outbox_topic CHECK (CHAR_LENGTH(TRIM(topic)) > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox');
        Schema::dropIfExists('operations');
    }
};
