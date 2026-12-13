<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('photo_clearances', function (Blueprint $t) {
            $t->char('operation_id', 64);
            $t->foreign('operation_id')->references('id')->on('operations')->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('revision');
            foreach (['pending', 'approved'] as $key) {
                $t->char($key, 64);
                $t->foreign($key)->references('id')->on('media')->restrictOnDelete();
            }
            $t->primary(['operation_id', 'pending']);
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_clearances');
    }
};
