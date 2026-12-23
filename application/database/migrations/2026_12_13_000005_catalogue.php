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
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 140)->unique();
            $t->string('source', 32)->nullable()->unique();
            $t->rawColumn('worksheet', Definition::json('worksheet'))->nullable();
            $t->boolean('edited')->default(false);
            $t->unsignedInteger('revision')->default(0);
            $t->rawColumn('draft', Definition::json('draft'));
            $t->unsignedBigInteger('published')->nullable();
            $t->boolean('archived')->default(false);
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('skus', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->char('combination', 64);
            $t->unique(['product_id', 'combination']);
            $t->unsignedInteger('proposed')->nullable();
        });
        // No initialization or mutation from the catalogue. Only verified, independently mapped rows qualify.
        Schema::create('verified_stock', function (Blueprint $t) {
            $t->foreignId('sku_id')->primary()->constrained('skus')->restrictOnDelete();
            $t->unsignedInteger('available');
            $t->boolean('independent')->default(false);
        });
        Schema::create('media', function (Blueprint $t) {
            $t->char('id', 64)->primary();
            $t->char('source_hash', 64);
            $t->string('provenance');
            $t->string('rights', 24);
            $t->unsignedInteger('bytes');
            $t->rawColumn('formats', Definition::json('formats'));
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('media_files', function (Blueprint $t) {
            $t->char('media_id', 64);
            $t->foreign('media_id')->references('id')->on('media')->restrictOnDelete();
            $t->string('file', 32);
            $t->primary(['media_id', 'file']);

        });
        DB::statement('ALTER TABLE media_files ADD body MEDIUMBLOB NOT NULL');
        Schema::create('editions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->unique(['product_id', 'revision']);
            $t->unique(['product_id', 'id']);
            $t->rawColumn('content', Definition::json('content'));
            $t->unsignedBigInteger('price');
            $t->index('price');
            $t->timestamp('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE editions ADD CHECK (price > 0)');
        Schema::table('products', function (Blueprint $t) {
            $t->foreign(['id', 'published'])->references(['product_id', 'id'])->on('editions')->restrictOnDelete();
        });
        Schema::create('edition_media', function (Blueprint $t) {
            $t->foreignId('edition_id')->constrained()->restrictOnDelete();
            $t->char('media_id', 64);
            $t->foreign('media_id')->references('id')->on('media')->restrictOnDelete();
            $t->primary(['edition_id', 'media_id']);
        });
        Schema::create('catalogue_events', function (Blueprint $t) {
            $t->id();
            $t->char('operation_id', 64);
            $t->foreign('operation_id')->references('id')->on('operations')->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->unique(['product_id', 'revision']);
            $t->string('action', 24);
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_events');
        Schema::dropIfExists('edition_media');
        Schema::table('products', fn (Blueprint $t) => $t->dropForeign(['id', 'published']));
        foreach (['editions', 'media_files', 'media', 'verified_stock', 'skus', 'products'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
