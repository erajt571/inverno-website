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
        Schema::create('users', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('epoch')->default(1);
            $table->timestamps();
        });
        DB::statement('ALTER TABLE users ADD CONSTRAINT single_owner CHECK (id = 1)');

        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('credential_id', 1400)->charset('ascii')->collation('ascii_bin')->unique();
            $table->rawColumn('credential', Definition::json('credential'));
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->string('event', 48);
            $table->unsignedBigInteger('passkey_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
        Schema::dropIfExists('passkeys');
        Schema::dropIfExists('users');
    }
};
