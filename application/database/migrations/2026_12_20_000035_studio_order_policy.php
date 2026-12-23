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
        Schema::table('order_policy', function (Blueprint $table): void {
            // NULL keeps existing installations on the operator's legacy zone map.
            $table->rawColumn('zones', Definition::json('zones'))->nullable();
        });
        Schema::create('order_policy_changes', function (Blueprint $table): void {
            $table->unsignedInteger('version')->primary();
            $table->text('terms');
            $table->rawColumn('zones', Definition::json('zones'));
            $table->char('operation_id', 64)->unique();
            $table->unsignedBigInteger('epoch');
            $table->timestamp('created_at', 6);
        });
        foreach (['UPDATE', 'DELETE'] as $verb) {
            DB::unprepared("CREATE TRIGGER order_policy_changes_$verb BEFORE $verb ON order_policy_changes FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order policy history is append-only'");
        }
    }

    public function down(): void
    {
        if (DB::table('order_policy_changes')->exists() || DB::table('order_policy')->whereNotNull('zones')->exists()) {
            throw new RuntimeException('Order policy history cannot be discarded.');
        }
        Schema::drop('order_policy_changes');
        Schema::table('order_policy', fn (Blueprint $table) => $table->dropColumn('zones'));
    }
};
