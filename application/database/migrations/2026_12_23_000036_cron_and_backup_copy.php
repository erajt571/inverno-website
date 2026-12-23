<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // When each cron job is next due, its attempts and its lease (App\Operations\Cron), and when a
    // backup reached the private bucket. Each step is skipped when present, so an interrupted run resumes.
    public function up(): void
    {
        if (! Schema::hasColumn('ops_heartbeats', 'leased_until')) {
            Schema::table('ops_heartbeats', function (Blueprint $t) {
                $t->unsignedInteger('attempts')->default(0);
                $t->timestamp('next_at', 6)->nullable();
                $t->timestamp('leased_until', 6)->nullable();
            });
        }
        if (! Schema::hasColumn('ops_backups', 'copied_at')) {
            Schema::table('ops_backups', fn (Blueprint $t) => $t->timestamp('copied_at', 6)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('ops_backups', fn (Blueprint $t) => $t->dropColumn('copied_at'));
        Schema::table('ops_heartbeats', fn (Blueprint $t) => $t->dropColumn(['attempts', 'next_at', 'leased_until']));
    }
};
