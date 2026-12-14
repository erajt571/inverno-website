<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_credentials', function (Blueprint $table) {
            $table->unsignedInteger('restore_epoch')->default(1);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('expires_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('guest_credentials')->exists()) {
            throw new RuntimeException('Refusing to remove guest access controls.');
        }
        Schema::table('guest_credentials', fn (Blueprint $table) => $table->dropColumn(['restore_epoch', 'revoked_at', 'expires_at']));
    }
};
