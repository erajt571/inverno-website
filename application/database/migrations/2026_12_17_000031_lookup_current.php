<?php

use App\Integrity\Definition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The writable and active generations, kept on the lookup_state row that every order
    // write already share-locks. That locking read is current even when the writer's
    // REPEATABLE READ view is older, and it adds no row lock that a build could invert.
    public function up(): void
    {
        if (! Schema::hasColumn('lookup_state', 'generations')) {
            Schema::table('lookup_state', fn (Blueprint $t) => $t->rawColumn('generations', Definition::json('generations'))->nullable());
        }
        $current = DB::table('lookup_generations')->whereIn('state', ['building', 'active'])->orderBy('version')->get(['version', 'key_check', 'state'])
            ->map(fn ($g) => ['version' => (int) $g->version, 'key_check' => $g->key_check, 'state' => $g->state])->all();
        DB::table('lookup_state')->where('id', 1)->update(['generations' => json_encode($current, JSON_THROW_ON_ERROR)]);
    }

    // Derived from lookup_generations, which stays the authoritative history.
    public function down(): void
    {
        if (Schema::hasColumn('lookup_state', 'generations')) {
            Schema::table('lookup_state', fn (Blueprint $t) => $t->dropColumn('generations'));
        }
    }
};
